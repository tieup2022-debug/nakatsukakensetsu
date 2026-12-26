<?php

namespace App\Console\Commands;

use App\Exceptions\HiWareAuthenticationException;
use App\Services\DailyDashboardService;
use App\Services\HiWareBoardCrawler;
use App\Services\HiWareBoardImportService;
use App\Services\HiWarePhotoSync;
use App\Services\HiWareScheduleParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * 旧イントラ（Hi-WARE）の最新掲示板投稿（日報等）と「予定表 事務所」を読み取り専用で同期し、
 * 今日の現場ダッシュボードのサマリーキャッシュを更新するコマンド。
 */
class SyncIntranetDailyCommand extends Command
{
    protected $signature = 'intranet:sync-daily
                            {--user= : 旧Hi-WAREログインID（省略時は HIWARE_USER）}
                            {--password-file= : パスワード1行を保存した権限0600ファイル（省略時は HIWARE_PASSWORD）}
                            {--pages= : 掲示板一覧の取得ページ数（既定は config）}
                            {--limit= : 詳細を取得する新規・更新スレッド上限（既定は config）}
                            {--date= : サマリー再生成対象日 YYYY-MM-DD（省略時は当日＋既定作業日）}
                            {--skip-board : 掲示板同期をスキップ}
                            {--skip-schedule : 事務所予定表の同期をスキップ}
                            {--skip-summary : ダッシュボードサマリー再生成をスキップ}
                            {--recent-photos : 日本時間の当日を含む直近7日間の写真を継続補完}
                            {--photos-from= : 写真を補完する開始日（YYYY-MM-DD）}
                            {--photos-until= : 写真を補完する終了日（YYYY-MM-DD）}
                            {--photo-limit= : 一回に写真の有無を確認する投稿数（通常50件、継続補完は200件）}
                            {--dry-run : DB書き込みを行わず取得件数のみ確認}';

    protected $description = '旧Hi-WARE掲示板の最新投稿と事務所予定表を同期し、今日の現場ダッシュボードを更新します。';

