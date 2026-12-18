<?php

namespace Tests\Feature;

use App\Services\HiWareBoardImportService;
use Illuminate\Database\Schema\Blueprint;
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
        $crawler = \Mockery::mock(\App\Services\HiWareBoardCrawler::class);
        $crawler->shouldReceive('listPage')->times(3)->andReturn(['page' => 1, 'total_pages' => 1, 'threads' => [$entry]]);
        $crawler->shouldReceive('thread')->twice()->andReturn($record);
        $crawler->shouldReceive('download')->times(4)->andReturnUsing(function ($url, $file) {
            File::ensureDirectoryExists(dirname($file));
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

            return ['size' => filesize($file), 'mime_type' => 'application/octet-stream'];
        });
        $service = new \App\Services\HiWarePhotoSync($crawler, $importer);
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
        $crawler = \Mockery::mock(\App\Services\HiWareBoardCrawler::class);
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
        $service = new \App\Services\HiWarePhotoSync($crawler, app(HiWareBoardImportService::class));
        $result = $service->run('2026-12-01', '2026-12-24', true, 5, fn ($line) => null);
        $this->assertSame(2, $result['checked']);
        $this->assertSame(0, $result['errors']);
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
