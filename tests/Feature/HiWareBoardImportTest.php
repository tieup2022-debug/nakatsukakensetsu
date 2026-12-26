<?php

namespace Tests\Feature;

use App\Services\HiWareBoardCrawler;
use App\Services\HiWareBoardImportService;
use App\Services\HiWarePhotoSync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HiWareBoardImportTest extends TestCase
{
    private string $exportRoot;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Storage::fake('local');

        Schema::create('m_user', function (Blueprint $table): void {
            $table->id();
            $table->string('user_name');
            $table->timestamp('deleted_at')->nullable();
        });
        (require database_path('migrations/2026_08_26_000001_create_board_tables.php'))->up();
        (require database_path('migrations/2026_08_26_000002_add_legacy_fields_to_board_tables.php'))->up();

        DB::table('m_user')->insert(['id' => 7, 'user_name' => '住吉 秀美', 'deleted_at' => null]);
        $this->exportRoot = storage_path('framework/testing/hiware-import-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->exportRoot.'/attachments/000000000000014');
        file_put_contents($this->exportRoot.'/attachments/000000000000014/001-test.pdf', 'PDF fixture');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->exportRoot);
        parent::tearDown();
    }

    public function test_it_imports_and_updates_legacy_thread_without_duplicates(): void
    {
        $record = [
            'legacy_id' => '000000000000014',
            'title' => '中塚建設掲示板について',
            'body' => '旧本文',
            'author_name' => '住吉 秀美',
            'author_email' => 'sumiyoshi@example.test',
            'created_at' => '2001-04-19 17:54:39',
            'last_activity_at' => '2001-04-19 18:35:00',
            'view_count' => 18,
            'legacy_like_count' => 3,
            'attachments' => [[
                'index' => 1,
                'path' => 'attachments/000000000000014/001-test.pdf',
                'original_name' => 'test.pdf',
                'mime_type' => 'application/pdf',
                'size' => 11,
            ]],
            'replies' => [[
                'legacy_id' => '000000000000018',
                'body' => '旧返信',
                'author_name' => '木村 修',
                'author_email' => 'osamu@example.test',
                'created_at' => '2001-04-19 18:35:00',
                'legacy_like_count' => 2,
                'attachments' => [],
            ]],
        ];

        $service = app(HiWareBoardImportService::class);
        $first = $service->import($record, $this->exportRoot);
        $record['view_count'] = 25;
        $second = $service->import($record, $this->exportRoot);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame(1, DB::table('t_board_threads')->count());
        $this->assertSame(1, DB::table('t_board_replies')->count());
        $this->assertSame(1, DB::table('t_board_attachments')->count());
        $this->assertDatabaseHas('t_board_threads', [
            'legacy_id' => '000000000000014',
            'author_user_id' => 7,
            'view_count' => 25,
            'legacy_like_count' => 3,
        ]);
        $this->assertDatabaseHas('t_board_replies', [
            'legacy_id' => '000000000000018',
            'author_user_id' => null,
            'legacy_like_count' => 2,
        ]);
        $attachment = DB::table('t_board_attachments')->first();
        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_photos_are_bounded_by_post_date_and_resumable_without_overwriting_dx(): void
    {
        $photo = ['index' => 2, 'original_name' => 'work.png', 'source_url' => 'http://intra.e-nakatsuka.com/cgi-bin/Board/ShowData.exe?work.png'];
        $id = '000000000000014';
        $entry = ['legacy_id' => $id, 'title' => '日報', 'last_activity_at' => '2026-12-25 01:00:00',
            'detail_url' => 'http://intra.e-nakatsuka.com/cgi-bin/Board/wb_Threadcont.exe?board/gyomu.ini+g+'.$id.'+0'];
        $record = $entry + [
            'created_at' => '2026-12-01 00:00:00', 'body' => '旧本文', 'attachments' => [
                ['index' => 1, 'original_name' => 'private.pdf'], $photo,
            ],
            'replies' => [
                ['legacy_id' => '000000000000015', 'created_at' => '2026-12-24 23:59:59', 'attachments' => [$photo]],
                ['legacy_id' => '000000000000016', 'created_at' => '2026-12-25 00:00:00', 'attachments' => [$photo]],
            ],
        ];
        $importer = app(HiWareBoardImportService::class);
        $importer->import(['body' => 'DX本文'] + $record, $this->exportRoot, skipAttachments: true);
        $crawler = \Mockery::mock(HiWareBoardCrawler::class);
        $crawler->shouldReceive('listPage')->times(3)->andReturn(['page' => 1, 'total_pages' => 1, 'threads' => [$entry]]);
        $crawler->shouldReceive('thread')->twice()->andReturn($record);
        $crawler->shouldReceive('download')->times(4)->andReturnUsing(function ($url, $file) {
            File::ensureDirectoryExists(dirname($file));
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

            return ['size' => filesize($file), 'mime_type' => 'application/octet-stream'];
        });
        $service = new HiWarePhotoSync($crawler, $importer);
        $run = fn ($dry) => $service->run('2026-12-01', '2026-12-24', $dry, 3, fn ($line) => null);
        $this->assertSame(2, $run(true)['images']);
        $this->assertDatabaseCount('t_board_attachments', 0);
        $this->assertSame(2, $run(false)['images']);
        $this->assertSame(0, $run(false)['checked']);
        $this->assertDatabaseCount('t_board_attachments', 2);
        $this->assertDatabaseHas('t_board_threads', ['legacy_id' => $id, 'body' => 'DX本文']);
        $this->assertDatabaseHas('t_board_attachments', ['legacy_id' => $id.':002', 'mime_type' => 'image/png']);
        $this->assertDatabaseHas('t_board_attachments', ['legacy_id' => '000000000000015:002']);
        (require database_path('migrations/2026_08_27_000001_add_ai_analysis_to_board_attachments.php'))->up();
        $this->assertTrue($service->verifyGallery('2026-12-01', '2026-12-24', function ($line) {
            $this->assertStringContainsString('DX画像一覧 2枚 / 最新投稿日 2026-12-24 / intra検証 2枚 / 読取異常 0枚', $line);
        }));
        foreach (DB::table('t_board_attachments')->pluck('path') as $file) {
            Storage::disk('local')->assertExists($file);
        }
        Storage::disk('local')->delete($file);
        $this->assertFalse($service->verifyGallery('2026-12-01', '2026-12-24', fn ($line) => null));
    }

    public function test_missing_list_dates_use_reply_dates_and_stop_on_older_page(): void
    {
        $crawler = \Mockery::mock(HiWareBoardCrawler::class);
        foreach ([1 => '2026-12-24', 2 => '2026-11-28'] as $page => $day) {
            $id = sprintf('%015d', $page);
            $url = 'http://intra.e-nakatsuka.com/cgi-bin/Board/wb_Threadcont.exe?board/gyomu.ini+g+'.$id.'+0';
            $entry = ['legacy_id' => $id, 'title' => '日報', 'detail_url' => $url, 'last_activity_at' => null];
            $crawler->shouldReceive('listPage')->with($page)->once()->andReturn(['page' => $page, 'total_pages' => 999, 'threads' => [$entry]]);
            $crawler->shouldReceive('thread')->with($url)->twice()->andReturn($entry + [
                'created_at' => '2026-11-20 10:00:00',
                'replies' => [['created_at' => $day.' 10:00:00']],
            ]);
        }
        $service = new HiWarePhotoSync($crawler, app(HiWareBoardImportService::class));
        $result = $service->run('2026-12-01', '2026-12-24', true, 5, fn ($line) => null);
        $this->assertSame(2, $result['checked']);
        $this->assertSame(0, $result['errors']);
    }

    public function test_rolling_photo_sync_picks_up_late_replies_after_the_meeting_without_duplicate_downloads(): void
    {
        (require database_path('migrations/2026_08_27_000001_add_ai_analysis_to_board_attachments.php'))->up();
        config(['daily_dashboard.sync.user' => 'user', 'daily_dashboard.sync.password' => 'pass']);
        $this->travelTo(Carbon::parse('2026-12-26 17:00:00', 'Asia/Tokyo'));
        $entry = $this->photoEntry(14);
        $photo = ['index' => 1, 'original_name' => 'work.png', 'source_url' => 'http://intra.e-nakatsuka.com/cgi-bin/Board/ShowData.exe?work.png'];
        $record = $entry + [
            'created_at' => '2026-12-25 22:00:00', 'attachments' => [$photo], 'replies' => [],
        ];
        $crawler = $this->mock(HiWareBoardCrawler::class);
        $crawler->shouldReceive('login')->times(3);
        $crawler->shouldReceive('listPage')->with(1)->times(3)->andReturn(['page' => 1, 'total_pages' => 1, 'threads' => [$entry]]);
        $crawler->shouldReceive('thread')->with($entry['detail_url'])->andReturnUsing(function () use (&$record) {
            return $record;
        });
        $crawler->shouldReceive('download')->twice()->andReturnUsing(function ($url, $file) {
            File::ensureDirectoryExists(dirname($file));
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

            return [];
        });
        $run = fn () => $this->artisan('intranet:sync-daily', [
            '--recent-photos' => true, '--skip-board' => true, '--skip-schedule' => true, '--skip-summary' => true,
        ]);
        $run()->expectsOutputToContain('写真同期 2026-12-20 ～ 2026-12-26')->assertSuccessful();
        $this->assertDatabaseCount('t_board_attachments', 1);
        $this->travel(15)->minutes();
        $record['replies'][] = ['legacy_id' => '000000000000015', 'created_at' => '2026-12-26 17:09:00', 'attachments' => [$photo]];
        $run()->expectsOutputToContain('写真 1枚 / 残り 0件 / 失敗 0件')->assertSuccessful();
        $run()->expectsOutputToContain('写真 0枚 / 残り 0件 / 失敗 0件')->assertSuccessful();
        $this->assertDatabaseCount('t_board_attachments', 2);
        $this->assertDatabaseHas('t_board_attachments', ['legacy_id' => '000000000000015:001', 'ai_analysis_status' => 'unprocessed']);
    }

    public function test_rolling_window_uses_japanese_dates_across_years_and_rejects_conflicting_options(): void
    {
        (require database_path('migrations/2026_08_27_000001_add_ai_analysis_to_board_attachments.php'))->up();
        $this->travelTo(Carbon::parse('2026-12-31 15:01:00', 'UTC'));
        config(['daily_dashboard.sync.user' => 'user', 'daily_dashboard.sync.password' => 'pass']);
        $entry = $this->photoEntry(31);
        $entry['last_activity_at'] = '2026-12-25 23:59:59';
        $crawler = $this->mock(HiWareBoardCrawler::class);
        $crawler->shouldReceive('login')->once();
        $crawler->shouldReceive('listPage')->once()->andReturn(['page' => 1, 'total_pages' => 1, 'threads' => [$entry]]);
        $args = ['--recent-photos' => true, '--skip-board' => true, '--skip-schedule' => true, '--skip-summary' => true];
        $this->artisan('intranet:sync-daily', $args + ['--photos-from' => '2026-12-01'])->assertFailed();
        $this->artisan('intranet:sync-daily', $args + ['--dry-run' => true])
            ->expectsOutputToContain('写真同期 2026-12-26 ～ 2027-01-01 : 一覧対象 0件')
            ->assertSuccessful();
    }

    public function test_rolling_sync_prioritizes_unchecked_threads_and_revisits_older_pages_next_day(): void
    {
        $crawler = $this->mock(HiWareBoardCrawler::class);
        foreach ([1, 2] as $page) {
            $entry = $this->photoEntry($page);
            $entry['last_activity_at'] = '2026-12-26 09:00:00';
            $crawler->shouldReceive('listPage')->with($page)->times(4)->andReturn(['page' => $page, 'total_pages' => 2, 'threads' => [$entry]]);
            $crawler->shouldReceive('thread')->with($entry['detail_url'])->times($page === 1 ? 3 : 2)
                ->andReturn($entry + ['created_at' => '2026-12-26 09:00:00', 'replies' => []]);
        }
        $sync = app(HiWarePhotoSync::class);
        $run = fn ($day, $limit) => $sync->run('2026-12-21', $day, false, $limit, fn ($line) => null, rolling: true);
        $this->assertSame(1, $run('2026-12-26', 1)['remaining']);
        $this->assertSame(1, $run('2026-12-26', 1)['remaining']);
        $this->assertSame(1, $run('2026-12-26', 20)['checked']);
        $this->assertSame(2, $run('2026-12-27', 20)['checked']);
    }

    private function photoEntry(int $n): array
    {
        $id = sprintf('%015d', $n);

        return [
            'legacy_id' => $id,
            'title' => '日報',
            'last_activity_at' => null,
            'detail_url' => 'http://intra.e-nakatsuka.com/cgi-bin/Board/wb_Threadcont.exe?board/gyomu.ini+g+'.$id.'+0',
        ];
    }

    public function test_it_rejects_an_attachment_without_a_downloaded_path(): void
    {
        $record = [
            'legacy_id' => '000000000000014',
            'title' => '旧投稿',
            'body' => '本文',
            'author_name' => '住吉 秀美',
            'created_at' => '2001-04-19 17:54:39',
            'attachments' => [[
                'index' => 1,
                'original_name' => 'missing.jpg',
            ]],
            'replies' => [],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('添付ファイルの保存先情報がありません。');

        app(HiWareBoardImportService::class)->import($record, $this->exportRoot);
    }
}
