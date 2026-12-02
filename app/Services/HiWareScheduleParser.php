<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * 旧イントラ（Hi-WARE）「予定表 事務所」の HTML を解析して日程一覧に変換するパーサー。
 *
 * 同一日に複数予定がある場合、先頭行の日付セルに rowspan が付く構造に対応する。
 */
class HiWareScheduleParser
{
    /**
     * @return list<array{
     *   schedule_date: string,
     *   start_time: ?string,
     *   title: string,
     *   location: ?string,
     *   assignee: ?string,
     *   note: ?string,
     *   source_key: string,
     * }>
     */
    public function parse(string $rawHtml, ?int $fallbackYear = null): array
    {
        $html = $this->decode($rawHtml);
        $html = preg_replace(
            '/(<meta\b[^>]*charset\s*=\s*["\']?)shift[-_]?jis(?:-win)?/i',
            '$1UTF-8',
            $html,
        ) ?? $html;

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        $pageYear = $this->detectPageYear($html) ?? $fallbackYear ?? (int) date('Y');

        $targetTable = $this->findScheduleTable($xpath);
        if (! $targetTable instanceof DOMElement) {
            return [];
        }

        $rows = $this->directRows($targetTable);
        $headerMap = null;
        $headerColumnCount = 0;
        $currentDate = null;
        $remainingDateRowspan = 0;
        $seenPerDay = [];
        $items = [];

        foreach ($rows as $row) {
            $cells = $this->directCells($row);
            if ($cells === []) {
                continue;
            }

            if ($headerMap === null) {
                $detected = $this->detectHeaderMap($cells);
                if ($detected !== null) {
                    $headerMap = $detected['map'];
                    $headerColumnCount = $detected['count'];
                }

                continue;
            }

            // rowspan によって日付セルが省略されている後続行を補正する
            $cellTexts = [];
            $offset = 0;
            if ($remainingDateRowspan > 0 && count($cells) < $headerColumnCount) {
                $cellTexts[$headerMap['date']] = '';
                $offset = 1;
                $remainingDateRowspan--;
            }

            foreach ($cells as $idx => $cell) {
                $colIndex = $idx + $offset;
                $cellTexts[$colIndex] = $this->cellText($cell);

                if ($colIndex === $headerMap['date']) {
                    $parsedDate = $this->parseJapaneseDate($cellTexts[$colIndex], $pageYear);
                    if ($parsedDate !== null) {
                        $currentDate = $parsedDate;
                    }
                    $rowspan = max(1, (int) $cell->getAttribute('rowspan'));
                    $remainingDateRowspan = max(0, $rowspan - 1);
                }
            }

            if ($currentDate === null) {
                continue;
            }

            $title = $this->cleanText($cellTexts[$headerMap['title']] ?? '');
            if ($title === '') {
                continue;
            }

            $startTime = $this->normalizeTime($cellTexts[$headerMap['time']] ?? '');
            $location = isset($headerMap['location']) ? $this->nullableText($cellTexts[$headerMap['location']] ?? '', 255) : null;
            $assignee = isset($headerMap['assignee']) ? $this->nullableText($cellTexts[$headerMap['assignee']] ?? '', 255) : null;
            $note = isset($headerMap['note']) ? $this->nullableText($cellTexts[$headerMap['note']] ?? '', 2000) : null;

            $dedupeBase = implode('|', [
                $currentDate,
                $startTime ?? '',
                $title,
                $location ?? '',
                $assignee ?? '',
            ]);
            $seenPerDay[$dedupeBase] = ($seenPerDay[$dedupeBase] ?? 0) + 1;
            $sourceKey = sha1($dedupeBase.'|#'.$seenPerDay[$dedupeBase]);

            $items[] = [
                'schedule_date' => $currentDate,
                'start_time' => $startTime,
                'title' => mb_substr($title, 0, 255),
                'location' => $location,
                'assignee' => $assignee,
                'note' => $note,
                'source_key' => $sourceKey,
            ];
        }

        return $items;
    }

    public function decode(string $raw): string
    {
        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        return mb_convert_encoding($raw, 'UTF-8', 'SJIS-win');
    }

