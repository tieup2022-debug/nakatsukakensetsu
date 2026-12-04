<?php

namespace App\Services;

use GuzzleHttp\Handler\StreamHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * 今日の現場ダッシュボードの集約・AI要約・補完メモ管理を行うサービス。
 *
 * 配置一覧（t_assignment）・欠勤／有給・使用不可機械・掲示板日報（t_board_threads）・
 * 旧イントラ事務所予定表（t_intranet_schedules）を1日分に統合する。
 */
class DailyDashboardService
{
    /**
     * 指定日のダッシュボード表示データを一式返す。
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(string $workDate, bool $forceRefresh = false): array
    {
        $date = $this->normalizeDate($workDate);
        $sites = $this->loadAssignedWorkplaces($date);
        $absences = $this->loadAbsencesAndPaidLeaves($date);
        $unavailableMachines = $this->loadUnavailableMachines($date);
        $officeSchedules = $this->loadOfficeSchedules($date);
        $memos = $this->loadMemos($date);
        $recentThreads = $this->loadRecentBoardThreads($date);

        $summaryMeta = $this->resolveSummary($date, $sites, $recentThreads, $forceRefresh);
        $payload = $summaryMeta['payload'];
        $siteSummaries = is_array($payload['sites'] ?? null) ? $payload['sites'] : [];
        $machinePurposes = is_array($payload['machine_purposes'] ?? null) ? $payload['machine_purposes'] : [];
        $unmatchedReports = is_array($payload['unmatched_reports'] ?? null) ? $payload['unmatched_reports'] : [];

        $craneKeywords = (array) config('daily_dashboard.crane_keywords', []);
        $priorityCraneKeywords = (array) config('daily_dashboard.priority_crane_keywords', []);
        $craneAndHeavyMovements = [];
        $enrichedSites = [];

        $techCount = 0;
        $opCount = 0;
        $workerCount = 0;
        $soumuCount = 0;
        $equipmentCount = 0;
        $vehicleCount = 0;
        $craneCount = 0;
        $alertSitesCount = 0;

        foreach ($sites as $site) {
            $wpId = (int) $site['workplace_id'];
            $summary = $siteSummaries[(string) $wpId] ?? $siteSummaries[$wpId] ?? null;
            $memoRow = $memos[$wpId] ?? null;

            $todayWork = trim((string) ($summary['today_work'] ?? ''));
            $alertNote = trim((string) ($summary['alert_note'] ?? ''));
            $alertBadge = trim((string) ($summary['alert_badge'] ?? ''));
            $alertLevel = (string) ($summary['alert_level'] ?? 'info');
            if (! in_array($alertLevel, ['ok', 'info', 'warn'], true)) {
                $alertLevel = 'info';
            }
            if ($alertLevel === 'warn' || $alertNote !== '') {
                $alertSitesCount++;
            }

            $techCount += count($site['technicians']);
            $opCount += count($site['operators']);
            $workerCount += count($site['workers']);
            $soumuCount += count($site['soumu']);
            $equipmentCount += count($site['equipments']);
            $vehicleCount += count($site['vehicles']);

            $hasCrane = false;
            $highlightMachines = [];
            foreach ($site['equipments'] as &$eq) {
                $isCrane = $this->isCraneName($eq['name'], $craneKeywords);
                $priorityRank = $this->machineSortRank($eq['name'], $isCrane, $priorityCraneKeywords);
                $eq['is_crane'] = $isCrane;
                $eq['priority_rank'] = $priorityRank;
                if ($isCrane) {
                    $hasCrane = true;
                    $craneCount++;
                }
                $highlightMachines[] = [
                    'id' => $eq['id'],
                    'name' => $eq['name'],
                    'is_crane' => $isCrane,
                    'priority_rank' => $priorityRank,
                    'category' => '重機',
                ];
            }
            unset($eq);

            // 現場カード内の重機バッジも親キリン・子キリン・クレーンを先頭に並べる
            usort($site['equipments'], static function (array $a, array $b): int {
                return ($a['priority_rank'] ?? 999) <=> ($b['priority_rank'] ?? 999)
                    ?: ($a['sort'] ?? 0) <=> ($b['sort'] ?? 0)
                    ?: $a['id'] <=> $b['id'];
            });

            foreach ($site['vehicles'] as $vh) {
                if ($this->isCraneName($vh['name'], $craneKeywords)) {
                    $hasCrane = true;
                    $craneCount++;
                    $highlightMachines[] = [
                        'id' => $vh['id'],
                        'name' => $vh['name'],
                        'is_crane' => true,
                        'priority_rank' => $this->machineSortRank($vh['name'], true, $priorityCraneKeywords),
                        'category' => '車両',
                    ];
                }
            }

            $operatorNames = array_column($site['operators'], 'name');
            $leadNames = array_column($site['technicians'], 'name');
            $sourceAuthor = isset($summary['source_author']) && trim((string) $summary['source_author']) !== ''
                ? trim((string) $summary['source_author'])
                : null;
            $sourcePostedAt = isset($summary['source_posted_at']) && trim((string) $summary['source_posted_at']) !== ''
                ? trim((string) $summary['source_posted_at'])
                : null;

            foreach ($highlightMachines as $machine) {
                $machineKey = $wpId.':'.$machine['id'];
                $purpose = trim((string) ($machinePurposes[$machineKey] ?? ''));
                if ($purpose === '' && $todayWork !== '') {
                    $purpose = $this->firstSentence($todayWork, 48);
                }
                $craneAndHeavyMovements[] = [
                    'machine_id' => $machine['id'],
                    'machine_name' => $machine['name'],
                    'is_crane' => $machine['is_crane'],
                    'priority_rank' => $machine['priority_rank'],
                    'category' => $machine['category'],
                    'workplace_id' => $wpId,
                    'workplace_name' => $site['workplace_name'],
                    'operators' => $operatorNames !== [] ? $operatorNames : $leadNames,
                    'purpose' => $purpose,
                    'source_author' => $purpose !== '' ? $sourceAuthor : null,
                    'memo' => $memoRow['memo'] ?? null,
                ];
            }

            $enrichedSites[] = array_merge($site, [
                'has_heavy_equipment' => count($site['equipments']) > 0 || $hasCrane,
                'has_crane' => $hasCrane,
                'has_alert' => $alertLevel === 'warn' || $alertNote !== '',
                'today_work' => $todayWork,
                'alert_note' => $alertNote !== '' ? $alertNote : null,
                'alert_badge' => $alertBadge !== '' ? $alertBadge : null,
                'alert_level' => $alertLevel,
                'source_thread_id' => isset($summary['source_thread_id']) ? (int) $summary['source_thread_id'] : null,
                'source_thread_title' => isset($summary['source_thread_title']) ? (string) $summary['source_thread_title'] : null,
                'source_author' => $sourceAuthor,
                'source_posted_at' => $sourcePostedAt,
                'memo' => $memoRow['memo'] ?? '',
                'memo_updated_by' => $memoRow['updated_by_name'] ?? null,
                'memo_updated_at' => $memoRow['updated_at'] ?? null,
            ]);
        }

        // 親キリン・子キリン → その他クレーン → 一般重機 の順で並べる
        usort($craneAndHeavyMovements, static function (array $a, array $b): int {
            if ($a['priority_rank'] !== $b['priority_rank']) {
                return $a['priority_rank'] <=> $b['priority_rank'];
            }

            return $a['workplace_id'] <=> $b['workplace_id'] ?: $a['machine_id'] <=> $b['machine_id'];
        });

        $lastSyncedAt = $this->latestSyncTimestamp();
        $carbon = Carbon::createFromFormat('Y-m-d', $date);

        return [
            'work_date' => $date,
            'work_date_label' => formatJapaneseDate($date),
            'prev_date' => $carbon->copy()->subDay()->format('Y-m-d'),
            'next_date' => $carbon->copy()->addDay()->format('Y-m-d'),
            'today_date' => now()->format('Y-m-d'),
            'summary_generated_by' => $summaryMeta['generated_by'],
            'summary_model_name' => $summaryMeta['model_name'],
            'summary_updated_at' => $summaryMeta['updated_at'],
            'last_synced_at' => $lastSyncedAt,
            'ai_configured' => $this->resolveAiProvider() !== null,
            'sync_enabled' => (bool) config('daily_dashboard.sync.enabled', false),
            'kpis' => [
                'active_sites' => count($enrichedSites),
                'total_staff' => $techCount + $opCount + $workerCount + $soumuCount,
                'technicians' => $techCount,
                'operators' => $opCount,
                'workers' => $workerCount,
                'soumu' => $soumuCount,
                'equipments' => $equipmentCount,
                'cranes' => $craneCount,
                'vehicles' => $vehicleCount,
                'office_schedules' => count($officeSchedules),
                'absences' => count($absences),
                'unavailable_machines' => count($unavailableMachines),
                'alert_sites' => $alertSitesCount,
            ],
            'crane_movements' => $craneAndHeavyMovements,
            'sites' => $enrichedSites,
            'unmatched_reports' => $unmatchedReports,
            'office_schedules' => $officeSchedules,
            'absences' => $absences,
            'unavailable_machines' => $unavailableMachines,
        ];
    }

    /**
     * 補完メモを保存（空文字なら削除）する。
     *
     * @return array{ok: bool, memo: string, updated_by_name: ?string, updated_at: ?string}
     */
    public function saveMemo(string $workDate, int $workplaceId, string $memo, ?int $userId = null, ?string $userName = null): array
    {
        $date = $this->normalizeDate($workDate);
        $trimmed = trim($memo);

        if (! Schema::hasTable('t_daily_dashboard_memos')) {
            return ['ok' => false, 'memo' => $trimmed, 'updated_by_name' => null, 'updated_at' => null];
        }

        if ($trimmed === '') {
            DB::table('t_daily_dashboard_memos')
                ->where('work_date', $date)
                ->where('workplace_id', $workplaceId)
                ->delete();

            return ['ok' => true, 'memo' => '', 'updated_by_name' => null, 'updated_at' => null];
        }

        $now = now();
        DB::table('t_daily_dashboard_memos')->upsert(
            [[
                'work_date' => $date,
                'workplace_id' => $workplaceId,
                'memo' => mb_substr($trimmed, 0, 2000),
                'updated_by_user_id' => $userId,
                'updated_by_name' => $userName ? mb_substr($userName, 0, 255) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['work_date', 'workplace_id'],
            ['memo', 'updated_by_user_id', 'updated_by_name', 'updated_at']
        );

        return [
            'ok' => true,
            'memo' => mb_substr($trimmed, 0, 2000),
            'updated_by_name' => $userName,
            'updated_at' => $now->format('Y-m-d H:i'),
        ];
    }

    /**
     * 指定日のサマリーキャッシュを強制再生成する（同期コマンドや手動更新ボタンから呼ぶ）。
     *
     * @return array{generated_by: string, model_name: ?string, site_count: int}
     */
    public function refreshSummary(string $workDate, bool $force = true): array
    {
        $date = $this->normalizeDate($workDate);
        $sites = $this->loadAssignedWorkplaces($date);
        $threads = $this->loadRecentBoardThreads($date);
        $result = $this->resolveSummary($date, $sites, $threads, $force);

        return [
            'generated_by' => $result['generated_by'],
            'model_name' => $result['model_name'],
            'site_count' => count($sites),
        ];
    }

    public function normalizeDate(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            try {
                return Carbon::createFromFormat('Y-m-d', $value)->format('Y-m-d');
            } catch (\Throwable) {
                // fallback below
            }
        }

        return now()->format('Y-m-d');
    }

    /**
     * 指定日の配置データ（現場・技術者/OP/作業員/総務部・重機・車両）を現場単位で取得する。
     *
     * @return list<array<string, mixed>>
     */
    private function loadAssignedWorkplaces(string $workDate): array
    {
        if (! Schema::hasTable('t_assignment') || ! Schema::hasTable('m_workplace')) {
            return [];
        }

        $staffTypeCode = (string) config('assignments.master_type.staff', '1');
        $vehicleTypeCode = (string) config('assignments.master_type.vehicle', '2');
        $equipmentTypeCode = (string) config('assignments.master_type.equipment', '3');
        $companyName = (string) config('assignments.company.workplace_name', '会社');

        $assignments = DB::table('t_assignment as ta')
            ->join('m_workplace as mw', 'mw.id', '=', 'ta.workplace_id')
            ->select('ta.workplace_id', 'mw.workplace_name', 'ta.master_id', 'ta.master_type')
            ->where('ta.work_date', $workDate)
            ->whereNull('ta.deleted_at')
            ->whereNull('mw.deleted_at')
            ->orderBy('ta.workplace_id')
            ->get();

        if ($assignments->isEmpty()) {
            return [];
        }

        $staffMap = [];
        if (Schema::hasTable('m_staff')) {
            $staffIds = $assignments->where('master_type', $staffTypeCode)->pluck('master_id')->unique()->values()->all();
            if ($staffIds !== []) {
                foreach (
                    DB::table('m_staff')
                        ->whereIn('id', $staffIds)
                        ->whereNull('deleted_at')
                        ->orderBy('sort_number')
                        ->orderBy('id')
                        ->get(['id', 'staff_name', 'staff_type', 'sort_number']) as $row
                ) {
                    $staffMap[(int) $row->id] = $row;
                }
            }
        }

        $vehicleMap = [];
        if (Schema::hasTable('m_vehicle')) {
            $machineIds = $assignments
                ->whereIn('master_type', [$vehicleTypeCode, $equipmentTypeCode])
                ->pluck('master_id')
                ->unique()
                ->values()
                ->all();
            if ($machineIds !== []) {
                foreach (
                    DB::table('m_vehicle')
                        ->whereIn('id', $machineIds)
                        ->whereNull('deleted_at')
                        ->orderBy('sort_number')
                        ->orderBy('id')
                        ->get(['id', 'vehicle_name', 'vehicle_type', 'sort_number']) as $row
                ) {
                    $vehicleMap[(int) $row->id] = $row;
                }
            }
        }

        $grouped = [];
        foreach ($assignments as $row) {
            $wpId = (int) $row->workplace_id;
            if (! isset($grouped[$wpId])) {
                $grouped[$wpId] = [
                    'workplace_id' => $wpId,
                    'workplace_name' => (string) $row->workplace_name,
                    'is_company' => (string) $row->workplace_name === $companyName,
                    'technicians' => [],
                    'operators' => [],
                    'workers' => [],
                    'soumu' => [],
                    'equipments' => [],
                    'vehicles' => [],
                ];
            }

            $masterType = (string) $row->master_type;
            $masterId = (int) $row->master_id;

            if ($masterType === $staffTypeCode && isset($staffMap[$masterId])) {
                $s = $staffMap[$masterId];
                $item = [
                    'id' => (int) $s->id,
                    'name' => (string) $s->staff_name,
                    'staff_type' => (int) $s->staff_type,
                    'sort' => (int) ($s->sort_number ?? 0),
                ];
                match ((int) $s->staff_type) {
                    1 => $grouped[$wpId]['technicians'][$masterId] = $item,
                    2 => $grouped[$wpId]['operators'][$masterId] = $item,
                    4 => $grouped[$wpId]['soumu'][$masterId] = $item,
                    default => $grouped[$wpId]['workers'][$masterId] = $item,
                };
            } elseif (($masterType === $vehicleTypeCode || $masterType === $equipmentTypeCode) && isset($vehicleMap[$masterId])) {
                $v = $vehicleMap[$masterId];
                $item = [
                    'id' => (int) $v->id,
                    'name' => (string) $v->vehicle_name,
                    'vehicle_type' => (int) $v->vehicle_type,
                    'sort' => (int) ($v->sort_number ?? 0),
                ];
                if ($masterType === $equipmentTypeCode || (int) $v->vehicle_type === 2) {
                    $grouped[$wpId]['equipments'][$masterId] = $item;
                } else {
                    $grouped[$wpId]['vehicles'][$masterId] = $item;
                }
            }
        }

        $result = [];
        foreach ($grouped as $site) {
            foreach (['technicians', 'operators', 'workers', 'soumu', 'equipments', 'vehicles'] as $key) {
                $list = array_values($site[$key]);
                usort($list, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort'] ?: $a['id'] <=> $b['id']);
                $site[$key] = $list;
            }
            $site['staff_total'] = count($site['technicians']) + count($site['operators']) + count($site['workers']) + count($site['soumu']);
            $site['machine_total'] = count($site['equipments']) + count($site['vehicles']);
            if ($site['staff_total'] === 0 && $site['machine_total'] === 0) {
                continue;
            }
            $result[] = $site;
        }

        // 一般現場を先に、「会社」を末尾に並べる
        usort($result, static function (array $a, array $b): int {
            if ($a['is_company'] !== $b['is_company']) {
                return $a['is_company'] ? 1 : -1;
            }

            return $a['workplace_id'] <=> $b['workplace_id'];
        });

        return $result;
    }

    /**
     * 指定日の欠勤（t_absence）および承認済み有給（t_paid_leave_requests）を取得する。
     *
     * @return list<array{staff_id: int, staff_name: string, type_label: string, badge_class: string, detail: ?string}>
     */
    private function loadAbsencesAndPaidLeaves(string $workDate): array
    {
        $byStaff = [];

        if (Schema::hasTable('t_absence') && Schema::hasTable('m_staff')) {
            $rows = DB::table('t_absence as ta')
                ->join('m_staff as ms', 'ms.id', '=', 'ta.staff_id')
                ->select('ms.id as staff_id', 'ms.staff_name', 'ms.sort_number')
                ->where('ta.work_date', $workDate)
                ->where('ta.absence_flg', 1)
                ->whereNull('ta.deleted_at')
                ->whereNull('ms.deleted_at')
                ->orderBy('ms.sort_number')
                ->orderBy('ms.id')
                ->get();

            foreach ($rows as $row) {
                $byStaff[(int) $row->staff_id] = [
                    'staff_id' => (int) $row->staff_id,
                    'staff_name' => (string) $row->staff_name,
                    'type_label' => '休み・欠勤',
                    'badge_class' => 'bg-secondary-subtle text-secondary-emphasis',
                    'detail' => null,
                ];
            }
        }

        if (Schema::hasTable('t_paid_leave_requests') && Schema::hasTable('m_staff')) {
            $hasLeaveDays = Schema::hasColumn('t_paid_leave_requests', 'leave_days');
            $columns = ['r.applicant_staff_id as staff_id', 'ms.staff_name', 'r.starts_at', 'r.ends_at', 'r.reason'];
            if ($hasLeaveDays) {
                $columns[] = 'r.leave_days';
            }

            $rows = DB::table('t_paid_leave_requests as r')
                ->join('m_staff as ms', 'ms.id', '=', 'r.applicant_staff_id')
                ->select($columns)
                ->where('r.status', 'approved')
                ->where('r.starts_at', '<=', $workDate.' 23:59:59')
                ->where('r.ends_at', '>=', $workDate.' 00:00:00')
                ->whereNull('ms.deleted_at')
                ->orderBy('ms.sort_number')
                ->orderBy('ms.id')
                ->get();

            foreach ($rows as $row) {
                $sid = (int) $row->staff_id;
                $days = $hasLeaveDays ? (float) ($row->leave_days ?? 1.0) : 1.0;
                $isHalf = abs($days - 0.5) < 0.001;
                $byStaff[$sid] = [
                    'staff_id' => $sid,
                    'staff_name' => (string) $row->staff_name,
                    'type_label' => $isHalf ? '有給（半日）' : '有給（終日）',
                    'badge_class' => 'bg-info-subtle text-info-emphasis',
                    'detail' => ! empty($row->reason) ? mb_substr((string) $row->reason, 0, 80) : null,
                ];
            }
        }

        return array_values($byStaff);
    }

    /**
     * 指定日に使用不可（車検・点検・修理・故障）の車両・重機を取得する。
     *
     * @return list<array{vehicle_id: int, vehicle_name: string, vehicle_type: int, reason_label: string, start_date: string, end_date: string, note: ?string}>
     */
    private function loadUnavailableMachines(string $workDate): array
    {
        if (! Schema::hasTable('t_vehicle_unavailable') || ! Schema::hasTable('m_vehicle')) {
            return [];
        }

        $reasons = MachineScheduleService::unavailableReasons();
        $hasNote = Schema::hasColumn('t_vehicle_unavailable', 'note');
        $columns = [
            'tvu.vehicle_id',
            'mv.vehicle_name',
            'mv.vehicle_type',
            'tvu.reason_type',
            'tvu.start_date',
            'tvu.end_date',
        ];
        if ($hasNote) {
            $columns[] = 'tvu.note';
        }

        $rows = DB::table('t_vehicle_unavailable as tvu')
            ->join('m_vehicle as mv', 'mv.id', '=', 'tvu.vehicle_id')
            ->select($columns)
            ->where('tvu.start_date', '<=', $workDate)
            ->where('tvu.end_date', '>=', $workDate)
            ->whereNull('tvu.deleted_at')
            ->whereNull('mv.deleted_at')
            ->orderByDesc('mv.vehicle_type')
            ->orderBy('mv.sort_number')
            ->orderBy('mv.id')
            ->get();

        return $rows->map(static fn (object $row): array => [
            'vehicle_id' => (int) $row->vehicle_id,
            'vehicle_name' => (string) $row->vehicle_name,
            'vehicle_type' => (int) $row->vehicle_type,
            'reason_label' => $reasons[(int) $row->reason_type] ?? '使用不可',
            'start_date' => (string) $row->start_date,
            'end_date' => (string) $row->end_date,
            'note' => ($hasNote && ! empty($row->note)) ? (string) $row->note : null,
        ])->values()->all();
    }

    /**
     * 指定日の事務所予定表（旧イントラ同期）を取得する。
     *
     * @return list<array{id: int, start_time: ?string, title: string, location: ?string, assignee: ?string, note: ?string}>
     */
    private function loadOfficeSchedules(string $workDate): array
    {
        if (! Schema::hasTable('t_intranet_schedules')) {
            return [];
        }

        $rows = DB::table('t_intranet_schedules')
            ->where('schedule_date', $workDate)
            ->orderByRaw('CASE WHEN start_time IS NULL OR start_time = \'\' THEN 1 ELSE 0 END')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get(['id', 'start_time', 'title', 'location', 'assignee', 'note']);

        return $rows->map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'start_time' => ! empty($row->start_time) ? (string) $row->start_time : null,
            'title' => (string) $row->title,
            'location' => ! empty($row->location) ? (string) $row->location : null,
            'assignee' => ! empty($row->assignee) ? (string) $row->assignee : null,
            'note' => ! empty($row->note) ? (string) $row->note : null,
        ])->values()->all();
    }

