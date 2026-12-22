<?php

namespace Tests\Feature;

use App\Services\HiWareBoardCrawler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DailyDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'assignments.master_type.staff' => '1',
            'assignments.master_type.vehicle' => '2',
            'assignments.master_type.equipment' => '3',
            'assignments.company.workplace_name' => '会社',
            'assignments.company.soumu_staff_type' => 4,
            'services.anthropic.api_key' => '',
            'services.openai.api_key' => '',
            'daily_dashboard.ai.enabled' => true,
            'daily_dashboard.ai.provider' => 'auto',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('m_user', function (Blueprint $table): void {
            $table->id();
            $table->string('user_name');
            $table->unsignedTinyInteger('permission')->default(3);
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('m_staff', function (Blueprint $table): void {
            $table->id();
            $table->string('staff_name');
            $table->unsignedTinyInteger('staff_type');
            $table->unsignedInteger('sort_number')->default(0);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('m_workplace', function (Blueprint $table): void {
            $table->id();
            $table->string('workplace_name');
            $table->boolean('active_flg')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('m_vehicle', function (Blueprint $table): void {
            $table->id();
            $table->string('vehicle_name');
            $table->unsignedTinyInteger('vehicle_type');
            $table->unsignedInteger('sort_number')->default(0);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('t_assignment', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workplace_id');
            $table->date('work_date');
            $table->unsignedBigInteger('master_id');
            $table->string('master_type');
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('t_absence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('staff_id');
            $table->date('work_date');
            $table->boolean('absence_flg')->default(true);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        // 既存マイグレーションを適用
        foreach ([
            'database/migrations/2026_04_24_000001_create_t_paid_leave_requests_table.php',
            'database/migrations/2026_07_21_000001_add_leave_days_and_entry_type_to_paid_leave_requests.php',
            'database/migrations/2026_05_26_000001_create_t_vehicle_unavailable_table.php',
            'database/migrations/2026_05_26_000002_add_note_to_t_vehicle_unavailable_table.php',
            'database/migrations/2026_08_26_000001_create_board_tables.php',
            'database/migrations/2026_08_26_000002_add_legacy_fields_to_board_tables.php',
            'database/migrations/2026_12_02_000001_create_daily_dashboard_tables.php',
        ] as $file) {
            $migration = require base_path($file);
            $migration->up();
        }

        $now = now();
        DB::table('m_user')->insert([
            ['id' => 1, 'user_name' => '中塚専務', 'permission' => 1, 'staff_id' => null, 'deleted_at' => null],
            ['id' => 2, 'user_name' => '現場担当者', 'permission' => 2, 'staff_id' => 1, 'deleted_at' => null],
            ['id' => 3, 'user_name' => '一般閲覧者', 'permission' => 3, 'staff_id' => 3, 'deleted_at' => null],
        ]);
        DB::table('m_staff')->insert([
            ['id' => 1, 'staff_name' => '村田 亮介', 'staff_type' => 1, 'sort_number' => 1, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'staff_name' => '住吉 正己', 'staff_type' => 2, 'sort_number' => 2, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'staff_name' => '佐藤 太郎', 'staff_type' => 3, 'sort_number' => 3, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'staff_name' => '鈴木 花子', 'staff_type' => 3, 'sort_number' => 4, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 5, 'staff_name' => '龍川 慎', 'staff_type' => 1, 'sort_number' => 5, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('m_workplace')->insert([
            ['id' => 10, 'workplace_name' => 'R08-11 吉岡', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 20, 'workplace_name' => 'R08-16 大沢', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 30, 'workplace_name' => '会社', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('m_vehicle')->insert([
            ['id' => 101, 'vehicle_name' => '25tラフタークレーン', 'vehicle_type' => 2, 'sort_number' => 1, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 102, 'vehicle_name' => '4tダンプ', 'vehicle_type' => 1, 'sort_number' => 2, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 103, 'vehicle_name' => 'バックホウ0.45', 'vehicle_type' => 2, 'sort_number' => 3, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function test_dashboard_requires_login(): void
    {
        $this->get(route('top.daily.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_dashboard_combines_assignments_reports_cranes_schedules_absences_and_unavailable_machines(): void
    {
        $workDate = '2026-11-30'; // 月曜日

        // 配置データ（吉岡にクレーン＋技術者・OP・車両、大沢に技術者）
        DB::table('t_assignment')->insert([
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 1, 'master_type' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 2, 'master_type' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 101, 'master_type' => '3', 'created_at' => now(), 'updated_at' => now()],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 102, 'master_type' => '2', 'created_at' => now(), 'updated_at' => now()],
            ['workplace_id' => 20, 'work_date' => $workDate, 'master_id' => 5, 'master_type' => '1', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 金曜日の工事日報（月曜日の作業＋波浪注意の特記）
        DB::table('t_board_threads')->insert([
            [
                'title' => '工事日報：吉岡漁港',
                'body' => "[1]今日の作業：\n型枠組立\n[2]月曜日の作業：\n25tラフタークレーンで被覆ブロック吊込・据付\n[3]特記事項：\n波浪注意。午前中のうねり次第で作業中止判断。",
                'author_name' => '村田 亮介',
                'created_at' => '2026-11-27 17:30:00',
                'updated_at' => '2026-11-27 17:30:00',
                'last_activity_at' => '2026-11-27 17:30:00',
            ],
            [
                'title' => '工事日報：複数現場',
                'body' => "■本日の作業■\n大沢：測量\n■明日の作業■\n大沢：海岸護岸の床掘作業\n福島トンネル：資材整理\n■特記事項■\n特になし",
                'author_name' => '龍川 慎',
                'created_at' => '2026-11-29 17:00:00',
                'updated_at' => '2026-11-29 17:00:00',
                'last_activity_at' => '2026-11-29 17:00:00',
            ],
        ]);

        // 事務所予定表
        DB::table('t_intranet_schedules')->insert([
            'schedule_date' => $workDate,
            'start_time' => '10:00',
            'title' => '安全会議',
            'location' => '本社2F',
            'assignee' => '中塚専務',
            'note' => '幹部出席',
            'source_key' => sha1('2026-11-30|10:00|安全会議'),
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 休み・承認済み有給
        DB::table('t_absence')->insert([
            'staff_id' => 3,
            'work_date' => $workDate,
            'absence_flg' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('t_paid_leave_requests')->insert([
            'applicant_staff_id' => 4,
            'applicant_user_id' => 3,
            'starts_at' => $workDate.' 08:00:00',
            'ends_at' => $workDate.' 12:00:00',
            'leave_days' => 0.5,
            'entry_type' => 'application',
            'status' => 'approved',
            'reason' => '通院のため',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 使用不可機械
        DB::table('t_vehicle_unavailable')->insert([
            'vehicle_id' => 103,
            'start_date' => '2026-11-29',
            'end_date' => '2026-12-02',
            'reason_type' => 3,
            'note' => '油圧ホース交換',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => $workDate]));

        $response->assertOk()
            ->assertViewIs('top.daily_dashboard')
            ->assertSee('今日の現場ダッシュボード')
            ->assertSee('25tラフタークレーン')
            ->assertSee('R08-11 吉岡')
            ->assertSee('被覆ブロック吊込・据付')
            ->assertSee('波浪注意')
            ->assertSee('R08-16 大沢')
            ->assertSee('海岸護岸の床掘作業')
            ->assertSee('安全会議')
            ->assertSee('佐藤 太郎')
            ->assertSee('鈴木 花子')
            ->assertSee('有給（半日）')
            ->assertSee('バックホウ0.45')
            ->assertSee('油圧ホース交換');
    }

    public static function summaryProviders(): array
    {
        return ['auto selects OpenAI with both keys' => ['auto'], 'explicit legacy provider' => ['anthropic']];
    }

    #[DataProvider('summaryProviders')]
    public function test_ai_summary_uses_the_selected_provider_and_caches_result(string $provider): void
    {
        config([
            'services.anthropic.api_key' => 'test-anthropic-key',
            'services.openai.api_key' => 'test-openai-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'daily_dashboard.ai.provider' => $provider,
            'daily_dashboard.ai.openai_model' => 'test-text',
        ]);

        $workDate = '2026-11-30';
        DB::table('t_assignment')->insert([
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 1, 'master_type' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 101, 'master_type' => '3', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $threadId = DB::table('t_board_threads')->insertGetId([
            'title' => '工事日報：吉岡',
            'body' => "[2]月曜日の作業：\nブロック据付",
            'author_name' => '村田 亮介',
            'created_at' => '2026-11-27 17:00:00',
            'updated_at' => '2026-11-27 17:00:00',
            'last_activity_at' => '2026-11-27 17:00:00',
        ]);

        $aiJson = json_encode([
            'sites' => [
                '10' => [
                    'today_work' => 'AI要約：吉岡岸壁でブロック据付を実施予定。',
                    'alert_note' => '強風予報のため吊作業は午前中に集中実施。',
                    'alert_level' => 'warn',
                    'alert_badge' => '強風注意',
                    'source_thread_id' => $threadId,
                ],
            ],
            'machine_purposes' => [
                '10:101' => '岸壁ブロックの吊込・据付作業',
            ],
            'unmatched_reports' => [],
        ], JSON_UNESCAPED_UNICODE);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'model' => 'test-text',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => $aiJson]],
                ]],
            ]),
            'https://api.anthropic.com/v1/messages' => Http::response([
                'model' => 'claude-sonnet-5-5',
                'content' => [
                    ['type' => 'text', 'text' => $aiJson],
                ],
            ], 200),
        ]);

        // 1回目: AI呼び出しが実行されキャッシュ保存される
        $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => $workDate]))
            ->assertOk()
            ->assertSee('AI要約')
            ->assertSee('AI要約：吉岡岸壁でブロック据付を実施予定。')
            ->assertSee('岸壁ブロックの吊込・据付作業')
            ->assertSee('強風注意');

        // 2回目: 同一データなのでキャッシュが使われ追加HTTP呼び出しされない
        $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => $workDate]))
            ->assertOk()
            ->assertSee('AI要約：吉岡岸壁でブロック据付を実施予定。');

        Http::assertSentCount(1);
        if ($provider === 'auto') {
            Http::assertSent(fn ($r) => $r->url() === 'https://api.openai.test/v1/responses'
                && $r->hasHeader('Authorization', 'Bearer test-openai-key')
                && $r['store'] === false && $r['model'] === 'test-text'
                && $r['text']['format']['type'] === 'json_object');
        } else {
            Http::assertSent(fn ($r) => $r->url() === 'https://api.anthropic.com/v1/messages');
        }
    }

    public function test_ai_error_falls_back_gracefully_to_rule_based_summary(): void
    {
        config([
            'services.anthropic.api_key' => 'test-anthropic-key',
            'services.openai.api_key' => 'invalid-test-key',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'daily_dashboard.ai.provider' => 'auto',
        ]);

        $workDate = '2026-11-30';
        DB::table('t_assignment')->insert([
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 1, 'master_type' => '1', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('t_board_threads')->insert([
            'title' => '工事日報：吉岡',
            'body' => "[2]月曜日の作業：\nフォールバック確認作業",
            'author_name' => '村田 亮介',
            'created_at' => '2026-11-27 17:00:00',
            'updated_at' => '2026-11-27 17:00:00',
            'last_activity_at' => '2026-11-27 17:00:00',
        ]);

        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['error' => ['code' => 'invalid_api_key']], 401),
        ]);

        $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => $workDate]))
            ->assertOk()
            ->assertSee('自動抽出')
            ->assertSee('フォールバック確認作業');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.openai.test/v1/responses');
    }

    public function test_manager_can_save_and_clear_memo_while_regular_user_is_forbidden(): void
    {
        $workDate = '2026-11-30';
        DB::table('t_assignment')->insert([
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 1, 'master_type' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 101, 'master_type' => '3', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 一般ユーザー（権限3）は保存・更新不可（NakatsukaManager が設定トップへリダイレクト）
        $this->withSession(['login_user_id' => 3])
            ->postJson(route('top.daily.dashboard.memo'), [
                'work_date' => $workDate,
                'workplace_id' => 10,
                'memo' => '一般ユーザーメモ',
            ])
            ->assertRedirect(route('top.setting'));

        $this->withSession(['login_user_id' => 3])
            ->post(route('top.daily.dashboard.refresh'), ['work_date' => $workDate])
            ->assertRedirect(route('top.setting'));

        $this->assertSame(0, DB::table('t_daily_dashboard_memos')->count());

        // マスター（権限1）は補完メモを保存できる
        $this->withSession(['login_user_id' => 1])
            ->postJson(route('top.daily.dashboard.memo'), [
                'work_date' => $workDate,
                'workplace_id' => 10,
                'memo' => 'クレーンは8:30にABCセンター出発予定',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('updated_by_name', '中塚専務');

        // 一般ユーザーからも閲覧できる
        $this->withSession(['login_user_id' => 3])
            ->get(route('top.daily.dashboard', ['work_date' => $workDate]))
            ->assertOk()
            ->assertSee('クレーンは8:30にABCセンター出発予定')
            ->assertDontSee('js-dd-memo-form');

        // 空文字送信で削除
        $this->withSession(['login_user_id' => 2])
            ->postJson(route('top.daily.dashboard.memo'), [
                'work_date' => $workDate,
                'workplace_id' => 10,
                'memo' => '   ',
            ])
            ->assertOk()
            ->assertJsonPath('memo', '');

        $this->assertSame(0, DB::table('t_daily_dashboard_memos')->count());
    }

    public function test_sync_intranet_daily_command_imports_board_and_office_schedule(): void
    {
        config([
            'daily_dashboard.sync.user' => 'test-user',
            'daily_dashboard.sync.password' => 'test-pass',
        ]);

        // 同期範囲内に古いキャンセル済み予定を入れておく
        DB::table('t_intranet_schedules')->insert([
            'schedule_date' => '2026-11-30',
            'start_time' => '15:00',
            'title' => 'キャンセル済み会議',
            'source_key' => 'stale-key',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $scheduleHtml = <<<'HTML'
<table>
    <tr><th>日付</th><th>時間</th><th>件名</th><th>場所</th><th>担当</th><th>備考</th></tr>
    <tr><td>'26年11月30日(月)</td><td>09:00</td><td>朝礼・工程調整</td><td>本社</td><td>中塚専務</td><td></td></tr>
    <tr><td>'26年12月01日(火)</td><td>13:30</td><td>現場検査</td><td>吉岡</td><td>村田</td><td>立会あり</td></tr>
</table>
HTML;

        $mockCrawler = Mockery::mock(HiWareBoardCrawler::class);
        $mockCrawler->shouldReceive('login')->once()->with('test-user', 'test-pass');
        $mockCrawler->shouldReceive('listPage')->once()->with(1)->andReturn([
            'page' => 1,
            'total_pages' => 1,
            'threads' => [[
                'legacy_id' => '000000000066017',
                'title' => '工事日報：吉岡',
                'author_name' => '村田 亮介',
                'view_count' => 12,
                'legacy_like_count' => 1,
                'last_activity_at' => '2026-11-29 17:10:00',
                'detail_url' => 'http://intra.e-nakatsuka.com/cgi-bin/Board/wb_Threadcont.exe?board/gyomu.ini+g+000000000066017+0',
            ]],
        ]);
        $mockCrawler->shouldReceive('thread')->once()->andReturn([
            'legacy_id' => '000000000066017',
            'title' => '工事日報：吉岡',
            'body' => "[1]今日の作業：\n型枠解体\n[2]明日の作業：\nブロック据付",
            'author_name' => '村田 亮介',
            'author_email' => 'murata@example.com',
            'created_at' => '2026-11-29 17:10:00',
            'view_count' => 12,
            'legacy_like_count' => 1,
            'attachments' => [],
            'replies' => [],
        ]);
        $mockCrawler->shouldReceive('officeScheduleHtml')->once()->andReturn($scheduleHtml);

        $this->app->instance(HiWareBoardCrawler::class, $mockCrawler);

        $this->artisan('intranet:sync-daily', ['--date' => '2026-11-30'])
            ->assertExitCode(0);

        $this->assertDatabaseHas('t_board_threads', [
            'legacy_id' => '000000000066017',
            'title' => '工事日報：吉岡',
        ]);
        $this->assertDatabaseHas('t_intranet_schedules', [
            'schedule_date' => '2026-11-30',
            'title' => '朝礼・工程調整',
        ]);
        // キャンセル済み予定は同期範囲内なので消えている
        $this->assertDatabaseMissing('t_intranet_schedules', [
            'source_key' => 'stale-key',
        ]);
        $this->assertDatabaseHas('t_daily_dashboard_summaries', [
            'work_date' => '2026-11-30',
        ]);
    }

    public function test_oya_and_ko_kirin_are_tagged_as_crane_at_top_and_author_is_shown_with_quotes(): void
    {
        $workDate = '2026-12-03';
        $now = now();

        DB::table('m_vehicle')->insert([
            ['id' => 201, 'vehicle_name' => '173 親キリン', 'vehicle_type' => 2, 'sort_number' => 20, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 202, 'vehicle_name' => '137 子キリン', 'vehicle_type' => 2, 'sort_number' => 21, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // 吉岡にラフタークレーン・バックホウ、大沢に親キリン・子キリン（workplace_id が後ろでも最上位に来るべき）
        DB::table('t_assignment')->insert([
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 1, 'master_type' => '1', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 101, 'master_type' => '3', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 10, 'work_date' => $workDate, 'master_id' => 103, 'master_type' => '3', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 20, 'work_date' => $workDate, 'master_id' => 5, 'master_type' => '1', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 20, 'work_date' => $workDate, 'master_id' => 202, 'master_type' => '3', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 20, 'work_date' => $workDate, 'master_id' => 201, 'master_type' => '3', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('t_board_threads')->insert([
            'title' => '工事日報：大沢',
            'body' => "[1]今日の作業：\n落石防護柵の吊り込み作業\n[3]特記事項：\n強風注意",
            'author_name' => '龍川 慎',
            'created_at' => $workDate.' 17:00:00',
            'updated_at' => $workDate.' 17:00:00',
            'last_activity_at' => $workDate.' 17:00:00',
        ]);

        $response = $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => $workDate]));

        $response->assertOk()
            ->assertSee('投稿者：龍川 慎')
            ->assertSee('（投稿：龍川 慎）');

        $dashboard = $response->viewData('dashboard');
        $movements = $dashboard['crane_movements'];

        $this->assertSame(
            ['173 親キリン', '137 子キリン', '25tラフタークレーン', 'バックホウ0.45'],
            array_column($movements, 'machine_name')
        );
        $this->assertTrue($movements[0]['is_crane']);
        $this->assertTrue($movements[1]['is_crane']);
        $this->assertTrue($movements[2]['is_crane']);
        $this->assertFalse($movements[3]['is_crane']);
        $this->assertSame(3, $dashboard['kpis']['cranes']);
    }

    public function test_saturday_shows_report_driven_sites_without_hyphen_prefixes_separates_parked_machines_and_renders_kpi_modals(): void
    {
        $saturday = '2026-12-05'; // 土曜日
        $friday = '2026-12-04';   // 金曜日
        $now = now();

        // 本番と同じハイフン無し現場名マスタを再構成
        DB::table('m_workplace')->delete();
        DB::table('m_workplace')->insert([
            ['id' => 10, 'workplace_name' => 'R08吉岡', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 20, 'workplace_name' => 'R08大沢', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 30, 'workplace_name' => 'R08滝ノ下', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 40, 'workplace_name' => 'R08岩部線', 'active_flg' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // 12/5(土) の配置:
        // - R08滝ノ下: 社員1名＋重機1台
        // - R08吉岡: 社員0名＋重機1台（協力会社のみ稼働）
        // - R08大沢: 配置0件（社員0・機械0だが金曜の日報で明日作業あり）
        // - R08岩部線: 社員0名＋重機1台（金曜の日報は「[2]月曜日の作業」なので土曜は留置のみ）
        DB::table('t_assignment')->insert([
            ['workplace_id' => 30, 'work_date' => $saturday, 'master_id' => 1, 'master_type' => '1', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 30, 'work_date' => $saturday, 'master_id' => 101, 'master_type' => '3', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 10, 'work_date' => $saturday, 'master_id' => 103, 'master_type' => '3', 'created_at' => $now, 'updated_at' => $now],
            ['workplace_id' => 40, 'work_date' => $saturday, 'master_id' => 102, 'master_type' => '2', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('t_board_threads')->insert([
            [
                'title' => '工事日報：吉岡漁港',
                'body' => "[1]今日の作業：上部コンクリート取壊し\n[2]明日の作業：上部コンクリート取壊し、コン殻場内運搬\n[3]特記事項：明日泰豊さんのみ作業します。",
                'author_name' => '成沢 仁',
                'created_at' => $friday.' 17:31:45',
                'updated_at' => $friday.' 17:31:45',
                'last_activity_at' => $friday.' 17:31:45',
            ],
            [
                'title' => '工事日報：№1820',
                'body' => "[1]今日の作業：\n朝日漁港：型枠加工、セパアンカー削孔\n[2]明日の作業：\n朝日漁港：本日続き\n大沢漁港：既設ブロック移設\n[3]特記事項：\n波がそれほど高くなく作業しやすい日でした",
                'author_name' => '龍川 慎',
                'created_at' => $friday.' 18:10:00',
                'updated_at' => $friday.' 18:10:00',
                'last_activity_at' => $friday.' 18:10:00',
            ],
            [
                'title' => '工事日報：滝の下',
                'body' => "[1]今日の作業：掘削\n[2]明日の作業：法枠組立作業\n[3]特記事項：特になし",
                'author_name' => '村田 亮介',
                'created_at' => $friday.' 17:50:00',
                'updated_at' => $friday.' 17:50:00',
                'last_activity_at' => $friday.' 17:50:00',
            ],
            [
                'title' => '工事日報：岩部線',
                'body' => "[1]今日の作業：アンカー削孔\n[2]月曜日の作業：落石防護網設置\n[3]特記事項：土曜休工",
                'author_name' => '佐藤 太郎',
                'created_at' => $friday.' 17:40:00',
                'updated_at' => $friday.' 17:40:00',
                'last_activity_at' => $friday.' 17:40:00',
            ],
        ]);

        $response = $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => $saturday]));

        $response->assertOk()
            ->assertSee('R08吉岡')
            ->assertSee('上部コンクリート取壊し、コン殻場内運搬')
            ->assertSee('投稿者：成沢 仁')
            ->assertSee('R08大沢')
            ->assertSee('朝日漁港：本日続き')
            ->assertSee('大沢漁港：既設ブロック移設')
            ->assertSee('前日内容：')
            ->assertSee('R08滝ノ下')
            ->assertSee('法枠組立作業')
            ->assertSee('日報より稼働（社員配置なし）')
            ->assertSee('ddKpiModalSites', false)
            ->assertSee('ddKpiModalStaff', false)
            ->assertSee('ddKpiModalMachines', false)
            ->assertSee('ddKpiModalSchedules', false);

        $dashboard = $response->viewData('dashboard');
        $this->assertSame(3, $dashboard['kpis']['active_sites']);
        $this->assertSame(2, $dashboard['kpis']['report_only_sites']);
        $this->assertSame(1, $dashboard['kpis']['parked_sites']);
        $this->assertSame(['R08吉岡', 'R08大沢', 'R08滝ノ下'], array_column($dashboard['sites'], 'workplace_name'));
        $this->assertSame(['R08岩部線'], array_column($dashboard['parked_sites'], 'workplace_name'));

        // 土曜夕方に定型「[2]明日の作業」で投稿された日報は、日曜(12/06)に誤表示されず月曜(12/07)に反映される
        DB::table('t_board_threads')->insert([
            'title' => '工事日報：吉岡漁港（土曜分）',
            'body' => "[1]今日の作業：上部コン取壊し完了\n[2]明日の作業：月曜からの型枠組立準備\n[3]特記事項：特になし",
            'author_name' => '成沢 仁',
            'created_at' => $saturday.' 17:30:00',
            'updated_at' => $saturday.' 17:30:00',
            'last_activity_at' => $saturday.' 17:30:00',
        ]);

        $sundayRes = $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => '2026-12-06']))
            ->assertOk();
        $this->assertSame(0, $sundayRes->viewData('dashboard')['kpis']['active_sites']);

        $mondayRes = $this->withSession(['login_user_id' => 1])
            ->get(route('top.daily.dashboard', ['work_date' => '2026-12-07']))
            ->assertOk()
            ->assertSee('月曜からの型枠組立準備')
            ->assertSee('落石防護網設置');
        $this->assertSame(4, $mondayRes->viewData('dashboard')['kpis']['active_sites']);
    }
}