    public function parseJapaneseDate(string $value, int $fallbackYear): ?string
    {
        $normalized = mb_convert_kana($value, 'n', 'UTF-8');

        // 例: '26年11月30日(月) / 2026年11月30日（月）
        if (preg_match("/'?(20\d{2}|\d{2})年\s*(\d{1,2})月\s*(\d{1,2})日/u", $normalized, $match)) {
            $yearRaw = (int) $match[1];
            $year = $yearRaw < 100 ? 2000 + $yearRaw : $yearRaw;
            $month = (int) $match[2];
            $day = (int) $match[3];

            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        // 例: 11月30日(月) または 11/30
        if (preg_match('/(\d{1,2})(?:月|\/)\s*(\d{1,2})日?/u', $normalized, $match)) {
            $month = (int) $match[1];
            $day = (int) $match[2];

            if (checkdate($month, $day, $fallbackYear)) {
                return sprintf('%04d-%02d-%02d', $fallbackYear, $month, $day);
            }
        }

        return null;
    }

    private function detectPageYear(string $html): ?int
    {
        $normalized = mb_convert_kana($html, 'n', 'UTF-8');
        if (preg_match('/(20\d{2})年\s*\d{1,2}月/u', $normalized, $match)) {
            return (int) $match[1];
        }
        if (preg_match("/'(\d{2})年\s*\d{1,2}月/u", $normalized, $match)) {
            return 2000 + (int) $match[1];
        }

        return null;
    }

    private function findScheduleTable(DOMXPath $xpath): ?DOMElement
    {
        $tables = $xpath->query('//table');
        foreach ($tables ?: [] as $table) {
            if (! $table instanceof DOMElement) {
                continue;
            }
            foreach ($this->directRows($table) as $row) {
                $cells = $this->directCells($row);
                if ($this->detectHeaderMap($cells) !== null) {
                    return $table;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<DOMElement>  $cells
     * @return array{map: array<string, int>, count: int}|null
     */
    private function detectHeaderMap(array $cells): ?array
    {
        if (count($cells) < 3) {
            return null;
        }

        $map = [];
        foreach ($cells as $idx => $cell) {
            $label = preg_replace('/\s+/u', '', $this->cellText($cell)) ?? '';
            if (in_array($label, ['日付', '日時', '日'], true)) {
                $map['date'] = $idx;
            } elseif (in_array($label, ['時間', '時刻'], true)) {
                $map['time'] = $idx;
            } elseif (in_array($label, ['件名', '予定', '内容', 'タイトル'], true)) {
                $map['title'] = $idx;
            } elseif (in_array($label, ['場所', '会場'], true)) {
                $map['location'] = $idx;
            } elseif (in_array($label, ['担当', '担当者', '関係'], true)) {
                $map['assignee'] = $idx;
            } elseif (in_array($label, ['備考', 'メモ', '詳細'], true)) {
                $map['note'] = $idx;
            }
        }

        if (! isset($map['date'], $map['title'])) {
            return null;
        }

        if (! isset($map['time'])) {
            $map['time'] = $map['date'] + 1;
        }

        return ['map' => $map, 'count' => count($cells)];
    }

    /** @return list<DOMElement> */
    private function directRows(DOMElement $table): array
    {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif (in_array($tag, ['tbody', 'thead', 'tfoot'], true)) {
                foreach ($child->childNodes as $row) {
                    if ($row instanceof DOMElement && strtolower($row->tagName) === 'tr') {
                        $rows[] = $row;
                    }
                }
            }
        }

        return $rows;
    }

    /** @return list<DOMElement> */
    private function directCells(DOMElement $row): array
    {
        $cells = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['td', 'th'], true)) {
                $cells[] = $child;
            }
        }

        return $cells;
    }

    private function cellText(DOMNode $node): string
    {
        $text = $this->extractTextRecursive($node);
        $text = str_replace(["\r\n", "\r", "\u{00A0}", '　'], ["\n", "\n", ' ', ' '], $text);
        $lines = array_values(array_filter(
            array_map(fn (string $line): string => trim((string) preg_replace('/[ \t]+/u', ' ', $line)), explode("\n", $text)),
            fn (string $line): bool => $line !== ''
        ));

        return implode("\n", $lines);
    }

    private function extractTextRecursive(DOMNode $node): string
    {
        $result = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $result .= html_entity_decode($child->nodeValue ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'input', 'button', 'select', 'option'], true)) {
                continue;
            }
            if ($tag === 'br') {
                $result .= "\n";

                continue;
            }
            $result .= $this->extractTextRecursive($child);
            if (in_array($tag, ['p', 'div', 'li'], true)) {
                $result .= "\n";
            }
        }

        return $result;
    }

    private function cleanText(string $value): string
    {
        $value = trim(str_replace(["\u{00A0}", '　'], ' ', $value));
        if ($value === '' || $value === '-' || $value === '―') {
            return '';
        }

        return $value;
    }

    private function nullableText(string $value, int $limit): ?string
    {
        $clean = $this->cleanText($value);

        return $clean !== '' ? mb_substr($clean, 0, $limit) : null;
    }

    private function normalizeTime(string $value): ?string
    {
        $clean = mb_convert_kana($this->cleanText($value), 'a', 'UTF-8');
        if ($clean === '') {
            return null;
        }
        if (preg_match('/(\d{1,2})\s*[:：]\s*(\d{2})/u', $clean, $match)) {
            return sprintf('%02d:%02d', (int) $match[1], (int) $match[2]);
        }

        return mb_substr($clean, 0, 16);
    }
}
