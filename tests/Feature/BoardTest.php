<?php

namespace Tests\Feature;

use App\Services\BoardService;
use App\Services\HiWareBoardImportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BoardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('m_user', function (Blueprint $table): void {
            $table->id();
            $table->string('user_name');
            $table->unsignedTinyInteger('permission')->default(3);
            $table->timestamp('deleted_at')->nullable();
        });

        $migration = require database_path('migrations/2026_08_26_000001_create_board_tables.php');
        $migration->up();
        $legacyMigration = require database_path('migrations/2026_08_26_000002_add_legacy_fields_to_board_tables.php');
        $legacyMigration->up();
        $imageAnalysisMigration = require database_path('migrations/2026_08_27_000001_add_ai_analysis_to_board_attachments.php');
        $imageAnalysisMigration->up();
        (require database_path('migrations/2026_12_26_000001_create_board_thread_reads_table.php'))->up();
        (require database_path('migrations/2026_12_26_000002_create_board_read_checkpoints_table.php'))->up();

        DB::table('m_user')->insert([
            [
                'id' => 1,
                'user_name' => '管理者',
                'permission' => 1,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'user_name' => '投稿者',
                'permission' => 3,
                'deleted_at' => null,
            ],
            [
                'id' => 3,
                'user_name' => '一般ユーザー',
                'permission' => 3,
                'deleted_at' => null,
            ],
        ]);
    }

    public function test_board_requires_login(): void
    {
        $this->get(route('board.index'))
            ->assertRedirect(route('login'));

        $this->get(route('board.images'))
            ->assertRedirect(route('login'));
    }

    public function test_read_state_is_private_to_the_viewer_and_requires_opening_the_article(): void
    {
        $id = $this->insertThread(2);
        $url = route('board.show', ['thread' => $id]);
        $list = route('board.index', ['q' => 'テスト', 'user_id' => 1]);
        $this->withSession(['login_user_id' => 3]);
        $this->get($list)->assertOk()->assertSee('>未読</span>', false)->assertDontSee('>既読</span>', false);
        $this->head($url)->assertOk();
        $this->get($url, ['Sec-Purpose' => 'prefetch'])->assertOk();
        $this->get(route('board.show', ['thread' => 99999]))->assertNotFound();
        $this->postJson(route('board.like', ['thread' => $id]))->assertOk();
        $this->assertDatabaseCount('t_board_thread_reads', 0);

        $this->get($url)->assertOk();
        $this->get($url)->assertOk();
        $this->assertDatabaseCount('t_board_thread_reads', 1);
        $this->assertDatabaseHas('t_board_thread_reads', ['user_id' => 3, 'thread_id' => $id]);
        $this->assertDatabaseHas('t_board_threads', ['id' => $id, 'view_count' => 2]);
        $this->assertSame(2, substr_count($this->get($list)->getContent(), '>既読</span>'));
        $this->withSession(['login_user_id' => 1])->get($list)
            ->assertOk()->assertDontSee('>既読</span>', false)->assertSee('>未読</span>', false);
        $this->withSession(['login_user_id' => 3])->get($list)
            ->assertOk()->assertSee('>既読</span>', false);
        $this->withSession(['login_user_id' => 2])->delete(route('board.destroy', ['thread' => $id]))
            ->assertRedirect(route('board.index'));
        $this->assertDatabaseCount('t_board_thread_reads', 0);
    }

    public function test_new_replies_and_delayed_photos_reopen_a_read_article_but_likes_do_not(): void
    {
        $this->freezeTime();
        $id = $this->insertThread(2);
        DB::table('t_board_threads')->where('id', $id)->update(['legacy_id' => '000000000000005']);
        $url = route('board.show', ['thread' => $id]);
        $unread = route('board.index', ['unread' => 1]);
        $this->withSession(['login_user_id' => 3]);
        $this->get($url)->assertOk();
        $service = app(BoardService::class);
        $service->toggleLike($id, 1);
        $this->get($unread)->assertOk()->assertSee('未読 0件');

        $reply = $service->createReply($id, 2, '投稿者', '同じ秒に返信');
        $this->get($unread)->assertSee('未読 1件')->assertSee('テスト投稿');
        $this->get($url)->assertSee('同じ秒に返信');
        $this->get($unread)->assertSee('未読 0件');
        $service->deleteReply($id, $reply);
        $this->get($unread)->assertSee('未読 0件');

        $photo = DB::table('t_board_attachments')->insertGetId([
            'thread_id' => $id, 'legacy_id' => '000000000000005:001',
            'path' => 'board/late.jpg', 'original_name' => 'late.jpg', 'mime_type' => 'image/jpeg',
            'created_at' => now()->subDays(3),
        ]);
        $this->get($unread)->assertSee('未読 1件');
        $this->get($url)->assertSee('late.jpg');
        $this->assertDatabaseHas('t_board_thread_reads', ['thread_id' => $id, 'user_id' => 3, 'last_attachment_id' => $photo]);
        $this->get($unread)->assertSee('未読 0件');
    }

    public function test_unread_filter_combines_with_ajax_search_and_pagination(): void
    {
        $read = $this->insertThread(2);
        DB::table('t_board_threads')->where('id', $read)->update(['title' => '日報（確認済み）']);
        $this->insertThread(3);
        for ($n = 1; $n <= 51; $n++) {
            $id = $this->insertThread(2);
            DB::table('t_board_threads')->where('id', $id)->update(['title' => '日報 '.$n]);
        }
        $this->withSession(['login_user_id' => 3])->get(route('board.show', ['thread' => $read]))->assertOk();
        $filters = ['unread' => 1, 'q' => '日報'];
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('board.index', $filters))->assertOk()
            ->assertSee('「日報」の検索結果：未読 51件')->assertSee('日報 51')
            ->assertDontSee('確認済み')->assertDontSee('テスト投稿')
            ->assertSee('unread=1')->assertSee('q='.rawurlencode('日報'));
        $this->get(route('board.index', $filters + ['page' => 2]))->assertOk()
            ->assertSee('日報 1')->assertDontSee('日報 51')->assertDontSee('確認済み');
    }

    public function test_mark_all_read_is_personal_and_covers_all_pages_even_with_a_search_filter(): void
    {
        $url = route('board.read-all');
        $this->post($url)->assertRedirect(route('login'));
        $this->withSession(['login_user_id' => 3])->get($url)->assertStatus(405);
        $this->assertDatabaseCount('t_board_read_checkpoints', 0);

        for ($n = 0; $n < 51; $n++) {
            $this->insertThread(2);
        }
        $id = $this->insertThread(2);
        DB::table('t_board_threads')->where('id', $id)->update(['title' => '工事日報']);
        $filters = ['q' => '工事日報', 'unread' => 1];
        $this->get(route('board.index', $filters), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('未読 1件')->assertSee('すべて既読にする')
            ->assertSee('検索条件や表示ページにかかわらず')->assertSee('action="'.$url.'"', false)
            ->assertSee('name="_token"', false);
        $this->post($url, $filters + ['user_id' => 2, 'last_thread_id' => 9999])
            ->assertRedirect(route('board.index', $filters))->assertSessionHas('status');
        $this->assertDatabaseHas('t_board_read_checkpoints', [
            'user_id' => 3, 'last_thread_id' => $id, 'last_reply_id' => 0, 'last_attachment_id' => 0,
        ]);
        $this->assertDatabaseCount('t_board_read_checkpoints', 1);
        $this->assertDatabaseCount('t_board_thread_reads', 0);
        $this->assertSame(0, (int) DB::table('t_board_threads')->sum('view_count'));
        $unread = route('board.index', ['unread' => 1]);
        $this->get($unread)->assertOk()->assertSee('未読 0件')->assertDontSee('すべて既読にする');
        $this->get(route('board.index', ['page' => 2]))->assertSee('>既読</span>', false)
            ->assertDontSee('>未読</span>', false);
        $this->withSession(['login_user_id' => 2])->get($unread)->assertOk()->assertSee('未読 52件');
    }

    public function test_only_activity_after_the_last_bulk_read_is_unread_until_viewed_or_cleared_again(): void
    {
        $this->freezeTime();
        $board = app(BoardService::class);
        $withReplies = $this->insertThread(2);
        $withPhotos = $this->insertThread(2);
        $addPhoto = fn (int $id) => DB::table('t_board_attachments')->insertGetId([
            'thread_id' => $id, 'path' => 'board/work.jpg', 'original_name' => 'work.jpg',
            'mime_type' => 'image/jpeg', 'created_at' => now()->subDays(3),
        ]);
        $board->createReply($withReplies, 2, '投稿者', '既存の返信');
        $addPhoto($withPhotos);
        $this->withSession(['login_user_id' => 3]);
        $this->get(route('board.show', ['thread' => $withReplies]))->assertOk();
        $unread = fn () => $board->paginateThreads('', viewerUserId: 3, unreadOnly: true);
        $this->post(route('board.read-all'))->assertRedirect(route('board.index'));
        $board->toggleLike($withPhotos, 2);
        $this->assertSame(0, $unread()->total());

        $new = $this->insertThread(2);
        DB::table('t_board_threads')->where('id', $new)->update(['created_at' => now()->subYear()]);
        $board->createReply($withReplies, 2, '投稿者', '新しい返信');
        $board->createReply($withReplies, 2, '投稿者', '追加の返信');
        $addPhoto($withReplies);
        $addPhoto($withPhotos);
        $this->assertEqualsCanonicalizing([$new, $withReplies, $withPhotos], $unread()->pluck('id')->all());
        $this->get(route('board.show', ['thread' => $withReplies]))->assertOk();
        $this->assertEqualsCanonicalizing([$new, $withPhotos], $unread()->pluck('id')->all());
        $this->post(route('board.read-all'))->assertRedirect(route('board.index'));
        $this->assertSame(0, $unread()->total());
        $this->assertDatabaseCount('t_board_read_checkpoints', 1);
        $addPhoto($withReplies);
        $this->assertSame([$withReplies], $unread()->pluck('id')->all());
    }

    public function test_user_can_create_search_and_view_a_thread_with_an_attachment(): void
    {
        Storage::fake('local');

        $response = $this->withSession(['login_user_id' => 2])
            ->post(route('board.store'), [
                'title' => '豊浜急傾斜 工事日報',
                'body' => "本日の作業内容です。\nhttps://example.com/report\n<script>alert('xss')</script>",
                'attachments' => [UploadedFile::fake()->createWithContent('daily.txt', 'daily report')],
            ]);

        $threadId = (int) DB::table('t_board_threads')->value('id');
        $response->assertRedirect(route('board.show', ['thread' => $threadId]));
        $this->assertDatabaseHas('t_board_threads', [
            'id' => $threadId,
            'author_user_id' => 2,
            'author_name' => '投稿者',
            'title' => '豊浜急傾斜 工事日報',
        ]);

        $attachment = DB::table('t_board_attachments')->first();
        $this->assertNotNull($attachment);
        Storage::disk('local')->assertExists($attachment->path);

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.index', ['q' => '豊浜']))
            ->assertOk()
            ->assertSee('豊浜急傾斜 工事日報');

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.show', ['thread' => $threadId]))
            ->assertOk()
            ->assertSee('https://example.com/report')
            ->assertDontSee("<script>alert('xss')</script>", false)
            ->assertSee('daily.txt');

        $this->assertSame(1, (int) DB::table('t_board_threads')->where('id', $threadId)->value('view_count'));
    }

    public function test_image_attachment_opens_as_an_inline_lightbox_instead_of_a_download(): void
    {
        Storage::fake('local');

        $this->withSession(['login_user_id' => 2])
            ->post(route('board.store'), [
                'title' => '現場写真',
                'body' => '作業状況です。',
                'attachments' => [UploadedFile::fake()->image('progress.jpg', 800, 600)],
            ]);

        $threadId = (int) DB::table('t_board_threads')->value('id');
        $attachment = DB::table('t_board_attachments')->first();

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.show', ['thread' => $threadId]))
            ->assertOk()
            ->assertSee('data-board-image-preview', false)
            ->assertSee('data-board-lightbox', false)
            ->assertSee(route('board.attachments.show', [
                'attachment' => $attachment->id,
                'inline' => 1,
            ]), false);

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.attachments.show', [
                'attachment' => $attachment->id,
                'inline' => 1,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg')
            ->assertHeader('content-disposition', 'inline');
    }

    public function test_incremental_search_returns_only_the_filtered_list_partial(): void
    {
        $matchingThreadId = $this->insertThread(authorUserId: 2);
        DB::table('t_board_threads')->where('id', $matchingThreadId)->update([
            'title' => '豊浜 工事日報',
        ]);
        DB::table('t_board_threads')->insert([
            'title' => '社内連絡',
            'body' => '別の投稿です。',
            'author_user_id' => 3,
            'author_name' => '一般ユーザー',
            'view_count' => 0,
            'last_activity_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession(['login_user_id' => 3])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('board.index', ['q' => '豊浜']))
            ->assertOk()
            ->assertSee('「豊浜」の検索結果：1件')
            ->assertSee('豊浜 工事日報')
            ->assertDontSee('社内連絡')
            ->assertDontSee('board-search-form');
    }

    public function test_search_finds_a_thread_by_analyzed_image_content(): void
    {
        $threadId = $this->insertThread(authorUserId: 2);
        DB::table('t_board_attachments')->insert([
            'thread_id' => $threadId,
            'reply_id' => null,
            'disk' => 'local',
            'path' => 'board/test/red-excavator.jpg',
            'original_name' => 'IMG_0001.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 100,
            'ai_description' => '赤い重機が魚礁の工事現場で作業している。',
            'ai_ocr_text' => 'R08魚礁',
            'ai_keywords' => '["赤い重機","魚礁"]',
            'ai_search_text' => '赤い重機 魚礁 油圧ショベル バックホウ ユンボ',
            'ai_analysis_status' => 'completed',
            'ai_analyzed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.index', ['q' => '赤い重機']))
            ->assertOk()
            ->assertSee('テスト投稿');

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.index', ['q' => 'ユンボ']))
            ->assertOk()
            ->assertSee('テスト投稿');
    }

    public function test_image_gallery_searches_image_content_and_filters_by_author_and_date(): void
    {
        $redThreadId = $this->insertThread(authorUserId: 2);
        DB::table('t_board_threads')->where('id', $redThreadId)->update([
            'title' => '魚礁工事 写真',
            'body' => '海岸での施工状況です。',
            'author_name' => '投稿者',
            'created_at' => '2026-08-10 09:00:00',
        ]);
        $redImageId = DB::table('t_board_attachments')->insertGetId([
            'thread_id' => $redThreadId,
            'reply_id' => null,
            'disk' => 'local',
            'path' => 'board/test/red-excavator.jpg',
            'original_name' => 'IMG_RED.JPG',
            'mime_type' => 'application/octet-stream',
            'size' => 100,
            'ai_description' => '赤い重機が魚礁工事をしている。',
            'ai_search_text' => '赤い 重機 魚礁 バックホウ',
            'ai_analysis_status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('t_board_attachments')->insert([
            'thread_id' => $redThreadId,
            'reply_id' => null,
            'disk' => 'local',
            'path' => 'board/test/report.pdf',
            'original_name' => '施工報告.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'ai_analysis_status' => 'not_applicable',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $blueThreadId = $this->insertThread(authorUserId: 3);
        DB::table('t_board_threads')->where('id', $blueThreadId)->update([
            'title' => '会社資材置場',
            'author_name' => '一般ユーザー',
            'created_at' => '2026-07-01 09:00:00',
        ]);
        DB::table('t_board_attachments')->insert([
            'thread_id' => $blueThreadId,
            'reply_id' => null,
            'disk' => 'local',
            'path' => 'board/test/blue-crane.png',
            'original_name' => 'blue-crane.png',
            'mime_type' => 'image/png',
            'size' => 100,
            'ai_description' => '青いクレーン車が停車している。',
            'ai_search_text' => '青い クレーン車 資材置場',
            'ai_analysis_status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.images'))
            ->assertOk()
            ->assertSee('画像：全2件')
            ->assertSee('魚礁工事 写真')
            ->assertSee('会社資材置場')
            ->assertDontSee('施工報告.pdf')
            ->assertSee('data-board-lightbox', false);

        foreach (['author', 'oldest'] as $sort) {
            $this->withSession(['login_user_id' => 3])
                ->get(route('board.images', ['sort' => $sort]))
                ->assertOk()
                ->assertViewHas('images', fn ($images) => $images->first()->thread_id === $blueThreadId);
        }
        $this->withSession(['login_user_id' => 3])
            ->get(route('board.images', ['sort' => 'invalid']))
            ->assertOk()
            ->assertViewHas('sort', 'newest')
            ->assertViewHas('images', fn ($images) => $images->first()->thread_id === $redThreadId);

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.images', ['q' => '赤い 重機', 'sort' => 'author']))
            ->assertOk()
            ->assertSee('条件に一致する画像：1件')
            ->assertSee('魚礁工事 写真')
            ->assertDontSee('会社資材置場');

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.images', [
                'author' => '一般ユーザー',
                'from' => '2026-07-01',
                'to' => '2026-07-31',
            ]))
            ->assertOk()
            ->assertSee('条件に一致する画像：1件')
            ->assertSee('会社資材置場')
            ->assertDontSee('魚礁工事 写真');

        $this->withSession(['login_user_id' => 3])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('board.images', ['q' => '魚礁']))
            ->assertOk()
            ->assertSee('魚礁工事 写真')
            ->assertDontSee('board-image-search-form');

        Storage::fake('local');
        Storage::disk('local')->put('board/test/red-excavator.jpg', 'legacy image');
        $this->withSession(['login_user_id' => 3])
            ->get(route('board.attachments.show', ['attachment' => $redImageId, 'inline' => 1]))
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg')
            ->assertHeader('content-disposition', 'inline');
    }

    public function test_board_uses_japan_time_for_imported_and_dx_posts_replies_and_gallery_dates(): void
    {
        config(['app.datetime_storage_timezone' => 'UTC', 'app.display_timezone' => 'Asia/Tokyo']);
        $legacy = app(HiWareBoardImportService::class)->import([
            'legacy_id' => '202612171730001', 'title' => '工事日報：intra',
            'created_at' => '2026-12-17 17:30:00',
            'replies' => [[
                'legacy_id' => '202612171810001', 'body' => '旧返信', 'created_at' => '2026-12-17 18:10:00',
            ]],
        ], '', true)['thread_id'];
        $legacyReply = DB::table('t_board_replies')->value('id');
        $dx = $this->insertThread(2);
        DB::table('t_board_threads')->where('id', $dx)->update([
            'created_at' => '2026-12-17 12:00:00', 'last_activity_at' => '2026-12-17 12:00:00',
        ]);
        $this->withSession(['login_user_id' => 3]);
        $this->get(route('board.index'))->assertOk()
            ->assertSeeInOrder(['2026/12/17 21:00', '2026/12/17 18:10']);
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(15, 5));
        $service = app(BoardService::class);
        $dxReply = $service->createReply($legacy, 3, 'DX', '新返信');
        $this->travelBack();
        $this->get(route('board.index'))->assertOk()
            ->assertSeeInOrder(['2026/12/18 00:05', '2026/12/17 21:00']);
        $this->get(route('board.show', ['thread' => $legacy]))->assertOk()
            ->assertSeeInOrder(['2026/12/17 17:30', '2026/12/17 18:10', '2026/12/18 00:05'])
            ->assertDontSee('2026/12/18 02:30');
        $this->assertSame($dx, $service->adjacentThreads($service->findThread($legacy))['next']->id);

        foreach ([[$legacy, null], [$legacy, $legacyReply], [$dx, null], [$legacy, $dxReply]] as $i => [$thread, $reply]) {
            DB::table('t_board_attachments')->insert([
                'thread_id' => $thread, 'reply_id' => $reply, 'disk' => 'local',
                'path' => "board/$i.jpg", 'original_name' => "$i.jpg", 'mime_type' => 'image/jpeg',
            ]);
        }
        $this->get(route('board.images', ['from' => '2026-12-17', 'to' => '2026-12-17']))
            ->assertOk()->assertSee('条件に一致する画像：3件')
            ->assertSeeInOrder(['2026/12/17 21:00', '2026/12/17 18:10', '2026/12/17 17:30'])
            ->assertDontSee('2026/12/18');
        $this->get(route('board.images', ['from' => '2026-12-18']))
            ->assertOk()->assertSee('条件に一致する画像：1件')->assertSee('2026/12/18 00:05');

        config(['app.datetime_storage_timezone' => 'Asia/Tokyo']);
        $this->get(route('board.show', ['thread' => $dx]))->assertOk()->assertSee('2026/12/17 12:00');
    }

    public function test_image_post_types_use_the_parent_subject_and_combine_with_gallery_filters(): void
    {
        $titles = [
            '工事日報：桧倉川', '豊浜 工事 日報', '【ＡＢＣ連絡事項】工事日報の提出',
            '【ABC連絡事項】予定', 'ＡbＣ　連絡事項', 'お知らせ',
        ];
        foreach ($titles as $i => $title) {
            $threadId = $this->insertThread(2);
            DB::table('t_board_threads')->where('id', $threadId)->update([
                'title' => $title, 'body' => '工事日報 ABC連絡事項', 'created_at' => '2026-11-01 09:00:00',
            ]);
            $replyId = $i === 0 ? DB::table('t_board_replies')->insertGetId([
                'thread_id' => $threadId, 'body' => '施工状況', 'author_name' => '返信者',
                'created_at' => '2026-12-17 14:00:00',
            ]) : null;
            DB::table('t_board_attachments')->insert([
                'thread_id' => $threadId, 'reply_id' => $replyId, 'disk' => 'local',
                'path' => "board/test/$i.jpg", 'original_name' => "$i.jpg", 'mime_type' => 'image/jpeg',
            ]);
        }

        $this->withSession(['login_user_id' => 3]);
        foreach (['report' => [0, 1], 'abc' => [2, 3, 4], 'other' => [5]] as $type => $indices) {
            $response = $this->get(route('board.images', ['type' => $type]))->assertOk()
                ->assertSee('投稿種別')->assertSee('value="'.$type.'" selected', false)
                ->assertSee('条件に一致する画像：'.count($indices).'件');
            $this->assertEqualsCanonicalizing(
                array_values(array_intersect_key($titles, array_flip($indices))),
                $response->viewData('images')->pluck('thread_title')->all(),
            );
        }
        $this->get(route('board.images', ['type' => 'invalid']))
            ->assertOk()->assertViewHas('postType', '')->assertSee('画像：全6件');

        $filters = ['author' => '返信者', 'from' => '2026-12-17', 'to' => '2026-12-17', 'q' => '施工', 'sort' => 'author'];
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('board.images', ['type' => 'report'] + $filters))
            ->assertOk()->assertSee('条件に一致する画像：1件')->assertSee('桧倉川')->assertSee('返信画像')
            ->assertDontSee('board-image-search-form');
        $this->get(route('board.images', ['type' => 'other'] + $filters))
            ->assertOk()->assertSee('該当する画像はありません。');
    }

    public function test_image_post_type_is_preserved_on_the_next_page(): void
    {
        $thread = $this->insertThread(2);
        DB::table('t_board_threads')->where('id', $thread)->update(['title' => '工事日報：豊浜']);
        DB::table('t_board_attachments')->insert(array_fill(0, 31, [
            'thread_id' => $thread, 'disk' => 'local', 'path' => 'board/test/site.jpg',
            'original_name' => 'site.jpg', 'mime_type' => 'image/jpeg',
        ]));
        $page = $this->withSession(['login_user_id' => 3])
            ->get(route('board.images', ['type' => 'report', 'sort' => 'author']))->assertOk()
            ->viewData('images');
        $this->assertStringContainsString('type=report', $page->nextPageUrl());
        $this->assertStringContainsString('sort=author', $page->nextPageUrl());
        $this->get($page->nextPageUrl())->assertOk()
            ->assertViewHas('images', fn ($images) => $images->count() === 1 && $images->total() === 31);
    }

    public function test_user_can_reply_and_toggle_like_once_per_account(): void
    {
        $threadId = $this->insertThread(authorUserId: 2);

        $this->withSession(['login_user_id' => 3])
            ->post(route('board.replies.store', ['thread' => $threadId]), [
                'body' => '確認しました。',
            ])
            ->assertRedirect(route('board.show', ['thread' => $threadId]).'#replies');

        $this->assertDatabaseHas('t_board_replies', [
            'thread_id' => $threadId,
            'author_user_id' => 3,
            'author_name' => '一般ユーザー',
            'body' => '確認しました。',
        ]);

        $this->withSession(['login_user_id' => 3])
            ->post(route('board.like', ['thread' => $threadId]))
            ->assertRedirect(route('board.show', ['thread' => $threadId]));
        $this->assertSame(1, DB::table('t_board_likes')->count());

        $this->withSession(['login_user_id' => 3])
            ->post(route('board.like', ['thread' => $threadId]));
        $this->assertSame(0, DB::table('t_board_likes')->count());
    }

    public function test_only_author_or_admin_can_delete_a_thread(): void
    {
        $threadId = $this->insertThread(authorUserId: 2);

        $this->withSession(['login_user_id' => 3])
            ->delete(route('board.destroy', ['thread' => $threadId]))
            ->assertForbidden();
        $this->assertDatabaseHas('t_board_threads', ['id' => $threadId]);

        $this->withSession(['login_user_id' => 1])
            ->delete(route('board.destroy', ['thread' => $threadId]))
            ->assertRedirect(route('board.index'));
        $this->assertDatabaseMissing('t_board_threads', ['id' => $threadId]);
    }

    public function test_attachment_count_and_file_type_are_validated(): void
    {
        Storage::fake('local');
        $tooMany = [];
        for ($i = 0; $i < 6; $i++) {
            $tooMany[] = UploadedFile::fake()->createWithContent('file-'.$i.'.txt', 'test');
        }

        $this->withSession(['login_user_id' => 2])
            ->from(route('board.create'))
            ->post(route('board.store'), [
                'title' => '添付数テスト',
                'body' => '本文',
                'attachments' => $tooMany,
            ])
            ->assertSessionHasErrors('attachments');

        $this->withSession(['login_user_id' => 2])
            ->from(route('board.create'))
            ->post(route('board.store'), [
                'title' => '添付形式テスト',
                'body' => '本文',
                'attachments' => [UploadedFile::fake()->createWithContent('script.php', '<?php echo 1;')],
            ])
            ->assertSessionHasErrors('attachments.0');

        $this->assertSame(0, DB::table('t_board_threads')->count());
    }

    public function test_article_navigation_matches_list_order_including_ties_and_endpoints(): void
    {
        $service = app(BoardService::class);
        foreach ([null, '2026-10-20 09:00:00', '2026-10-23 09:00:00', '2026-10-20 09:00:00', null] as $activity) {
            $id = $this->insertThread(2);
            DB::table('t_board_threads')->where('id', $id)->update(['last_activity_at' => $activity]);
        }
        $deleted = $this->insertThread(2);
        $service->deleteThread($deleted);
        $ordered = $service->paginateThreads('')->items();

        foreach ($ordered as $index => $thread) {
            $neighbors = $service->adjacentThreads($thread);
            $this->assertSame($ordered[$index - 1]->id ?? null, $neighbors['previous']->id ?? null);
            $this->assertSame($ordered[$index + 1]->id ?? null, $neighbors['next']->id ?? null);
        }

        $this->withSession(['login_user_id' => 3])
            ->get(route('board.show', ['thread' => $ordered[1]->id]))
            ->assertOk()
            ->assertSee('前の記事')
            ->assertSee('次の記事')
            ->assertSee('href="'.route('board.show', ['thread' => $ordered[0]->id]).'"', false)
            ->assertSee('href="'.route('board.show', ['thread' => $ordered[2]->id]).'"', false);
    }

    private function insertThread(int $authorUserId): int
    {
        return DB::table('t_board_threads')->insertGetId([
            'title' => 'テスト投稿',
            'body' => 'テスト本文',
            'author_user_id' => $authorUserId,
            'author_name' => '投稿者',
            'author_email' => null,
            'view_count' => 0,
            'last_activity_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
