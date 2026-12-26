<?php

namespace App\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class BoardService
{
    public const ATTACHMENT_LIMIT = 5;

    public const IMAGE_POST_TYPES = [
        'report' => '工事日報',
        'abc' => 'ABC連絡事項',
        'other' => 'その他',
    ];

    // intra は日本時間のまま、DX は保存タイムゾーン（UTC または日本時間）。
    // 日付検索・ソートも画面と一致するよう、ページ分割前に日本時間に揃える。
    private function japanTimeSql(string $table, string $column = 'created_at'): string
    {
        $value = "$table.$column";
        $stored = config('app.datetime_storage_timezone', config('app.timezone'));
        $offset = now('Asia/Tokyo')->getOffset() - now($stored)->getOffset();
        if ($offset === 0) {
            return $value;
        }

        $local = DB::getDriverName() === 'sqlite'
            ? "datetime($value, '$offset seconds')"
            : "DATE_ADD($value, INTERVAL $offset SECOND)";

        return "CASE WHEN $table.legacy_id IS NULL THEN $local ELSE $value END";
    }

    private function threadsWithActivity(?int $threadId = null): Builder
    {
        // intra の記事に DX から返信した場合は、返信自身の保存形式で最終日時を判定する。
        $replies = DB::table('t_board_replies as replies')
            ->select('replies.thread_id')
            ->selectRaw('COUNT(*) as reply_count, MAX('.$this->japanTimeSql('replies').') as latest_reply_jst')
            ->groupBy('replies.thread_id');
        if ($threadId !== null) {
            $replies->where('replies.thread_id', $threadId);
        }
        $activity = $this->japanTimeSql('threads', 'last_activity_at');

        return DB::table('t_board_threads as threads')
            ->leftJoinSub($replies, 'stats', 'stats.thread_id', '=', 'threads.id')
            ->select('threads.*')
            ->selectRaw('COALESCE(stats.reply_count, 0) as reply_count')
            ->selectRaw("CASE WHEN stats.latest_reply_jst > ($activity) OR threads.last_activity_at IS NULL
                              THEN stats.latest_reply_jst ELSE $activity END as activity_jst");
    }

    public function markAllRead(int $userId): void
    {
        // 日付が古いintraの投稿もあるため、操作時点のDXの登録IDを1人1行で記録する。
        DB::table('t_board_read_checkpoints')->upsert([
            'user_id' => $userId,
            'last_thread_id' => DB::raw('(SELECT COALESCE(MAX(id), 0) FROM t_board_threads)'),
            'last_reply_id' => DB::raw('(SELECT COALESCE(MAX(id), 0) FROM t_board_replies)'),
            'last_attachment_id' => DB::raw('(SELECT COALESCE(MAX(id), 0) FROM t_board_attachments)'),
        ], ['user_id'], ['last_thread_id', 'last_reply_id', 'last_attachment_id']);
    }

    public function paginateThreads(
        ?string $keyword,
        int $perPage = 50,
        int $viewerUserId = 0,
        bool $unreadOnly = false,
    ): LengthAwarePaginator {
        // intraの過去日時で後から届く返信・写真も検出するため、日時ではなくDXの登録IDで判定。
        $read = DB::table('t_board_thread_reads as seen')
            ->select('seen.thread_id')
            ->where('seen.user_id', $viewerUserId)
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('t_board_replies as reply')
                    ->whereColumn('reply.thread_id', 'seen.thread_id')
                    ->whereColumn('reply.id', '>', 'seen.last_reply_id');
            })
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('t_board_attachments as file')
                    ->whereColumn('file.thread_id', 'seen.thread_id')
                    ->whereColumn('file.id', '>', 'seen.last_attachment_id');
            });

        $query = $this->threadsWithActivity()
            ->leftJoinSub($read, 'viewed', 'viewed.thread_id', '=', 'threads.id')
            ->selectSub(
                DB::table('t_board_likes')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('thread_id', 'threads.id'),
                'like_count'
            )
            ->orderByDesc('activity_jst')
            ->orderByDesc('threads.id');

        $isRead = 'viewed.thread_id IS NOT NULL';
        $bindings = [];
        $checkpoint = DB::table('t_board_read_checkpoints')->where('user_id', $viewerUserId)->first();
        if ($checkpoint) {
            // 一括既読後に返信・添付が増えた投稿は個別の既読状態で判定。UNIONで同じ投稿を1件にまとめる。
            $changed = DB::table('t_board_replies')->select('thread_id')
                ->where('id', '>', $checkpoint->last_reply_id)
                ->union(DB::table('t_board_attachments')->select('thread_id')
                    ->where('id', '>', $checkpoint->last_attachment_id));
            $query->leftJoinSub($changed, 'changed', 'changed.thread_id', '=', 'threads.id');
            $isRead .= ' OR (threads.id <= ? AND changed.thread_id IS NULL)';
            $bindings[] = $checkpoint->last_thread_id;
        }
        $query->selectRaw("($isRead) as is_read", $bindings);
        if ($unreadOnly) {
            $query->whereRaw("NOT ($isRead)", $bindings);
        }

        $keyword = trim((string) $keyword);
        if ($keyword !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);
            $query->where(function ($search) use ($escaped): void {
                $pattern = '%'.$escaped.'%';
                $search->whereRaw("threads.title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("threads.body LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("threads.author_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereExists(function ($attachments) use ($pattern): void {
                        $attachments->selectRaw('1')
                            ->from('t_board_attachments as search_attachments')
                            ->whereColumn('search_attachments.thread_id', 'threads.id')
                            ->where(function ($attachmentSearch) use ($pattern): void {
                                $attachmentSearch
                                    ->whereRaw("search_attachments.original_name LIKE ? ESCAPE '!'", [$pattern])
                                    ->orWhereRaw("search_attachments.ai_search_text LIKE ? ESCAPE '!'", [$pattern]);
                            });
                    });
            });
        }

        $paginator = $query->paginate($perPage)->withQueryString();
        $paginator->getCollection()->transform(function (object $thread): object {
            $thread->like_count = (int) $thread->like_count + (int) ($thread->legacy_like_count ?? 0);

            return $thread;
        });

        return $paginator;
    }

    public function paginateImages(
        ?string $keyword,
        ?string $author,
        ?string $fromDate,
        ?string $toDate,
        int $perPage = 30,
        string $sort = 'newest',
        string $postType = '',
    ): LengthAwarePaginator {
        $postedAt = 'COALESCE('.$this->japanTimeSql('replies').', '.$this->japanTimeSql('threads').')';
        $query = $this->imageAttachmentsQuery()
            ->select([
                'attachments.id',
                'attachments.thread_id',
                'attachments.reply_id',
                'attachments.original_name',
                'attachments.mime_type',
                'attachments.ai_description',
                'threads.title as thread_title',
            ])
            ->selectRaw('COALESCE(replies.author_name, threads.author_name) as post_author_name')
            ->selectRaw("$postedAt as posted_at");

        if (isset(self::IMAGE_POST_TYPES[$postType])) {
            // 返信の写真も親の件名で分類。両方の語がある場合はABC連絡事項を優先する。
            $compactTitle = "REPLACE(REPLACE(threads.title, ' ', ''), '　', '')";
            $title = $compactTitle;
            foreach (['Ａ' => 'A', 'Ｂ' => 'B', 'Ｃ' => 'C', 'ａ' => 'A', 'ｂ' => 'B', 'ｃ' => 'C'] as $wide => $ascii) {
                $title = "REPLACE($title, '$wide', '$ascii')";
            }
            $query->whereRaw(
                "CASE WHEN UPPER($title) LIKE '%ABC連絡事項%' THEN 'abc'
                      WHEN $compactTitle LIKE '%工事日報%' THEN 'report'
                      ELSE 'other' END = ?",
                [$postType],
            );
        }

        $terms = preg_split('/[\s　]+/u', trim((string) $keyword), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_slice($terms, 0, 10) as $term) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($term, 0, 100));
            $pattern = '%'.$escaped.'%';
            $query->where(function (Builder $search) use ($pattern): void {
                $search->whereRaw("attachments.original_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("attachments.ai_search_text LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("threads.title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("threads.body LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("threads.author_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("replies.body LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("replies.author_name LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        $author = trim((string) $author);
        if ($author !== '') {
            $query->whereRaw('COALESCE(replies.author_name, threads.author_name) = ?', [$author]);
        }
        if ($fromDate) {
            $query->whereRaw("$postedAt >= ?", [$fromDate.' 00:00:00']);
        }
        if ($toDate) {
            $query->whereRaw("$postedAt <= ?", [$toDate.' 23:59:59']);
        }

        if ($sort === 'author') {
            $query->orderByRaw('COALESCE(replies.author_name, threads.author_name) ASC');
        }

        return $query
            ->orderBy('posted_at', $sort === 'oldest' ? 'asc' : 'desc')
            ->orderByDesc('attachments.id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function imageAuthors(): Collection
    {
        return $this->imageAttachmentsQuery()
            ->selectRaw('COALESCE(replies.author_name, threads.author_name) as author_name')
            ->whereRaw("COALESCE(replies.author_name, threads.author_name) <> ''")
            ->distinct()
            ->orderBy('author_name')
            ->pluck('author_name');
    }

    /** Adjacent articles in the list's last-activity / ID descending order. */
    public function adjacentThreads(object $thread): array
    {
        $neighbors = [];
        foreach (['previous' => '>', 'next' => '<'] as $direction => $operator) {
            $query = DB::query()->fromSub($this->threadsWithActivity(), 'articles')->select('id', 'title');
            $query->where(function (Builder $position) use ($thread, $operator): void {
                if ($thread->activity_jst === null) {
                    $position->where(function (Builder $tie) use ($thread, $operator): void {
                        $tie->whereNull('activity_jst')->where('id', $operator, $thread->id);
                    });
                    if ($operator === '>') {
                        $position->orWhereNotNull('activity_jst');
                    }
                } else {
                    $position->where('activity_jst', $operator, $thread->activity_jst)
                        ->orWhere(function (Builder $tie) use ($thread, $operator): void {
                            $tie->where('activity_jst', $thread->activity_jst)
                                ->where('id', $operator, $thread->id);
                        });
                    if ($operator === '<') {
                        $position->orWhereNull('activity_jst');
                    }
                }
            });
            $sort = $direction === 'previous' ? 'asc' : 'desc';
            $neighbors[$direction] = $query->orderBy('activity_jst', $sort)->orderBy('id', $sort)->first();
        }

        return $neighbors;
    }

    public function findThread(int $threadId, int $viewerUserId = 0, bool $incrementViews = false): ?object
    {
        if ($incrementViews) {
            DB::table('t_board_threads')->where('id', $threadId)->increment('view_count');
        }

        $thread = $this->threadsWithActivity($threadId)
            ->selectRaw($this->japanTimeSql('threads').' as posted_at')
            ->selectSub(
                DB::table('t_board_likes')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('thread_id', 'threads.id'),
                'like_count'
            )
            ->where('threads.id', $threadId)
            ->first();

        if (! $thread) {
            return null;
        }

        $thread->like_count = (int) $thread->like_count + (int) ($thread->legacy_like_count ?? 0);

        $thread->liked_by_viewer = $viewerUserId > 0 && DB::table('t_board_likes')
            ->where('thread_id', $threadId)
            ->where('user_id', $viewerUserId)
            ->exists();
        $thread->attachments = $this->attachmentsFor($threadId, null);
        $thread->replies = DB::table('t_board_replies as replies')
            ->select('replies.*')
            ->selectRaw($this->japanTimeSql('replies').' as posted_at')
            ->where('thread_id', $threadId)
            ->orderBy('posted_at')
            ->orderBy('id')
            ->get();

        $replyAttachments = DB::table('t_board_attachments')
            ->where('thread_id', $threadId)
            ->whereNotNull('reply_id')
            ->orderBy('id')
            ->get()
            ->groupBy('reply_id');

        $lastAttachmentId = (int) $thread->attachments->max('id');
        foreach ($thread->replies as $reply) {
            $reply->attachments = $replyAttachments->get($reply->id, collect());
            $lastAttachmentId = max($lastAttachmentId, (int) $reply->attachments->max('id'));
        }

        // 詳細画面に実際に載せた分までを記録。権限確認やいいね用の参照では既読にしない。
        if ($incrementViews && $viewerUserId > 0) {
            DB::table('t_board_thread_reads')->upsert([
                'user_id' => $viewerUserId,
                'thread_id' => $threadId,
                'last_reply_id' => (int) $thread->replies->max('id'),
                'last_attachment_id' => $lastAttachmentId,
            ], ['user_id', 'thread_id'], ['last_reply_id', 'last_attachment_id']);
        }

        return $thread;
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function createThread(
        int $userId,
        string $userName,
        string $title,
        string $body,
        array $files = [],
    ): int {
        $storedPaths = [];

        DB::beginTransaction();
        try {
            $now = now();
            $threadId = DB::table('t_board_threads')->insertGetId([
                'title' => $title,
                'body' => $body,
                'author_user_id' => $userId,
                'author_name' => $userName,
                'view_count' => 0,
                'last_activity_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->storeAttachments($threadId, null, $files, $storedPaths);
            DB::commit();

            return $threadId;
        } catch (\Throwable $e) {
            DB::rollBack();
            Storage::disk('local')->delete($storedPaths);
            throw $e;
        }
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function createReply(
        int $threadId,
        int $userId,
        string $userName,
        string $body,
        array $files = [],
    ): int {
        $storedPaths = [];

        DB::beginTransaction();
        try {
            if (! DB::table('t_board_threads')->where('id', $threadId)->exists()) {
                throw new RuntimeException('掲示板の投稿が見つかりません。');
            }

            $now = now();
            $replyId = DB::table('t_board_replies')->insertGetId([
                'thread_id' => $threadId,
                'body' => $body,
                'author_user_id' => $userId,
                'author_name' => $userName,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->storeAttachments($threadId, $replyId, $files, $storedPaths);
            DB::table('t_board_threads')->where('id', $threadId)->update([
                'last_activity_at' => $now,
                'updated_at' => $now,
            ]);
            DB::commit();

            return $replyId;
        } catch (\Throwable $e) {
            DB::rollBack();
            Storage::disk('local')->delete($storedPaths);
            throw $e;
        }
    }

    /**
     * @return array{liked: bool, count: int}
     */
    public function toggleLike(int $threadId, int $userId): array
    {
        $liked = DB::transaction(function () use ($threadId, $userId): bool {
            $existing = DB::table('t_board_likes')
                ->where('thread_id', $threadId)
                ->where('user_id', $userId);

            if ($existing->exists()) {
                $existing->delete();

                return false;
            }

            DB::table('t_board_likes')->insert([
                'thread_id' => $threadId,
                'user_id' => $userId,
                'created_at' => now(),
            ]);

            return true;
        });

        return [
            'liked' => $liked,
            'count' => DB::table('t_board_likes')->where('thread_id', $threadId)->count()
                + (int) DB::table('t_board_threads')->where('id', $threadId)->value('legacy_like_count'),
        ];
    }

    public function findAttachment(int $attachmentId): ?object
    {
        return DB::table('t_board_attachments')->where('id', $attachmentId)->first();
    }

    public function deleteThread(int $threadId): bool
    {
        $attachments = DB::table('t_board_attachments')
            ->where('thread_id', $threadId)
            ->get(['disk', 'path']);

        $deleted = DB::transaction(function () use ($threadId): bool {
            DB::table('t_board_likes')->where('thread_id', $threadId)->delete();
            DB::table('t_board_attachments')->where('thread_id', $threadId)->delete();
            DB::table('t_board_replies')->where('thread_id', $threadId)->delete();

            return DB::table('t_board_threads')->where('id', $threadId)->delete() > 0;
        });

        if ($deleted) {
            $this->deleteStoredFiles($attachments);
        }

        return $deleted;
    }

    public function deleteReply(int $threadId, int $replyId): bool
    {
        $attachments = DB::table('t_board_attachments')
            ->where('thread_id', $threadId)
            ->where('reply_id', $replyId)
            ->get(['disk', 'path']);

        $deleted = DB::transaction(function () use ($threadId, $replyId): bool {
            DB::table('t_board_attachments')
                ->where('thread_id', $threadId)
                ->where('reply_id', $replyId)
                ->delete();

            $deletedReply = DB::table('t_board_replies')
                ->where('thread_id', $threadId)
                ->where('id', $replyId)
                ->delete() > 0;

            $latestReply = DB::table('t_board_replies')
                ->where('thread_id', $threadId)
                ->max('created_at');
            $threadCreated = DB::table('t_board_threads')->where('id', $threadId)->value('created_at');
            DB::table('t_board_threads')->where('id', $threadId)->update([
                'last_activity_at' => $latestReply ?: $threadCreated,
                'updated_at' => now(),
            ]);

            return $deletedReply;
        });

        if ($deleted) {
            $this->deleteStoredFiles($attachments);
        }

        return $deleted;
    }

    public function findReply(int $threadId, int $replyId): ?object
    {
        return DB::table('t_board_replies')
            ->where('thread_id', $threadId)
            ->where('id', $replyId)
            ->first();
    }

    private function attachmentsFor(int $threadId, ?int $replyId): Collection
    {
        $query = DB::table('t_board_attachments')->where('thread_id', $threadId);
        $replyId === null ? $query->whereNull('reply_id') : $query->where('reply_id', $replyId);

        return $query->orderBy('id')->get();
    }

    private function imageAttachmentsQuery(): Builder
    {
        return DB::table('t_board_attachments as attachments')
            ->join('t_board_threads as threads', 'threads.id', '=', 'attachments.thread_id')
            ->leftJoin('t_board_replies as replies', function ($join): void {
                $join->on('replies.id', '=', 'attachments.reply_id')
                    ->on('replies.thread_id', '=', 'attachments.thread_id');
            })
            ->where(function (Builder $images): void {
                $images->whereIn(DB::raw('LOWER(attachments.mime_type)'), [
                    'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                ]);

                foreach (['jpg', 'jpeg', 'png', 'gif', 'webp'] as $extension) {
                    $images->orWhereRaw('LOWER(attachments.original_name) LIKE ?', ['%.'.$extension]);
                }
            });
    }

    /**
     * @param  array<int, UploadedFile>  $files
     * @param  array<int, string>  $storedPaths
     */
    private function storeAttachments(int $threadId, ?int $replyId, array $files, array &$storedPaths): void
    {
        foreach (array_slice($files, 0, self::ATTACHMENT_LIMIT) as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                continue;
            }

            $extension = strtolower($file->getClientOriginalExtension());
            $filename = (string) Str::uuid().($extension !== '' ? '.'.$extension : '');
            $directory = 'board/'.$threadId.($replyId ? '/replies/'.$replyId : '/thread');
            $path = $file->storeAs($directory, $filename, 'local');
            if (! is_string($path)) {
                throw new RuntimeException('添付ファイルを保存できませんでした。');
            }
            $storedPaths[] = $path;

            $mimeType = strtolower((string) $file->getMimeType());
            $isImage = str_starts_with($mimeType, 'image/');

            DB::table('t_board_attachments')->insert([
                'thread_id' => $threadId,
                'reply_id' => $replyId,
                'disk' => 'local',
                'path' => $path,
                'original_name' => mb_substr(
                    preg_replace('/[\x00-\x1F\x7F]+/u', '_', $file->getClientOriginalName()) ?: 'attachment',
                    0,
                    255,
                ),
                'mime_type' => $mimeType,
                'size' => $file->getSize() ?: 0,
                'ai_analysis_status' => $isImage ? 'pending' : 'not_applicable',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function deleteStoredFiles(Collection $attachments): void
    {
        foreach ($attachments->groupBy('disk') as $disk => $rows) {
            Storage::disk((string) $disk)->delete($rows->pluck('path')->all());
        }
    }
}