    public function handle(
        HiWareBoardCrawler $crawler,
        HiWareBoardImportService $importService,
        HiWareScheduleParser $scheduleParser,
        DailyDashboardService $dashboardService,
    ): int {
        $skipBoard = (bool) $this->option('skip-board');
        $skipSchedule = (bool) $this->option('skip-schedule');
        $skipSummary = (bool) $this->option('skip-summary');
        $dryRun = (bool) $this->option('dry-run');
        $from = (string) $this->option('photos-from');
        $until = (string) $this->option('photos-until');
        $recent = (bool) $this->option('recent-photos');
        if ($recent) {
            if ($from !== '' || $until !== '') {
                $this->error('--recent-photos と写真の開始日・終了日は同時に指定できません。');

                return self::FAILURE;
            }
            $today = now('Asia/Tokyo');
            $from = $today->copy()->subDays(6)->toDateString();
            $until = $today->toDateString();
        }
        $photos = $from !== '' || $until !== '';
        if ($photos && validator(['from' => $from, 'until' => $until], [
            'from' => 'required|date_format:Y-m-d',
            'until' => 'required|date_format:Y-m-d|after_or_equal:from',
        ])->fails()) {
            $this->error('写真の開始日と終了日を確認してください。');

            return self::FAILURE;
        }

        if (! $skipBoard || ! $skipSchedule || $photos) {
            $user = trim((string) ($this->option('user') ?: config('daily_dashboard.sync.user', '')));
            try {
                $password = $this->resolvePassword();
            } catch (\Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if ($user === '' || $password === '') {
                $this->error('旧Hi-WAREのログイン情報が未設定です（.env に HIWARE_USER / HIWARE_PASSWORD を設定するか、--user / --password-file を指定してください）。');

                return self::FAILURE;
            }

            $this->info('旧Hi-WAREへログインしています...');
            try {
                $crawler->login($user, $password);
            } catch (\Throwable $e) {
                $this->error('ログイン失敗: '.$e->getMessage());

                return self::FAILURE;
            } finally {
                unset($password);
            }
            $this->info('ログイン成功（読み取り専用モード）。');
        }

        try {
            if (! $skipBoard) {
                $this->syncBoard($crawler, $importService, $dryRun);
            }

            if (! $skipSchedule) {
                $this->syncOfficeSchedule($crawler, $scheduleParser, $dryRun);
            }

            if (! $skipSummary && ! $dryRun) {
                $this->refreshDashboardSummaries($dashboardService);
            }

            if ($photos) {
                $sync = new HiWarePhotoSync($crawler, $importService);
                $limit = (int) ($this->option('photo-limit') ?? ($recent ? 200 : 50));
                $result = $sync->run($from, $until, $dryRun, max(1, min(500, $limit)), fn ($line) => $this->line($line), $recent);
                $this->info(sprintf('%s: 確認 %d件 / 写真 %d枚 / 残り %d件 / 失敗 %d件',
                    $dryRun ? '写真検証のみ' : '写真追加', $result['checked'], $result['images'], $result['remaining'], $result['errors']));
                if (! $sync->verifyGallery($from, $until, fn ($line) => $this->line($line)) || $result['errors']) {
                    return self::FAILURE;
                }
            }
        } catch (HiWareAuthenticationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('同期中にエラーが発生しました: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('イントラ日次同期が完了しました。');

        return self::SUCCESS;
    }

    private function syncBoard(
        HiWareBoardCrawler $crawler,
        HiWareBoardImportService $importService,
        bool $dryRun,
    ): void {
        if (! Schema::hasTable('t_board_threads')) {
            $this->warn('t_board_threads テーブルが無いため掲示板同期をスキップしました。');

            return;
        }

        $pages = max(1, (int) ($this->option('pages') ?: config('daily_dashboard.sync.board_pages', 1)));
        $limit = max(1, (int) ($this->option('limit') ?: config('daily_dashboard.sync.board_limit', 30)));

        $candidates = [];
        for ($page = 1; $page <= $pages; $page++) {
            $list = $crawler->listPage($page);
            foreach ((array) ($list['threads'] ?? []) as $thread) {
                $legacyId = (string) ($thread['legacy_id'] ?? '');
                if ($legacyId !== '' && ! isset($candidates[$legacyId])) {
                    $candidates[$legacyId] = $thread;
                }
            }
        }

        if ($candidates === []) {
            $this->warn('掲示板一覧から投稿を取得できませんでした。');

            return;
        }

        $existingByLegacy = DB::table('t_board_threads')
            ->whereIn('legacy_id', array_keys($candidates))
            ->get(['legacy_id', 'last_activity_at'])
            ->keyBy('legacy_id');

        $toFetch = [];
        foreach ($candidates as $legacyId => $item) {
            $existing = $existingByLegacy->get($legacyId);
            if (! $existing) {
                $toFetch[$legacyId] = $item;

                continue;
            }
            $incomingActivity = (string) ($item['last_activity_at'] ?? '');
            $storedActivity = (string) ($existing->last_activity_at ?? '');
            if ($incomingActivity !== '' && $incomingActivity > $storedActivity) {
                $toFetch[$legacyId] = $item;
            }
        }

        $toFetch = array_slice($toFetch, 0, $limit, true);
        $this->info(sprintf('掲示板: 一覧 %d件中、新規・更新対象 %d件を処理します。', count($candidates), count($toFetch)));

        if ($dryRun) {
            return;
        }

        $created = 0;
        $updated = 0;
        foreach ($toFetch as $legacyId => $listRecord) {
            try {
                $record = $crawler->thread((string) $listRecord['detail_url']);
                $record['title'] = $record['title'] ?: ($listRecord['title'] ?? '');
                $record['view_count'] = max((int) ($record['view_count'] ?? 0), (int) ($listRecord['view_count'] ?? 0));
                $record['last_activity_at'] = $listRecord['last_activity_at'] ?? null;
                $record['legacy_like_count'] = (int) ($listRecord['legacy_like_count'] ?? 0);

                $result = $importService->import($record, storage_path('app/private'), skipAttachments: true);
                if ($result['created']) {
                    $created++;
                } else {
                    $updated++;
                }
            } catch (HiWareAuthenticationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->warn(sprintf('  [掲示板 %s] スキップ: %s', $legacyId, $e->getMessage()));
            }
        }

        $this->info(sprintf('掲示板同期完了: 新規 %d件 / 更新 %d件', $created, $updated));
    }

    private function syncOfficeSchedule(
        HiWareBoardCrawler $crawler,
        HiWareScheduleParser $scheduleParser,
        bool $dryRun,
    ): void {
        if (! Schema::hasTable('t_intranet_schedules')) {
            $this->warn('t_intranet_schedules テーブルが無いため予定表同期をスキップしました。');

            return;
        }

        $schedulePath = (string) config('daily_dashboard.sync.schedule_path', HiWareBoardCrawler::OFFICE_SCHEDULE_PATH);
        $rawHtml = $crawler->officeScheduleHtml($schedulePath);
        $items = $scheduleParser->parse($rawHtml);

        $this->info(sprintf('事務所予定表: %d件の予定を解析しました。', count($items)));

        if ($dryRun || $items === []) {
            return;
        }

        $dates = array_column($items, 'schedule_date');
        sort($dates);
        $minDate = $dates[0];
        $maxDate = $dates[array_key_last($dates)];
        $now = now();

        DB::transaction(function () use ($items, $minDate, $maxDate, $now): void {
            $incomingKeys = array_column($items, 'source_key');

            // 取得した期間内のキャンセル済み予定を整理する
            DB::table('t_intranet_schedules')
                ->whereBetween('schedule_date', [$minDate, $maxDate])
                ->whereNotIn('source_key', $incomingKeys)
                ->delete();

            $rows = array_map(static fn (array $item): array => [
                'schedule_date' => $item['schedule_date'],
                'start_time' => $item['start_time'],
                'title' => $item['title'],
                'location' => $item['location'],
                'assignee' => $item['assignee'],
                'note' => $item['note'],
                'source_key' => $item['source_key'],
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], $items);

            DB::table('t_intranet_schedules')->upsert(
                $rows,
                ['source_key'],
                ['schedule_date', 'start_time', 'title', 'location', 'assignee', 'note', 'synced_at', 'updated_at']
            );
        });

        $this->info(sprintf('事務所予定表を保存しました（%s 〜 %s）。', $minDate, $maxDate));
    }

    private function refreshDashboardSummaries(DailyDashboardService $dashboardService): void
    {
        $explicitDate = trim((string) $this->option('date'));
        $targetDates = [];

        if ($explicitDate !== '') {
            $targetDates[] = $dashboardService->normalizeDate($explicitDate);
        } else {
            $today = now()->format('Y-m-d');
            $tomorrow = now()->copy()->addDay()->format('Y-m-d');
            $defaultDate = function_exists('defaultWorkDate') ? defaultWorkDate() : $tomorrow;
            $targetDates = array_values(array_unique([$today, $tomorrow, $defaultDate]));
        }

        foreach ($targetDates as $date) {
            $res = $dashboardService->refreshSummary($date, force: true);
            $this->info(sprintf(
                'ダッシュボード要約更新 [%s]: %s（対象現場 %d件）',
                $date,
                $res['generated_by'] === 'ai' ? 'AI('.($res['model_name'] ?? '').')' : 'ルール抽出',
                $res['site_count'],
            ));
        }
    }

    private function resolvePassword(): string
    {
        $passwordFile = trim((string) $this->option('password-file'));
        if ($passwordFile !== '') {
            $resolved = realpath($passwordFile);
            if ($resolved === false || ! is_file($resolved)) {
                throw new RuntimeException('パスワードファイルが見つかりません。');
            }
            $permissions = fileperms($resolved);
            if ($permissions === false || ($permissions & 0077) !== 0) {
                throw new RuntimeException('パスワードファイルの権限を0600にしてください。');
            }

            return rtrim((string) file_get_contents($resolved), "\r\n");
        }

        return trim((string) config('daily_dashboard.sync.password', ''));
    }
}
