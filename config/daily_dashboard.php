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
        // auto: OpenAIを使い、未設定・障害時は自動抽出。Claude は明示指定時だけ使う。
        'provider' => (string) env('DAILY_DASHBOARD_AI_PROVIDER', 'auto'),
        'anthropic_model' => (string) env('DAILY_DASHBOARD_ANTHROPIC_MODEL', env('GENBA3D_CHAT_MODEL', 'claude-sonnet-5-5')),
        'openai_model' => (string) env('DAILY_DASHBOARD_OPENAI_MODEL', env('OPENAI_TEXT_MODEL', 'gpt-5.4-mini')),
        'openai_max_tokens' => max(800, (int) env('DAILY_DASHBOARD_OPENAI_MAX_TOKENS', 8192)),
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

    // 現場マスタ名（例: R08大沢・R08吉岡）と日報上の漁港名・工区名・表記ゆれを結ぶ別名辞書
    'site_aliases' => [
        '大沢' => ['朝日漁港', '朝日船揚場', '朝日東護岸', '朝日', '大沢漁港', '大沢海岸'],
        '吉岡' => ['吉岡漁港', '吉岡岸壁', '吉岡船揚'],
        '滝ノ下' => ['滝の下', '滝ノ下治山', '滝の下治山'],
        '重内' => ['幸連橋', '重内橋', '新間', '原口', '初神', '虎ノ沢', '虎の沢'],
        '豊浜' => ['豊浜急傾斜', '福島川'],
        '岩部' => ['岩部線', 'A140', 'A150', 'A170', '浦和', '板橋'],
        '桧倉' => ['桧倉支線', '桧倉林道', '桧倉維持'],
        '木古内' => ['木古内漁港'],
    ],
];
