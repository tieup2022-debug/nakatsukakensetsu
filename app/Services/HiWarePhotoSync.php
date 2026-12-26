<?php

namespace App\Services;

use App\Exceptions\HiWareAuthenticationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class HiWarePhotoSync
{
    public function __construct(
        private HiWareBoardCrawler $crawler,
        private HiWareBoardImportService $importer,
    ) {}

    /** @return array{listed:int,checked:int,remaining:int,images:int,errors:int} */
    public function run(string $from, string $until, bool $dryRun, int $limit, callable $log, bool $rolling = false): array
    {
        $disk = Storage::disk('local');
        $prefix = $rolling ? 'hiware-photo-sync/recent' : "hiware-photo-sync/$from-$until";
        $today = now('Asia/Tokyo')->toDateString();
        $start = time();
        $items = [];
        for ($page = 1; $page <= 40; $page++) {
            $list = $this->crawler->listPage($page);
            if (empty($list['threads']) || (int) $list['page'] !== $page) {
                throw new RuntimeException("旧掲示板の一覧 {$page} を確認できません。");
            }
            $dated = $recent = 0;
            $unknown = [];
            foreach ($list['threads'] as $item) {
                $stamp = $item['last_activity_at'] ?? $item['photo_activity_at'] ?? '';
                if ($stamp !== '') {
                    $dated++;
                    if (substr($stamp, 0, 10) < $from) {
                        continue;
                    }
                    $recent++;
                } else {
                    $unknown[] = $item;
                }
                $id = $item['legacy_id'];
                if (! preg_match('/^\d{15}$/D', $id)) {
                    throw new RuntimeException('不正な投稿番号です。');
                }
                // 期間指定の一括補完では終了後に日時不明の投稿を再確認する。
                if (! $rolling && $stamp === '') {
                    $stamp = $today > $until ? 'final' : ($page === 1 ? 'recent-'.str_replace('-', '', $today) : 'history');
                }
                $item['stamp'] = $stamp ?: 'undated';
                $item['first_page'] = $page === 1;
                $items[$id] = $item;
            }
            $older = $recent === 0;
            // 一覧の更新日が空のときは先頭・中間・末尾の親記事と返信を確認。
            // 境界ページの全投稿は下の処理で１件ずつ判定する。
            if ($older && $unknown) {
                foreach (array_unique([0, intdiv(count($unknown), 2), count($unknown) - 1]) as $n) {
                    $sample = $this->crawler->thread($this->source($unknown[$n]['detail_url']));
                    $latest = max(array_column([$sample, ...$sample['replies']], 'created_at'));
                    if (! $latest) {
                        throw new RuntimeException('詳細の投稿日時を判定できません。');
                    }
                    if (substr($latest, 0, 10) >= $from) {
                        $older = false;
                        break;
                    }
                }
            }
            $log("写真同期 一覧 {$page} : 日時あり {$dated}件 / 期間内または以降 {$recent}件 / 詳細判定 ".count($unknown).'件');
            if ($older || ($list['total_pages'] > 0 && $page >= $list['total_pages'])) {
                break;
            }
            if ($page === 40) {
                throw new RuntimeException('取得範囲が上限を超えました。日付と一覧の並び順を確認してください。');
            }
        }
        // 継続補完は日付ごとのファイルを増やさず、当日分の進捗だけを一時保存。
        // 一覧の日時が取れないため、先頭ページは同じ日でも毎回返信まで見直す。
        $cacheKey = "hiware-photo-sync:recent:$until";
        $seen = $rolling ? Cache::get($cacheKey, []) : [];
        $queue = $recheck = [];
        foreach ($items as $id => $item) {
            $stamp = $item['stamp'];
            $previous = $rolling ? ($seen[$id] ?? null) : $disk->get("$prefix/$id.txt");
            if ($previous === $stamp) {
                if ($rolling && $item['first_page']) {
                    $recheck[$id] = $item;
                }

                continue;
            }
            $queue[$id] = $item;
        }
        // 取得上限や時間切れでも未確認の投稿が後回しになり続けないようにする。
        $queue += $recheck;
        $listed = count($items);
        $remaining = count($queue);
        $log("写真同期 $from ～ $until : 一覧対象 {$listed}件 / 未確認 {$remaining}件");
        $checked = $images = $errors = 0;
        foreach ($queue as $id => $item) {
            if ($checked + $errors >= $limit || time() - $start > 540) {
                break;
            }
            $root = $disk->path("$prefix/tmp-".bin2hex(random_bytes(12)));
            try {
                $record = $this->crawler->thread($this->source($item['detail_url']));
                if ($record['legacy_id'] !== (string) $id) {
                    throw new RuntimeException('旧投稿番号の不一致');
                }
                $record['title'] = $record['title'] ?: $item['title'];
                $record['last_activity_at'] = $item['last_activity_at'] ?? null;
                $record['legacy_like_count'] = $item['legacy_like_count'] ?? 0;
                $record['attachments'] = $this->missing($record, $root, $from, $until);
                $count = count($record['attachments']);
                $replies = [];
                foreach ($record['replies'] as $reply) {
                    $reply['attachments'] = $this->missing($reply, $root, $from, $until);
                    if ($reply['attachments'] || ($reply['created_at'] ?? '') >= $from && substr($reply['created_at'], 0, 10) <= $until) {
                        $replies[] = $reply;
                        $count += count($reply['attachments']);
                    }
                }
                $record['replies'] = $replies;
                if (! $dryRun) {
                    if ($count) {
                        $result = $this->importer->import($record, $root, preserveExisting: true);
                        $count = $result['attachments'];
                    }
                    if ($rolling) {
                        $seen[$id] = $item['stamp'];
                    } elseif (! $disk->put("$prefix/$id.txt", $item['stamp'])) {
                        throw new RuntimeException('同期記録を保存できません。');
                    }
                }
                $images += $count;
                $checked++;
                $remaining--;
                if ($checked % 10 === 0 || $count > 0) {
                    $log("確認 {$checked}件 / 写真 {$images}枚 / 残り {$remaining}件");
                }
            } catch (HiWareAuthenticationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                unset($seen[$id]);
                $errors++;
                $reason = get_class($e) === RuntimeException::class ? explode(':', $e->getMessage())[0] : get_class($e);
                $log("写真同期失敗 {$id} : ".$reason);
                if ($errors >= 5) {
                    break;
                }
            } finally {
                File::deleteDirectory($root);
            }
        }

        if ($rolling && ! $dryRun) {
            Cache::put($cacheKey, $seen, now()->addDay());
        }

        return compact('listed', 'checked', 'remaining', 'images', 'errors');
    }

    private function source(string $url): string
    {
        if (! preg_match('~^http://intra\.e-nakatsuka\.com/cgi-bin/(?:board/)?(?:wb_Thread(?:cont|content|list)|ShowData)\.exe\?~i', $url)) {
            throw new RuntimeException('対象外の取得先です。');
        }

        return $url;
    }

    /** 画面と同じ日付検索を行い、旧掲示板画像の保存状態を確認する。個人名やファイル名は出力しない。 */
    public function verifyGallery(string $from, string $until, callable $log): bool
    {
        $gallery = app(BoardService::class)->paginateImages(null, null, $from, $until, 2000);
        $ids = $gallery->getCollection()->pluck('id');
        $photos = DB::table('t_board_attachments')->whereIn('id', $ids)->whereNotNull('legacy_id')
            ->get(['path', 'disk', 'size']);
        $bad = 0;
        foreach ($photos as $photo) {
            $path = Storage::disk($photo->disk)->path($photo->path);
            if (! is_readable($path) || filesize($path) !== (int) $photo->size || ! @getimagesize($path)) {
                $bad++;
            }
        }
        $last = substr($gallery->items()[0]->posted_at ?? '', 0, 10);
        $log(sprintf('DX画像一覧 %d枚 / 最新投稿日 %s / intra検証 %d枚 / 読取異常 %d枚',
            $gallery->total(), $last ?: 'なし', $photos->count(), $bad));

        return $bad === 0 && $gallery->total() === $ids->count();
    }

    private function missing(array $post, string $root, string $from, string $until): array
    {
        if (empty($post['attachments'])) {
            return [];
        }
        $day = substr($post['created_at'] ?? '', 0, 10);
        if ($day === '' || ! preg_match('/^\d{15}$/D', $post['legacy_id'])) {
            throw new RuntimeException('添付元の日時・投稿番号が不明です。');
        }
        if ($day < $from || $day > $until) {
            return [];
        }
        $photos = [];
        foreach ($post['attachments'] as $a) {
            $ext = strtolower(pathinfo($a['original_name'], PATHINFO_EXTENSION));
            if (! in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', ''], true)) {
                continue;
            }
            $key = sprintf('%s:%03d', $post['legacy_id'], $a['index']);
            if (DB::table('t_board_attachments')->where('legacy_id', $key)->exists()) {
                continue;
            }
            $a['path'] = str_replace(':', '-', $key);
            $file = $root.'/'.$a['path'];
            $this->crawler->download($this->source($a['source_url']), $file);
            $info = @getimagesize($file);
            if (! in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                if ($ext === '') {
                    continue;
                }
                throw new RuntimeException('画像データが不正です。');
            }
            $a['mime_type'] = $info['mime'];
            $a['size'] = filesize($file);
            $photos[] = $a;
        }

        return $photos;
    }
}