    /**
     * @return array<int, array{memo: string, updated_by_name: ?string, updated_at: ?string}>
     */
    private function loadMemos(string $workDate): array
    {
        if (! Schema::hasTable('t_daily_dashboard_memos')) {
            return [];
        }

        $rows = DB::table('t_daily_dashboard_memos')
            ->where('work_date', $workDate)
            ->get(['workplace_id', 'memo', 'updated_by_name', 'updated_at']);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->workplace_id] = [
                'memo' => (string) $row->memo,
                'updated_by_name' => $row->updated_by_name ? (string) $row->updated_by_name : null,
                'updated_at' => $row->updated_at ? Carbon::parse((string) $row->updated_at)->format('m/d H:i') : null,
            ];
        }

        return $map;
    }

    /**
     * 対象日の前後（直近数日間）の掲示板スレッドを取得する。
     *
     * @return list<array{id: int, title: string, body: string, author_name: string, created_at: string, updated_at: string, is_daily_report: bool}>
     */
    private function loadRecentBoardThreads(string $workDate): array
    {
        if (! Schema::hasTable('t_board_threads')) {
            return [];
        }

        $lookback = max(1, (int) config('daily_dashboard.board_lookback_days', 5));
        $from = Carbon::createFromFormat('Y-m-d', $workDate)->subDays($lookback)->startOfDay()->format('Y-m-d H:i:s');
        $to = $workDate.' 23:59:59';

        $query = DB::table('t_board_threads')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $to);
        if (Schema::hasColumn('t_board_threads', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $rows = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(40)
            ->get(['id', 'title', 'body', 'author_name', 'created_at', 'updated_at']);

        return $rows->map(function (object $row): array {
            $title = (string) $row->title;
            $body = (string) $row->body;

            return [
                'id' => (int) $row->id,
                'title' => $title,
                'body' => $body,
                'author_name' => (string) ($row->author_name ?? ''),
                'created_at' => (string) ($row->created_at ?? ''),
                'updated_at' => (string) ($row->updated_at ?? $row->created_at ?? ''),
                'is_daily_report' => $this->looksLikeDailyReport($title, $body),
            ];
        })->values()->all();
    }

    /**
     * キャッシュ → AI要約 → ルールベース抽出 の順で現場別サマリーを解決する。
     *
     * @param  list<array<string, mixed>>  $sites
     * @param  list<array<string, mixed>>  $threads
     * @return array{payload: array<string, mixed>, generated_by: string, model_name: ?string, updated_at: ?string}
     */
    private function resolveSummary(string $workDate, array $sites, array $threads, bool $forceRefresh): array
    {
        $fingerprint = $this->computeFingerprint($workDate, $sites, $threads);
        $hasCacheTable = Schema::hasTable('t_daily_dashboard_summaries');

        if ($hasCacheTable && ! $forceRefresh) {
            $cached = DB::table('t_daily_dashboard_summaries')
                ->where('work_date', $workDate)
                ->first();
            if ($cached && (string) $cached->source_fingerprint === $fingerprint) {
                $decoded = json_decode((string) $cached->payload_json, true);
                if (is_array($decoded)) {
                    return [
                        'payload' => $decoded,
                        'generated_by' => (string) ($cached->generated_by ?? 'rule'),
                        'model_name' => $cached->model_name ? (string) $cached->model_name : null,
                        'updated_at' => $cached->updated_at ? Carbon::parse((string) $cached->updated_at)->format('m/d H:i') : null,
                    ];
                }
            }
        }

        $generatedBy = 'rule';
        $modelName = null;
        $payload = null;

        // 現場または日報が1件以上ある場合のみAIを呼び出す
        if (($sites !== [] || $threads !== []) && $threads !== []) {
            $provider = $this->resolveAiProvider();
            if ($provider !== null) {
                try {
                    [$payload, $modelName] = $this->generateAiSummary($provider, $workDate, $sites, $threads);
                    $generatedBy = 'ai';
                } catch (\Throwable $e) {
                    Log::warning('daily_dashboard.ai_summary_failed', [
                        'provider' => $provider,
                        'work_date' => $workDate,
                        'message' => mb_substr($e->getMessage(), 0, 300),
                    ]);
                }
            }
        }

        if ($payload === null) {
            $payload = $this->generateRuleBasedSummary($workDate, $sites, $threads);
            $generatedBy = 'rule';
            $modelName = null;
        }

        $now = now();
        if ($hasCacheTable) {
            DB::table('t_daily_dashboard_summaries')->upsert(
                [[
                    'work_date' => $workDate,
                    'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'source_fingerprint' => $fingerprint,
                    'generated_by' => $generatedBy,
                    'model_name' => $modelName,
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['work_date'],
                ['payload_json', 'source_fingerprint', 'generated_by', 'model_name', 'synced_at', 'updated_at']
            );
        }

        return [
            'payload' => $payload,
            'generated_by' => $generatedBy,
            'model_name' => $modelName,
            'updated_at' => $now->format('m/d H:i'),
        ];
    }

    /**
     * AIプロバイダを決定する（anthropic / openai / null）。
     */
    private function resolveAiProvider(): ?string
    {
        if (! (bool) config('daily_dashboard.ai.enabled', true)) {
            return null;
        }

        $preferred = strtolower(trim((string) config('daily_dashboard.ai.provider', 'auto')));
        $hasAnthropic = trim((string) config('services.anthropic.api_key', '')) !== '';
        $hasOpenAi = trim((string) config('services.openai.api_key', '')) !== '';

        return match ($preferred) {
            'none', 'off', 'disabled' => null,
            'anthropic' => $hasAnthropic ? 'anthropic' : null,
            'openai' => $hasOpenAi ? 'openai' : null,
            default => $hasAnthropic ? 'anthropic' : ($hasOpenAi ? 'openai' : null),
        };
    }

    /**
     * Claude または OpenAI で日報×配置の構造化サマリーを作成する。
     *
     * @param  list<array<string, mixed>>  $sites
     * @param  list<array<string, mixed>>  $threads
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function generateAiSummary(string $provider, string $workDate, array $sites, array $threads): array
    {
        $prompt = $this->buildAiPrompt($workDate, $sites, $threads);

        if ($provider === 'anthropic') {
            $model = (string) config('daily_dashboard.ai.anthropic_model', 'claude-sonnet-5-5');
            $response = Http::withHeaders([
                'x-api-key' => (string) config('services.anthropic.api_key'),
                'anthropic-version' => '2023-06-01',
            ])
                // 本番 Xserver の PHP cURL は新 TLS 定数未対応のため StreamHandler を使用
                ->setHandler(new StreamHandler)
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(max(25, (int) config('services.anthropic.timeout', 60)))
                ->post(rtrim((string) config('services.anthropic.base_url', 'https://api.anthropic.com/v1'), '/').'/messages', [
                    'model' => $model,
                    'max_tokens' => (int) config('daily_dashboard.ai.max_tokens', 2500),
                    'system' => 'あなたは中塚建設の幹部向け朝礼ダッシュボードを作成するアシスタントです。必ず指定のJSONのみを返してください。前置きやコードブロック外の文章は出力しないでください。',
                    'messages' => [
                        ['role' => 'user', 'content' => $prompt],
                    ],
                ]);

            if (! $response->successful()) {
                throw new RuntimeException('Anthropic API error HTTP '.$response->status());
            }

            $text = '';
            foreach ((array) $response->json('content', []) as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text') {
                    $text .= (string) ($block['text'] ?? '');
                }
            }

            return [$this->parseAiJson($text, $threads), (string) ($response->json('model') ?: $model)];
        }

        $model = (string) config('daily_dashboard.ai.openai_model', 'gpt-5.6-luna');
        $response = Http::withToken((string) config('services.openai.api_key'))
            ->setHandler(new StreamHandler)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(max(25, (int) config('services.openai.timeout', 90)))
            ->post(rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/').'/responses', [
                'model' => $model,
                'store' => false,
                'input' => [
                    [
                        'role' => 'system',
                        'content' => 'あなたは中塚建設の幹部向け朝礼ダッシュボードを作成するアシスタントです。必ず指定のJSONのみを返してください。',
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt,
                    ],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('OpenAI API error HTTP '.$response->status());
        }

        $text = trim((string) $response->json('output_text', ''));
        if ($text === '') {
            foreach ((array) $response->json('output', []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                foreach ((array) ($item['content'] ?? []) as $content) {
                    if (is_array($content) && isset($content['text'])) {
                        $text .= (string) $content['text'];
                    }
                }
            }
        }

        return [$this->parseAiJson($text, $threads), (string) ($response->json('model') ?: $model)];
    }

    /**
     * @param  list<array<string, mixed>>  $sites
     * @param  list<array<string, mixed>>  $threads
     */
    private function buildAiPrompt(string $workDate, array $sites, array $threads): string
    {
        $siteLines = [];
        foreach ($sites as $site) {
            $staff = array_merge(
                array_map(fn ($s) => '技術者:'.$s['name'], $site['technicians']),
                array_map(fn ($s) => 'OP:'.$s['name'], $site['operators']),
                array_map(fn ($s) => '作業員:'.$s['name'], $site['workers'])
            );
            $machines = array_merge(
                array_map(fn ($m) => sprintf('重機(key=%d:%d):%s', $site['workplace_id'], $m['id'], $m['name']), $site['equipments']),
                array_map(fn ($m) => sprintf('車両(key=%d:%d):%s', $site['workplace_id'], $m['id'], $m['name']), $site['vehicles'])
            );
            $siteLines[] = sprintf(
                "- workplace_id=%d | 現場名=%s | 人員=[%s] | 機械=[%s]",
                $site['workplace_id'],
                $site['workplace_name'],
                implode(', ', $staff),
                implode(', ', $machines)
            );
        }

        // 日報らしい投稿を優先して最大20件渡す
        $prioritized = $threads;
        usort($prioritized, static function (array $a, array $b): int {
            if ($a['is_daily_report'] !== $b['is_daily_report']) {
                return $a['is_daily_report'] ? -1 : 1;
            }

            return strcmp($b['created_at'], $a['created_at']);
        });
        $selectedThreads = array_slice($prioritized, 0, 20);

        $threadLines = [];
        foreach ($selectedThreads as $t) {
            $body = mb_substr(trim($t['body']), 0, 900);
            $threadLines[] = sprintf(
                "### thread_id=%d | 投稿日時=%s | 投稿者=%s | タイトル=%s\n%s",
                $t['id'],
                $t['created_at'],
                $t['author_name'],
                $t['title'],
                $body
            );
        }

        $dateLabel = formatJapaneseDate($workDate);

        return implode("\n", [
            "対象日: {$workDate}（{$dateLabel}）",
            '',
            '【目的】',
            '社長・幹部が毎朝いち早く「今日の各現場の作業内容」「クレーン・重機がどこで何をするか」「注意点・変更点」を把握できるよう、配置一覧と直近の掲示板日報を突き合わせて要約してください。',
            '',
            '【読み取りルール】',
            '1. 対象日より前の投稿（例: 前日や金曜日の工事日報）からは「[2]明日の作業」「[2]月曜日の作業」「■明日の作業■」等から対象日の予定作業を抽出する。',
            '2. 対象日当日の投稿からは「[1]今日の作業」「■本日の作業■」等を抽出する。',
            '3. 1つの投稿に複数現場（例: 福島トンネル、大沢、重内橋、会社土地整備など）が書かれている場合は、該当する各 workplace_id に振り分ける。',
            '4. 日報に書かれていない事実は絶対に推測・創作しない。該当する日報が無い現場は today_work を空文字 "" にする。',
            '5. today_work は幹部が1秒で読めるよう1〜2文（80〜140文字程度）に簡潔にまとめる。',
            '6. alert_note には天候（波浪・強風・雨雪）・検査・立会・工区切替・資材搬入・変更点など特記すべき事項がある場合のみ簡潔に書く（無ければ null）。',
            '7. alert_level は注意・変更・天候懸念があるとき "warn"、特に順調なら "ok"、通常は "info"。alert_badge は短いラベル（例: "波浪注意", "工区切替", "検査あり", "順調" 等。不要なら null）。',
            '8. machine_purposes には、重機・クレーンの key（"workplace_id:machine_id"）ごとに、その機械が現場で何をするか20〜35文字程度で書く（不明なら省略または空文字）。',
            '9. unmatched_reports には、配置一覧のどの現場にも該当しなかったが対象日の重要な作業予定が書かれている日報があれば最大5件まで入れる。',
            '',
            '【対象日の配置現場一覧】',
            $siteLines !== [] ? implode("\n", $siteLines) : '（配置データなし）',
            '',
            '【直近の社内掲示板投稿】',
            implode("\n\n", $threadLines),
            '',
            '【出力JSON形式（この形式のJSONのみを返すこと）】',
            '{',
            '  "sites": {',
            '    "<workplace_id>": {',
            '      "today_work": "文字列",',
            '      "alert_note": "文字列またはnull",',
            '      "alert_level": "ok|info|warn",',
            '      "alert_badge": "短いラベルまたはnull",',
            '      "source_thread_id": 123',
            '    }',
            '  },',
            '  "machine_purposes": {',
            '    "<workplace_id>:<machine_id>": "何の作業に使うか"',
            '  },',
            '  "unmatched_reports": [',
            '    {"thread_id": 123, "summary": "簡潔な内容"}',
            '  ]',
            '}',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $threads
     * @return array<string, mixed>
     */
    private function parseAiJson(string $raw, array $threads): array
    {
        $trimmed = trim($raw);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $match)) {
            $trimmed = $match[1];
        } elseif (($start = strpos($trimmed, '{')) !== false && ($end = strrpos($trimmed, '}')) !== false && $end > $start) {
            $trimmed = substr($trimmed, $start, $end - $start + 1);
        }

        $decoded = json_decode($trimmed, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('AI応答のJSON解析に失敗しました。');
        }

        $threadIndex = [];
        foreach ($threads as $t) {
            $threadIndex[$t['id']] = $t;
        }

        $sites = [];
        foreach ((array) ($decoded['sites'] ?? []) as $wpId => $item) {
            if (! is_array($item)) {
                continue;
            }
            $tid = isset($item['source_thread_id']) && is_numeric($item['source_thread_id'])
                ? (int) $item['source_thread_id']
                : null;
            $source = $tid !== null ? ($threadIndex[$tid] ?? null) : null;
            $sites[(string) $wpId] = [
                'today_work' => mb_substr(trim((string) ($item['today_work'] ?? '')), 0, 400),
                'alert_note' => ! empty($item['alert_note']) ? mb_substr(trim((string) $item['alert_note']), 0, 250) : null,
                'alert_level' => in_array($item['alert_level'] ?? 'info', ['ok', 'info', 'warn'], true) ? $item['alert_level'] : 'info',
                'alert_badge' => ! empty($item['alert_badge']) ? mb_substr(trim((string) $item['alert_badge']), 0, 24) : null,
                'source_thread_id' => $source ? $source['id'] : null,
                'source_thread_title' => $source ? $source['title'] : null,
                'source_author' => $source ? $source['author_name'] : null,
                'source_posted_at' => $source ? $this->formatShortTimestamp($source['created_at']) : null,
            ];
        }

        $machinePurposes = [];
        foreach ((array) ($decoded['machine_purposes'] ?? []) as $key => $val) {
            $clean = trim((string) $val);
            if ($clean !== '' && preg_match('/^\d+:\d+$/', (string) $key)) {
                $machinePurposes[(string) $key] = mb_substr($clean, 0, 100);
            }
        }

        $unmatched = [];
        foreach ((array) ($decoded['unmatched_reports'] ?? []) as $item) {
            if (! is_array($item) || empty($item['thread_id'])) {
                continue;
            }
            $tid = (int) $item['thread_id'];
            $source = $threadIndex[$tid] ?? null;
            if (! $source) {
                continue;
            }
            $unmatched[] = [
                'thread_id' => $tid,
                'title' => $source['title'],
                'author' => $source['author_name'],
                'posted_at' => $this->formatShortTimestamp($source['created_at']),
                'summary' => mb_substr(trim((string) ($item['summary'] ?? '')), 0, 200),
            ];
        }

        return [
            'sites' => $sites,
            'machine_purposes' => $machinePurposes,
            'unmatched_reports' => array_slice($unmatched, 0, 5),
        ];
    }

    /**
     * AI未設定時・障害時に使う決定論的ルールベース抽出。
     * 「[1]今日の作業」「[2]明日の作業／月曜日の作業」「■明日の作業■」「[3]特記事項」に対応。
     *
     * @param  list<array<string, mixed>>  $sites
     * @param  list<array<string, mixed>>  $threads
     * @return array<string, mixed>
     */
    private function generateRuleBasedSummary(string $workDate, array $sites, array $threads): array
    {
        $reportThreads = array_values(array_filter($threads, static fn (array $t): bool => $t['is_daily_report']));
        if ($reportThreads === []) {
            $reportThreads = $threads;
        }

        $siteResults = [];
        $usedThreadIds = [];
        $machinePurposes = [];

        foreach ($sites as $site) {
            $wpId = (int) $site['workplace_id'];
            $tokens = $this->extractSiteTokens((string) $site['workplace_name']);
            $staffNames = array_merge(
                array_column($site['technicians'], 'name'),
                array_column($site['operators'], 'name'),
                array_column($site['workers'], 'name')
            );

            $bestThread = null;
            $bestScore = 0;

            foreach ($reportThreads as $thread) {
                $score = $this->scoreThreadMatch($thread, $tokens, $staffNames, $site['is_company']);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestThread = $thread;
                }
            }

            if ($bestThread === null) {
                continue;
            }

            $usedThreadIds[$bestThread['id']] = true;
            $postedDate = substr($bestThread['created_at'], 0, 10);
            $preferTodaySection = ($postedDate === $workDate);

            $extracted = $this->extractSectionsFromReport($bestThread['body'], $preferTodaySection, $tokens);
            $todayWork = $extracted['work'];
            $alertNote = $extracted['notice'];
            [$alertLevel, $alertBadge] = $this->classifyAlert($todayWork.' '.($alertNote ?? ''));

            $siteResults[(string) $wpId] = [
                'today_work' => $todayWork,
                'alert_note' => $alertNote,
                'alert_level' => $alertLevel,
                'alert_badge' => $alertBadge,
                'source_thread_id' => $bestThread['id'],
                'source_thread_title' => $bestThread['title'],
                'source_author' => $bestThread['author_name'],
                'source_posted_at' => $this->formatShortTimestamp($bestThread['created_at']),
            ];

            if ($todayWork !== '') {
                $shortPurpose = $this->firstSentence($todayWork, 48);
                foreach ($site['equipments'] as $eq) {
                    $machinePurposes[$wpId.':'.$eq['id']] = $shortPurpose;
                }
            }
        }

        $unmatched = [];
        foreach ($reportThreads as $thread) {
            if (isset($usedThreadIds[$thread['id']])) {
                continue;
            }
            $postedDate = substr($thread['created_at'], 0, 10);
            $extracted = $this->extractSectionsFromReport($thread['body'], $postedDate === $workDate, []);
            $summaryText = $extracted['work'] !== '' ? $extracted['work'] : $this->firstSentence($thread['body'], 100);
            if ($summaryText === '') {
                continue;
            }
            $unmatched[] = [
                'thread_id' => $thread['id'],
                'title' => $thread['title'],
                'author' => $thread['author_name'],
                'posted_at' => $this->formatShortTimestamp($thread['created_at']),
                'summary' => mb_substr($summaryText, 0, 160),
            ];
            if (count($unmatched) >= 5) {
                break;
            }
        }

        return [
            'sites' => $siteResults,
            'machine_purposes' => $machinePurposes,
            'unmatched_reports' => $unmatched,
        ];
    }

    /**
     * 日報本文から対象日の作業欄と特記事項を抽出する。
     *
     * @param  list<string>  $siteTokens
     * @return array{work: string, notice: ?string}
     */
    public function extractSectionsFromReport(string $body, bool $preferTodaySection, array $siteTokens = []): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);

        $todaySection = $this->extractBlock($normalized, [
            '/[\[［【]?\s*[1１]\s*[\]］】]?\s*(?:今日|本日)の作業\s*[：:]?/u',
            '/■\s*(?:今日|本日)の作業\s*■/u',
        ], [
            '/[\[［【]?\s*[2２]\s*[\]］】]?\s*(?:明日|翌日|月曜日?|火曜日?|水曜日?|木曜日?|金曜日?|土曜日?|日曜日?|来週)[^：\n]*[：:]?/u',
            '/■\s*(?:明日|翌日|月曜日?|土曜日?|来週)[^■\n]*■/u',
            '/[\[［【]?\s*[3３]\s*[\]］】]?\s*特記事項\s*[：:]?/u',
            '/■\s*特記事項\s*■/u',
        ]);

        $nextDaySection = $this->extractBlock($normalized, [
            '/[\[［【]?\s*[2２]\s*[\]］】]?\s*(?:明日|翌日|月曜日?|火曜日?|水曜日?|木曜日?|金曜日?|土曜日?|日曜日?|来週)[^：\n]*[：:]?/u',
            '/■\s*(?:明日|翌日|月曜日?|土曜日?|来週)[^■\n]*■/u',
        ], [
            '/[\[［【]?\s*[3３]\s*[\]］】]?\s*特記事項\s*[：:]?/u',
            '/■\s*特記事項\s*■/u',
            '/[\[［【]?\s*[4４]\s*[\]］】]?\s*写真/u',
            '/■\s*写真/u',
        ]);

        $noticeSection = $this->extractBlock($normalized, [
            '/[\[［【]?\s*[3３]\s*[\]］】]?\s*特記事項\s*[：:]?/u',
            '/■\s*特記事項\s*■/u',
        ], [
            '/[\[［【]?\s*[4４]\s*[\]］】]?\s*写真/u',
            '/■\s*写真/u',
        ]);

        $work = $preferTodaySection
            ? ($todaySection !== '' ? $todaySection : $nextDaySection)
            : ($nextDaySection !== '' ? $nextDaySection : $todaySection);

        // 複数現場が1投稿に書かれている場合、対象現場の行・ブロックだけを絞り込む
        if ($work !== '' && $siteTokens !== []) {
            $filtered = $this->filterMultiSiteLines($work, $siteTokens);
            if ($filtered !== '') {
                $work = $filtered;
            }
        }

        if ($work === '') {
            $work = $this->firstSentence($normalized, 140);
        }

        $notice = $this->cleanNotice($noticeSection);

        return [
            'work' => mb_substr(trim($work), 0, 260),
            'notice' => $notice,
        ];
    }

    /**
     * @param  list<string>  $startPatterns
     * @param  list<string>  $endPatterns
     */
    private function extractBlock(string $text, array $startPatterns, array $endPatterns): string
    {
        $startPos = null;
        $contentOffset = null;

        foreach ($startPatterns as $pattern) {
            if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                $pos = (int) $match[0][1];
                if ($startPos === null || $pos < $startPos) {
                    $startPos = $pos;
                    $contentOffset = $pos + strlen($match[0][0]);
                }
            }
        }

        if ($contentOffset === null) {
            return '';
        }

        $tail = substr($text, $contentOffset);
        $endPos = strlen($tail);
        foreach ($endPatterns as $pattern) {
            if (preg_match($pattern, $tail, $match, PREG_OFFSET_CAPTURE)) {
                $pos = (int) $match[0][1];
                if ($pos < $endPos) {
                    $endPos = $pos;
                }
            }
        }

        $rawBlock = substr($tail, 0, $endPos);
        $lines = array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), explode("\n", $rawBlock)),
            static fn (string $line): bool => $line !== ''
        ));

        return implode(' / ', $lines);
    }

    /**
     * 複数現場が列挙されたセクションから、対象現場のトークンに一致する行を抽出する。
     *
     * @param  list<string>  $siteTokens
     */
    private function filterMultiSiteLines(string $section, array $siteTokens): string
    {
        $parts = preg_split('/\s*\/\s*/u', $section) ?: [];
        if (count($parts) <= 1) {
            return $section;
        }

        $matched = [];
        $captureNext = false;
        foreach ($parts as $part) {
            $hitsSite = false;
            foreach ($siteTokens as $token) {
                if (mb_strlen($token) >= 2 && mb_stripos($part, $token) !== false) {
                    $hitsSite = true;
                    break;
                }
            }
            if ($hitsSite) {
                $matched[] = $part;
                // 「大沢朝日漁港」のように見出し行だけのときは次の作業行も拾う
                $captureNext = mb_strlen($part) <= 18 && ! str_contains($part, '：') && ! str_contains($part, ':');
            } elseif ($captureNext) {
                $matched[] = $part;
                $captureNext = false;
            }
        }

        return $matched !== [] ? implode(' / ', $matched) : $section;
    }

    private function cleanNotice(string $raw): ?string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($clean === '') {
            return null;
        }
        $ignorable = ['特になし', '特になし。', '特にありません', 'なし', 'なし。', '無し', '無し。', '特記事項なし', '-', '―', '・特になし'];
        if (in_array($clean, $ignorable, true)) {
            return null;
        }

        return mb_substr($clean, 0, 220);
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function classifyAlert(string $text): array
    {
        $warnRules = [
            '波浪注意' => ['波浪', 'うねり', '高波', '時化', 'シケ'],
            '天候注意' => ['強風', '暴風', '大雨', '大雪', '吹雪', '悪天候', '中止'],
            '工区切替' => ['切替', '切り替え', '移動', '着手', '完了'],
            '検査・立会' => ['検査', '立会', '立ち会い', 'パトロール', '段階確認'],
            '搬入・生コン' => ['生コン', '打設', '搬入', 'クレーン', '吊込', '吊り'],
            '交通規制' => ['片側交互', '通行止', '規制'],
        ];

        foreach ($warnRules as $badge => $keywords) {
            foreach ($keywords as $kw) {
                if (mb_stripos($text, $kw) !== false) {
                    $level = in_array($badge, ['波浪注意', '天候注意', '検査・立会', '交通規制'], true) ? 'warn' : 'info';

                    return [$level, $badge];
                }
            }
        }

        return ['ok', null];
    }

    /**
     * @param  array<string, mixed>  $thread
     * @param  list<string>  $siteTokens
     * @param  list<string>  $staffNames
     */
    private function scoreThreadMatch(array $thread, array $siteTokens, array $staffNames, bool $isCompany): int
    {
        $title = (string) $thread['title'];
        $body = (string) $thread['body'];
        $author = $this->normalizePersonName((string) $thread['author_name']);
        $score = 0;

        foreach ($siteTokens as $token) {
            if (mb_strlen($token) < 2) {
                continue;
            }
            if (mb_stripos($title, $token) !== false) {
                $score += $isCompany ? 30 : 60;
            } elseif (mb_stripos($body, $token) !== false) {
                $score += $isCompany ? 15 : 30;
            }
        }

        if ($author !== '' && ! $isCompany) {
            foreach ($staffNames as $name) {
                if ($this->normalizePersonName($name) === $author) {
                    $score += 20;
                    break;
                }
            }
        }

        return $score;
    }

    /**
     * 現場名（例: "R08-12 岩部線" / "滝ノ下治山"）から照合用キーワードを抽出する。
     *
     * @return list<string>
     */
    private function extractSiteTokens(string $workplaceName): array
    {
        $clean = trim($workplaceName);
        if ($clean === '') {
            return [];
        }

        $stripped = trim((string) preg_replace('/^(?:R\d{2}[-－]\d+\s*|№\d+\s*|No\.?\d+\s*)/ui', '', $clean));
        $tokens = array_filter(array_unique([
            $clean,
            $stripped,
            ...preg_split('/[\s　・\/／\-－()（）]+/u', $stripped) ?: [],
        ]), static fn (string $t): bool => mb_strlen(trim($t)) >= 2);

        return array_values($tokens);
    }

    private function normalizePersonName(string $name): string
    {
        return preg_replace('/[\s　]+/u', '', trim($name)) ?? '';
    }

    private function looksLikeDailyReport(string $title, string $body): bool
    {
        foreach (['日報', '今日の作業', '本日の作業', '明日の作業', '月曜日の作業', '土曜日の作業'] as $kw) {
            if (mb_stripos($title, $kw) !== false || mb_stripos($body, $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $keywords
     */
    private function isCraneName(string $name, array $keywords): bool
    {
        foreach ($keywords as $kw) {
            if ($kw !== '' && mb_stripos($name, $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * 重機・クレーン一覧の表示優先順位を返す（値が小さいほど上位）。
     * 0..N-1: priority_crane_keywords（親キリン・子キリン等）
     * 100: その他のクレーン
     * 200: 一般重機
     *
     * @param  list<string>  $priorityKeywords
     */
    private function machineSortRank(string $name, bool $isCrane, array $priorityKeywords): int
    {
        foreach (array_values($priorityKeywords) as $index => $kw) {
            if ($kw !== '' && mb_stripos($name, $kw) !== false) {
                return $index;
            }
        }

        return $isCrane ? 100 : 200;
    }

    private function firstSentence(string $text, int $maxLength): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($flat === '') {
            return '';
        }
        $parts = preg_split('/[。\/]/u', $flat);
        $first = trim((string) ($parts[0] ?? $flat));
        if ($first === '') {
            $first = $flat;
        }

        return mb_strlen($first) > $maxLength ? mb_substr($first, 0, $maxLength).'…' : $first;
    }

    private function formatShortTimestamp(string $timestamp): string
    {
        if (trim($timestamp) === '') {
            return '';
        }
        try {
            return Carbon::parse($timestamp)->format('m/d H:i');
        } catch (\Throwable) {
            return mb_substr($timestamp, 0, 16);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $sites
     * @param  list<array<string, mixed>>  $threads
     */
    private function computeFingerprint(string $workDate, array $sites, array $threads): string
    {
        $siteSig = array_map(static fn (array $s): array => [
            'id' => $s['workplace_id'],
            'name' => $s['workplace_name'],
            'staff' => array_merge(
                array_column($s['technicians'], 'id'),
                array_column($s['operators'], 'id'),
                array_column($s['workers'], 'id')
            ),
            'machines' => array_merge(
                array_column($s['equipments'], 'id'),
                array_column($s['vehicles'], 'id')
            ),
        ], $sites);

        $threadSig = array_map(static fn (array $t): array => [
            'id' => $t['id'],
            'updated_at' => $t['updated_at'],
        ], $threads);

        return sha1((string) json_encode([
            'v' => 1,
            'date' => $workDate,
            'ai' => $this->resolveAiProvider(),
            'sites' => $siteSig,
            'threads' => $threadSig,
        ], JSON_UNESCAPED_UNICODE));
    }

    private function latestSyncTimestamp(): ?string
    {
        $candidates = [];
        if (Schema::hasTable('t_intranet_schedules')) {
            $ts = DB::table('t_intranet_schedules')->max('synced_at');
            if ($ts) {
                $candidates[] = (string) $ts;
            }
        }
        if (Schema::hasTable('t_daily_dashboard_summaries')) {
            $ts = DB::table('t_daily_dashboard_summaries')->max('synced_at');
            if ($ts) {
                $candidates[] = (string) $ts;
            }
        }
        if ($candidates === []) {
            return null;
        }
        rsort($candidates);

        return $this->formatShortTimestamp($candidates[0]);
    }
}
