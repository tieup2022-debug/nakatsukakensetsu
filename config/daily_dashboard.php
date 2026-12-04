<?php

/*
|--------------------------------------------------------------------------
| 今日の現場ダッシュボード設定
|--------------------------------------------------------------------------
|
| 旧イントラ（Hi-WARE）からの自動同期・AI要約・クレーン／重機判定の設定。
| 認証情報や API キーは .env に置き、リポジトリには含めない。
|
*/

return [
    'sync' => [
        // 本番の定期同期を有効化するときに true にする
        'enabled' => (bool) env('HIWARE_DAILY_SYNC_ENABLED', false),
        'user' => (string) env('HIWARE_USER', ''),
        'password' => (string) env('HIWARE_PASSWORD', ''),
        // 定期同期で取得する旧掲示板一覧のページ数（1ページ=50件）
        'board_pages' => max(1, min(5, (int) env('HIWARE_DAILY_SYNC_PAGES', 1))),
        // 1回の同期で詳細を取得する最大スレッド数
        'board_limit' => max(1, min(100, (int) env('HIWARE_DAILY_SYNC_BOARD_LIMIT', 30))),
        // リクエスト間隔（ミリ秒）
        'delay_ms' => max(200, (int) env('HIWARE_DAILY_SYNC_DELAY_MS', 300)),
        // 旧イントラ「予定表 事務所」のパス
        'schedule_path' => (string) env('HIWARE_OFFICE_SCHEDULE_PATH', '/cgi-bin/gyoji/List.exe?gyoji/gyoji.ini_0000000001'),
    ],

    'ai' => [
        'enabled' => (bool) env('DAILY_DASHBOARD_AI_ENABLED', true),
        // auto: ANTHROPIC_API_KEY があれば Claude、なければ OPENAI_API_KEY で OpenAI、どちらもなければルール抽出
        'provider' => (string) env('DAILY_DASHBOARD_AI_PROVIDER', 'auto'),
        'anthropic_model' => (string) env('DAILY_DASHBOARD_ANTHROPIC_MODEL', env('GENBA3D_CHAT_MODEL', 'claude-sonnet-5-5')),
        'openai_model' => (string) env('DAILY_DASHBOARD_OPENAI_MODEL', env('OPENAI_VISION_MODEL', 'gpt-5.6-luna')),
        'max_tokens' => max(800, (int) env('DAILY_DASHBOARD_AI_MAX_TOKENS', 2500)),
    ],

    // 対象日の作業内容を抽出する際、何日前までの掲示板投稿を参照するか（金→月の3日間＋連休を考慮）
    'board_lookback_days' => max(1, min(14, (int) env('DAILY_DASHBOARD_BOARD_LOOKBACK_DAYS', 5))),

    // 重機・クレーン一覧で最上位に固定表示する優先クレーン（上から順に優先）
    'priority_crane_keywords' => [
        '親キリン',
        '親クレーン',
        '子キリン',
        '子クレーン',
    ],

    // クレーン・吊り作業系として「クレーン」タグでハイライトする機械名キーワード
    'crane_keywords' => [
        '親キリン',
        '子キリン',
        'キリン',
        'きりん',
        'ｷﾘﾝ',
        'クレーン',
        'ｸﾚｰﾝ',
        'ラフター',
        'ﾗﾌﾀｰ',
        'ユニック',
        'ﾕﾆｯｸ',
        'クローラー',
        'ｸﾛｰﾗｰ',
        'レッカー',
        'ﾚｯｶｰ',
    ],
];
