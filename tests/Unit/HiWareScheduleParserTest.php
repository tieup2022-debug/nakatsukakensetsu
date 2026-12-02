<?php

namespace Tests\Unit;

use App\Services\HiWareScheduleParser;
use PHPUnit\Framework\TestCase;

class HiWareScheduleParserTest extends TestCase
{
    public function test_parses_shift_jis_office_schedule_with_rowspan_and_multiline_titles(): void
    {
        $utf8Html = <<<'HTML'
<!DOCTYPE html>
<html>
<head><meta http-equiv="Content-Type" content="text/html; charset=Shift_JIS"></head>
<body>
<h2>2026年11月 予定表 事務所</h2>
<table>
    <tr>
        <th>日付</th>
        <th>時間</th>
        <th>件名</th>
        <th>場所</th>
        <th>担当</th>
        <th>備考</th>
    </tr>
    <tr>
        <td rowspan="2">'26年11月30日(月)</td>
        <td>09:30</td>
        <td>安全パトロール<br>（吉岡・大沢）</td>
        <td>各現場</td>
        <td>中塚専務</td>
        <td>社用車使用</td>
    </tr>
    <tr>
        <td>14:00</td>
        <td>発注者打合せ</td>
        <td>渡島総合振興局</td>
        <td>村田 亮介</td>
        <td>&nbsp;</td>
    </tr>
    <tr>
        <td>'26年12月01日(火)</td>
        <td>&nbsp;</td>
        <td>社内定例会議</td>
        <td>本社2F</td>
        <td>全員</td>
        <td>資料持参</td>
    </tr>
    <tr>
        <td>'26年12月02日(水)</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
    </tr>
</table>
</body>
</html>
HTML;

        $sjisHtml = mb_convert_encoding($utf8Html, 'SJIS-win', 'UTF-8');
        $parser = new HiWareScheduleParser;
        $items = $parser->parse($sjisHtml);

        $this->assertCount(3, $items);

        $this->assertSame('2026-11-30', $items[0]['schedule_date']);
        $this->assertSame('09:30', $items[0]['start_time']);
        $this->assertSame("安全パトロール\n（吉岡・大沢）", $items[0]['title']);
        $this->assertSame('各現場', $items[0]['location']);
        $this->assertSame('中塚専務', $items[0]['assignee']);
        $this->assertSame('社用車使用', $items[0]['note']);

        // rowspan の2行目も同じ日付を引き継ぐ
        $this->assertSame('2026-11-30', $items[1]['schedule_date']);
        $this->assertSame('14:00', $items[1]['start_time']);
        $this->assertSame('発注者打合せ', $items[1]['title']);
        $this->assertSame('渡島総合振興局', $items[1]['location']);
        $this->assertNull($items[1]['note']);

        // 時間空欄・翌月またぎ
        $this->assertSame('2026-12-01', $items[2]['schedule_date']);
        $this->assertNull($items[2]['start_time']);
        $this->assertSame('社内定例会議', $items[2]['title']);
        $this->assertNotSame($items[0]['source_key'], $items[1]['source_key']);
    }

    public function test_identical_events_on_same_day_get_unique_source_keys(): void
    {
        $html = <<<'HTML'
<table>
    <tr><th>日付</th><th>時間</th><th>件名</th></tr>
    <tr><td rowspan="2">'26年12月02日(水)</td><td>10:00</td><td>来客対応</td></tr>
    <tr><td>10:00</td><td>来客対応</td></tr>
</table>
HTML;

        $items = (new HiWareScheduleParser)->parse($html);

        $this->assertCount(2, $items);
        $this->assertNotSame($items[0]['source_key'], $items[1]['source_key']);
    }
}
