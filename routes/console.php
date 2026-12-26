<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:database')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->when(fn () => (bool) config('backup.database.schedule_enabled'));

Schedule::command('board:analyze-images --limit='.(int) config('services.board_image_analysis.scheduled_limit', 2))
    ->everyMinute()
    ->withoutOverlapping(10)
    ->when(fn () => (bool) config('services.board_image_analysis.enabled', true)
        && trim((string) config('services.openai.api_key')) !== '');

// 旧イントラの最新掲示板日報・事務所予定表を自動同期し、今日の現場ダッシュボードを事前更新する
$intranetSyncEnabled = fn (): bool => (bool) config('daily_dashboard.sync.enabled', false)
    && trim((string) config('daily_dashboard.sync.user', '')) !== ''
    && trim((string) config('daily_dashboard.sync.password', '')) !== '';

// .github/workflows/sync-intranet-daily.yml の実行時刻（UTC）と合わせる。
foreach (['05:45', '06:30', '12:15', '17:00', '17:15', '17:30', '17:45', '19:00'] as $syncTime) {
    Schedule::command('intranet:sync-daily --recent-photos')
        ->timezone('Asia/Tokyo')
        ->dailyAt($syncTime)
        ->withoutOverlapping(15)
        ->when($intranetSyncEnabled);
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
