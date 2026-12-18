<?php

namespace App\Console\Commands;

use App\Services\BoardImageAnalysisService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportedBoardImageAnalysisCommand extends Command
{
    protected $signature = 'board:imported-image-analysis
        {start : 取り込み開始日時 UTC (Y-m-d H:i:s)}
        {end : 取り込み終了日時 UTC、未満 (Y-m-d H:i:s)}
        {expected : 対象の総枚数}
        {--mode=status : status / sample / queue}';

    protected $description = '取り込み日時と件数を照合し、旧掲示板の未解析画像のみを通常の解析待ちに追加します。';

    public function handle(BoardImageAnalysisService $analysis): int
    {
        $args = $this->arguments();
        $mode = $this->option('mode');
        if (! in_array($mode, ['status', 'sample', 'queue'], true) || validator($args, [
            'start' => 'required|date_format:Y-m-d H:i:s',
            'end' => 'required|date_format:Y-m-d H:i:s|after:start',
            'expected' => 'required|integer|min:1|max:500',
        ])->fails()) {
            $this->error('日時、件数、実行モードを確認してください。');

            return self::FAILURE;
        }
        $local = fn ($value) => CarbonImmutable::parse($value, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString();
        $batch = DB::table('t_board_attachments')
            ->whereNotNull('legacy_id')
            ->where('path', 'like', 'board/%/legacy/%')
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
            ->where('created_at', '>=', $local($args['start']))
            ->where('created_at', '<', $local($args['end']));
        $ids = $batch->orderBy('id')->limit((int) $args['expected'] + 1)->pluck('id');
        if ($ids->count() !== (int) $args['expected']) {
            $this->error('対象件数の不一致。検出: '.$ids->count().'（上限は指定件数+1）。変更なし。');

            return self::FAILURE;
        }
        $target = DB::table('t_board_attachments')->whereIn('id', $ids);
        $report = function () use ($target): int {
            $states = (clone $target)->selectRaw('ai_analysis_status, COUNT(*) as n')
                ->groupBy('ai_analysis_status')->pluck('n', 'ai_analysis_status');
            $searchable = (clone $target)->where('ai_analysis_status', 'completed')
                ->whereNotNull('ai_analyzed_at')->whereRaw("TRIM(ai_search_text) <> ''")->count();
            $this->info(sprintf('解析対象 %d枚 / 検索データあり %d枚 / 状態 %s',
                $states->sum(), $searchable, $states->toJson()));

            return $searchable;
        };
        $searchable = $report();
        if ($mode === 'status') {
            return self::SUCCESS;
        }
        if (! $analysis->available()) {
            $this->error('AI連携が無効です。');

            return self::FAILURE;
        }
        $new = (clone $target)->where('ai_analysis_status', 'unprocessed')
            ->whereNull('ai_analyzed_at')->whereNull('ai_search_text')->where('ai_analysis_attempts', 0);
        if ($mode === 'sample') {
            if ($searchable > 0) {
                $this->info('解析成功済みのため追加テストを省略します。');

                return self::SUCCESS;
            }
            $id = $new->value('id');
            if (! $id) {
                return self::FAILURE;
            }
            try {
                $analysis->analyzeById((int) $id);
            } catch (\Throwable $e) {
                $this->error('サンプル解析失敗: '.get_class($e).' code='.(int) $e->getCode());
            }

            return $report() > 0 ? self::SUCCESS : self::FAILURE;
        }
        if ($searchable === 0) {
            $this->error('サンプルの検索データが未確認のため予約しません。');

            return self::FAILURE;
        }
        $count = $new->update(['ai_analysis_status' => 'pending', 'updated_at' => now()]);
        $this->info("新規解析待ち {$count}枚");
        $report();

        return self::SUCCESS;
    }
}
