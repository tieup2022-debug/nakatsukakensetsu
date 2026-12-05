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
 *
 * 土曜稼働や協力会社のみの現場など、配置一覧に社員が入っていなくても
 * 前日・当日の日報（「[2]明日の作業」等）がある現場は稼働現場として自動表示し、
 * 逆に機械予定表（ガント）で重機だけが置かれていて人員・日報・メモが無い現場は
 * 「重機留置のみ（休工）」として分離する。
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
        $candidateSites = $this->loadCandidateWorkplaces($date);
        $absences = $this->loadAbsencesAndPaidLeaves($date);
        $unavailableMachines = $this->loadUnavailableMachines($date);
        $officeSchedules = $this->loadOfficeSchedules($date);
        $memos = $this->loadMemos($date);
        $recentThreads = $this->loadRecentBoardThreads($date);

        $summaryMeta = $this->resolveSummary($date, $candidateSites, $recentThreads, $forceRefresh);
        $payload = $summaryMeta['payload'];
        $siteSummaries = is_array($payload['sites'] ?? null) ? $payload['sites'] : [];
        $machinePurposes = is_array($payload['machine_purposes'] ?? null) ? $payload['machine_purposes'] : [];
        $unmatchedReports = is_array($payload['unmatched_reports'] ?? null) ? $payload['unmatched_reports'] : [];

        $craneKeywords = (array) config('daily_dashboard.crane_keywords', []);
        $priorityCraneKeywords = (array) config('daily_dashboard.priority_crane_keywords', []);

        $craneAndHeavyMovements = [];
        $parkedMovements = [];
        $enrichedSites = [];
        $parkedSites = [];

        $techCount = 0;
        $opCount = 0;
        $workerCount = 0;
        $soumuCount = 0;
        $equipmentCount = 0;
        $vehicleCount = 0;
        $craneCount = 0;
        $parkedEquipmentCount = 0;
        $parkedVehicleCount = 0;
        $alertSitesCount = 0;
        $reportOnlySitesCount = 0;

        foreach ($candidateSites as $site) {
            $wpId = (int) $site['workplace_id'];
            $summary = $siteSummaries[(string) $wpId] ?? $siteSummaries[$wpId] ?? null;
            $memoRow = $memos[$wpId] ?? null;
            $memoText = trim((string) ($memoRow['memo'] ?? ''));

            $todayWork = trim((string) ($summary['today_work'] ?? ''));
            $appliesToDate = (bool) ($summary['applies_to_date'] ?? ($todayWork !== ''));
            $alertNote = trim((string) ($summary['alert_note'] ?? ''));
            $alertBadge = trim((string) ($summary['alert_badge'] ?? ''));
            $alertLevel = (string) ($summary['alert_level'] ?? 'info');
            if (! in_array($alertLevel, ['ok', 'info', 'warn'], true)) {
                $alertLevel = 'info';
            }

            $hasStaff = (int) $site['staff_total'] > 0;
            $hasMachines = (int) $site['machine_total'] > 0;
            $hasActiveReport = $appliesToDate && $todayWork !== '';
            $hasMemo = $memoText !== '';

            // 稼働判定: 人員配置あり / 対象日の作業日報あり / 補完メモあり のいずれか
            $isActiveWork = $hasStaff || $hasActiveReport || $hasMemo;

            if (! $isActiveWork && ! $hasMachines) {
                continue;
            }

            $hasCrane = false;
            $highlightMachines = [];
            foreach ($site['equipments'] as &$eq) {
                $isCrane = $this->isCraneName($eq['name'], $craneKeywords);
                $priorityRank = $this->machineSortRank($eq['name'], $isCrane, $priorityCraneKeywords);
                $eq['is_crane'] = $isCrane;
                $eq['priority_rank'] = $priorityRank;
                if ($isCrane) {
                    $hasCrane = true;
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

            usort($site['equipments'], static function (array $a, array $b): int {
                return ($a['priority_rank'] ?? 999) <=> ($b['priority_rank'] ?? 999)
                    ?: ($a['sort'] ?? 0) <=> ($b['sort'] ?? 0)
                    ?: $a['id'] <=> $b['id'];
            });

            foreach ($site['vehicles'] as $vh) {
                if ($this->isCraneName($vh['name'], $craneKeywords)) {
                    $hasCrane = true;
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

            $siteData = array_merge($site, [
                'is_active_work' => $isActiveWork,
                'is_report_only' => $isActiveWork && ! $hasStaff,
                'has_heavy_equipment' => count($site['equipments']) > 0 || $hasCrane,
                'has_crane' => $hasCrane,
                'has_alert' => $isActiveWork && ($alertLevel === 'warn' || $alertNote !== ''),
                'today_work' => $isActiveWork ? $todayWork : '',
                'alert_note' => ($isActiveWork && $alertNote !== '') ? $alertNote : null,
                'alert_badge' => ($isActiveWork && $alertBadge !== '') ? $alertBadge : null,
                'alert_level' => $alertLevel,
                'source_thread_id' => ($isActiveWork && isset($summary['source_thread_id'])) ? (int) $summary['source_thread_id'] : null,
                'source_thread_title' => ($isActiveWork && isset($summary['source_thread_title'])) ? (string) $summary['source_thread_title'] : null,
                'source_author' => $isActiveWork ? $sourceAuthor : null,
                'source_posted_at' => $isActiveWork ? $sourcePostedAt : null,
                'memo' => $memoText,
                'memo_updated_by' => $memoRow['updated_by_name'] ?? null,
                'memo_updated_at' => $memoRow['updated_at'] ?? null,
            ]);

            if (! $isActiveWork) {
                $parkedEquipmentCount += count($site['equipments']);
                $parkedVehicleCount += count($site['vehicles']);
                foreach ($highlightMachines as $machine) {
                    $parkedMovements[] = [
                        'machine_id' => $machine['id'],
                        'machine_name' => $machine['name'],
                        'is_crane' => $machine['is_crane'],
                        'priority_rank' => $machine['priority_rank'],
                        'category' => $machine['category'],
                        'workplace_id' => $wpId,
                        'workplace_name' => $site['workplace_name'],
                        'operators' => [],
                        'purpose' => '',
                        'source_author' => null,
                        'memo' => null,
                        'is_parked_only' => true,
                    ];
                }
                $parkedSites[] = $siteData;

                continue;
            }

            if ($siteData['has_alert']) {
                $alertSitesCount++;
            }
            if (! $hasStaff) {
                $reportOnlySitesCount++;
            }

            $techCount += count($site['technicians']);
            $opCount += count($site['operators']);
            $workerCount += count($site['workers']);
            $soumuCount += count($site['soumu']);
            $equipmentCount += count($site['equipments']);
            $vehicleCount += count($site['vehicles']);

            foreach ($highlightMachines as $machine) {
                if ($machine['is_crane']) {
                    $craneCount++;
                }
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
                    'memo' => $memoText !== '' ? $memoText : null,
                    'is_parked_only' => false,
                ];
            }

            $enrichedSites[] = $siteData;
        }

        $movementSort = static function (array $a, array $b): int {
            if ($a['priority_rank'] !== $b['priority_rank']) {
                return $a['priority_rank'] <=> $b['priority_rank'];
            }

            return $a['workplace_id'] <=> $b['workplace_id'] ?: $a['machine_id'] <=> $b['machine_id'];
        };
        usort($craneAndHeavyMovements, $movementSort);
        usort($parkedMovements, $movementSort);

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
                'report_only_sites' => $reportOnlySitesCount,
                'parked_sites' => count($parkedSites),
                'total_staff' => $techCount + $opCount + $workerCount + $soumuCount,
                'technicians' => $techCount,
                'operators' => $opCount,
                'workers' => $workerCount,
                'soumu' => $soumuCount,
                'equipments' => $equipmentCount,
                'cranes' => $craneCount,
                'vehicles' => $vehicleCount,
                'parked_equipments' => $parkedEquipmentCount,
                'parked_vehicles' => $parkedVehicleCount,
                'office_schedules' => count($officeSchedules),
                'absences' => count($absences),
                'unavailable_machines' => count($unavailableMachines),
                'alert_sites' => $alertSitesCount,
            ],
            'crane_movements' => $craneAndHeavyMovements,
            'parked_movements' => $parkedMovements,
            'sites' => $enrichedSites,
            'parked_sites' => $parkedSites,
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
        $data = $this->getDashboardData($date, $force);

        return [
            'generated_by' => (string) $data['summary_generated_by'],
            'model_name' => $data['summary_model_name'],
            'site_count' => (int) $data['kpis']['active_sites'],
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
     * 有効な全現場マスタ＋対象日の配置データを統合して候補現場リストを返す。
     * （土曜稼働や協力会社のみで当日配置が0件の現場も、日報があれば表示できるよう含める）
     *
     * @return list<array<string, mixed>>
     */
    private function loadCandidateWorkplaces(string $workDate): array
    {
        if (! Schema::hasTable('m_workplace')) {
            return [];
        }

        $staffTypeCode = (string) config('assignments.master_type.staff', '1');
        $vehicleTypeCode = (string) config('assignments.master_type.vehicle', '2');
        $equipmentTypeCode = (string) config('assignments.master_type.equipment', '3');
        $companyName = (string) config('assignments.company.workplace_name', '会社');

        $activeWorkplaces = DB::table('m_workplace')
            ->select('id', 'workplace_name')
            ->where('active_flg', true)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($activeWorkplaces as $wp) {
            $wpId = (int) $wp->id;
            $grouped[$wpId] = [
                'workplace_id' => $wpId,
                'workplace_name' => (string) $wp->workplace_name,
                'is_company' => (string) $wp->workplace_name === $companyName,
                'technicians' => [],
                'operators' => [],
                'workers' => [],
                'soumu' => [],
                'equipments' => [],
                'vehicles' => [],
                'recent_staff_names' => [],
            ];
        }

        if (Schema::hasTable('t_assignment')) {
            $assignments = DB::table('t_assignment as ta')
                ->join('m_workplace as mw', 'mw.id', '=', 'ta.workplace_id')
                ->select('ta.workplace_id', 'mw.workplace_name', 'ta.master_id', 'ta.master_type')
                ->where('ta.work_date', $workDate)
                ->whereNull('ta.deleted_at')
                ->whereNull('mw.deleted_at')
                ->orderBy('ta.workplace_id')
                ->get();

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
                        'recent_staff_names' => [],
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

            // 直近7日間の担当者履歴（土曜日など当日配置が未入力でも投稿者名から現場を補助特定するため）
            if (Schema::hasTable('m_staff') && $grouped !== []) {
                $recentFrom = Carbon::createFromFormat('Y-m-d', $workDate)->subDays(7)->format('Y-m-d');
                $recentRows = DB::table('t_assignment as ta')
                    ->join('m_staff as ms', 'ms.id', '=', 'ta.master_id')
                    ->select('ta.workplace_id', 'ms.staff_name')
                    ->where('ta.master_type', $staffTypeCode)
                    ->whereBetween('ta.work_date', [$recentFrom, $workDate])
                    ->whereIn('ta.workplace_id', array_keys($grouped))
                    ->whereNull('ta.deleted_at')
                    ->whereNull('ms.deleted_at')
                    ->distinct()
                    ->get();

                foreach ($recentRows as $r) {
                    $wpId = (int) $r->workplace_id;
                    if (isset($grouped[$wpId])) {
                        $grouped[$wpId]['recent_staff_names'][] = (string) $r->staff_name;
                    }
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
            $site['recent_staff_names'] = array_values(array_unique($site['recent_staff_names']));
            $site['staff_total'] = count($site['technicians']) + count($site['operators']) + count($site['workers']) + count($site['soumu']);
            $site['machine_total'] = count($site['equipments']) + count($site['vehicles']);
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
            ->limit(50)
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

        if ($sites !== [] && $threads !== []) {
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
            $primaryTokens = $this->extractSiteTokens((string) $site['workplace_name']);
            $aliases = $this->extractAliasTokens($primaryTokens);
            $aliasNote = $aliases !== [] ? ' | 別名・工区=['.implode(', ', $aliases).']' : '';
            $siteLines[] = sprintf(
                '- workplace_id=%d | 現場名=%s%s | 人員=[%s] | 機械=[%s]',
                $site['workplace_id'],
                $site['workplace_name'],
                $aliasNote,
                implode(', ', $staff),
                implode(', ', $machines)
            );
        }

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
            '社長・幹部が毎朝いち早く「今日の各現場の作業内容」「クレーン・重機がどこで何をするか」「注意点・変更点」を把握できるよう、現場マスタと直近の掲示板日報を突き合わせて要約してください。',
            '',
            '【読み取りルール】',
            '1. 対象日当日の投稿からは「[1]今日の作業」「■本日の作業■」等を抽出する。',
            '2. 対象日の前日の投稿からは「[2]明日の作業」「■明日の作業■」等を抽出する。ただし対象日が土曜日なのに「[2]月曜日の作業」と書かれている投稿は月曜向けなので対象日（土曜）の作業とみなさないこと。',
            '3. 当日の人員配置が空（協力会社のみ稼働や土曜稼働）でも、対象日向けの作業予定が日報に明記されている現場は必ず sites に含め、applies_to_date を true にする。',
            '4. 1つの投稿に複数現場（例: 朝日漁港・大沢漁港＝R08大沢、福島トンネル、重内橋など）が書かれている場合は、別名・工区も参照して該当する workplace_id に振り分ける。',
            '5. 日報に書かれていない事実は絶対に推測・創作しない。対象日の作業予定が無い現場は today_work を ""、applies_to_date を false にする。',
            '6. today_work は幹部がすぐ読めるよう1〜2文（80〜140文字程度）に簡潔にまとめる。',
            '7. alert_note には天候・検査・立会・協力会社のみ稼働・変更点など特記すべき事項がある場合のみ簡潔に書く（無ければ null）。',
            '8. alert_level は注意・変更・天候懸念があるとき "warn"、順調なら "ok"、通常は "info"。alert_badge は短いラベル（不要なら null）。',
            '9. machine_purposes には、重機・クレーンの key（"workplace_id:machine_id"）ごとに、その機械が現場で何をするか20〜35文字程度で書く。',
            '',
            '【現場マスタ・配置一覧】',
            $siteLines !== [] ? implode("\n", $siteLines) : '（現場データなし）',
            '',
            '【直近の社内掲示板投稿】',
            implode("\n\n", $threadLines),
            '',
            '【出力JSON形式（この形式のJSONのみを返すこと）】',
            '{',
            '  "sites": {',
            '    "<workplace_id>": {',
            '      "today_work": "文字列",',
            '      "applies_to_date": true,',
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
            $todayWork = mb_substr(trim((string) ($item['today_work'] ?? '')), 0, 400);
            $appliesToDate = isset($item['applies_to_date'])
                ? (bool) $item['applies_to_date']
                : ($todayWork !== '' && ! $this->isRestWork($todayWork));
            $sites[(string) $wpId] = [
                'today_work' => $todayWork,
                'applies_to_date' => $appliesToDate && $todayWork !== '',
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
     * 「R08吉岡＝吉岡漁港」「R08大沢＝朝日漁港・大沢漁港」等の表記ゆれ・工区別名や、
     * 土曜日の「[2]明日の作業」vs「[2]月曜日の作業」の曜日判定に対応する。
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

        // 他現場の主トークン一覧を作り、別名が別現場の主名と衝突しないようにする（例: 塩釜）
        $allPrimaryByWp = [];
        foreach ($sites as $site) {
            $allPrimaryByWp[(int) $site['workplace_id']] = $this->extractSiteTokens((string) $site['workplace_name']);
        }

        $siteResults = [];
        $usedThreadIds = [];
        $machinePurposes = [];

        foreach ($sites as $site) {
            $wpId = (int) $site['workplace_id'];
            $primaryTokens = $allPrimaryByWp[$wpId] ?? [];
            $otherPrimaries = [];
            foreach ($allPrimaryByWp as $otherId => $pTokens) {
                if ($otherId !== $wpId) {
                    foreach ($pTokens as $pt) {
                        $otherPrimaries[$pt] = true;
                    }
                }
            }
            $aliasTokens = array_values(array_filter(
                $this->extractAliasTokens($primaryTokens),
                static fn (string $a): bool => ! isset($otherPrimaries[$a])
            ));
            $filterTokens = array_values(array_unique(array_merge($primaryTokens, $aliasTokens)));

            $assignedStaffNames = array_merge(
                array_column($site['technicians'], 'name'),
                array_column($site['operators'], 'name'),
                array_column($site['workers'], 'name')
            );
            $recentStaffNames = (array) ($site['recent_staff_names'] ?? []);
            $hasStaffOnDate = count($assignedStaffNames) > 0;

            $bestThread = null;
            $bestExtracted = null;
            $bestRank = -1;

            foreach ($reportThreads as $thread) {
                $score = $this->scoreThreadMatch(
                    $thread,
                    $primaryTokens,
                    $aliasTokens,
                    $assignedStaffNames,
                    $recentStaffNames,
                    (bool) $site['is_company']
                );
                if ($score <= 0) {
                    continue;
                }

                // 当日人員配置が0名の現場は、投稿者一致のみ（現場名も別名も出てこない古い投稿）での誤紐付けを防ぐため閾値を上げる
                if (! $hasStaffOnDate && $score < 25) {
                    continue;
                }

                $postedDate = substr($thread['created_at'], 0, 10);
                $extracted = $this->extractSectionsForDate($thread['body'], $postedDate, $workDate, $filterTokens);

                // 対象日に直接該当しない投稿（例: 土曜日表示中の「[2]月曜日の作業」）は、当日配置が無い現場では採用しない
                if (! $extracted['applies_to_date'] && ! $hasStaffOnDate) {
                    continue;
                }
                if ($extracted['work'] === '') {
                    continue;
                }

                // 対象日に直接該当する投稿を最優先し、次にマッチスコア・新しさで選ぶ
                $rank = ($extracted['applies_to_date'] ? 1000 : 0) + $score;
                if ($rank > $bestRank) {
                    $bestRank = $rank;
                    $bestThread = $thread;
                    $bestExtracted = $extracted;
                }
            }

            if ($bestThread === null || $bestExtracted === null) {
                continue;
            }

            $usedThreadIds[$bestThread['id']] = true;
            $todayWork = $bestExtracted['work'];
            $alertNote = $bestExtracted['notice'];
            [$alertLevel, $alertBadge] = $this->classifyAlert($todayWork.' '.($alertNote ?? ''));

            $siteResults[(string) $wpId] = [
                'today_work' => $todayWork,
                'applies_to_date' => $bestExtracted['applies_to_date'],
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
            $extracted = $this->extractSectionsForDate($thread['body'], $postedDate, $workDate, []);
            if (! $extracted['applies_to_date'] || $extracted['work'] === '') {
                continue;
            }
            $unmatched[] = [
                'thread_id' => $thread['id'],
                'title' => $thread['title'],
                'author' => $thread['author_name'],
                'posted_at' => $this->formatShortTimestamp($thread['created_at']),
                'summary' => mb_substr($extracted['work'], 0, 160),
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
     * 投稿日と対象日の関係（曜日・見出し「明日／月曜／土曜」等）を考慮して作業欄と特記事項を抽出する。
     *
     * @param  list<string>  $siteTokens
     * @return array{work: string, notice: ?string, applies_to_date: bool}
     */
    public function extractSectionsForDate(string $body, string $postedDate, string $workDate, array $siteTokens = []): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);

        $todaySection = $this->extractBlock($normalized, [
            '/[\[［【]?\s*[1１]\s*[\]］】]?\s*(?:今日|本日)の作業\s*[：:]?/u',
            '/■\s*(?:今日|本日)の作業\s*■/u',
        ], [
            '/[\[［【]?\s*[2２]\s*[\]］】]?\s*(?:明日|翌日|月曜日?|火曜日?|水曜日?|木曜日?|金曜日?|土曜日?|日曜日?|来週)[^：\n]*[：:]?/u',
            '/■\s*(?:明日|翌日|月曜日?|土曜日?|日曜日?|来週)[^■\n]*■/u',
            '/[\[［【]?\s*[3３]\s*[\]］】]?\s*特記事項\s*[：:]?/u',
            '/■\s*特記事項\s*■/u',
        ]);

        $nextHeader = '';
        if (preg_match('/(?:[\[［【]?\s*[2２]\s*[\]］】]?\s*|■\s*)((?:明日|翌日|月曜日?|火曜日?|水曜日?|木曜日?|金曜日?|土曜日?|日曜日?|来週)[^：:\n■]*)/u', $normalized, $hm)) {
            $nextHeader = trim((string) $hm[1]);
        }

        $nextDaySection = $this->extractBlock($normalized, [
            '/[\[［【]?\s*[2２]\s*[\]］】]?\s*(?:明日|翌日|月曜日?|火曜日?|水曜日?|木曜日?|金曜日?|土曜日?|日曜日?|来週)[^：\n]*[：:]?/u',
            '/■\s*(?:明日|翌日|月曜日?|土曜日?|日曜日?|来週)[^■\n]*■/u',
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

        $appliesToDate = false;
        $work = '';

        try {
            $targetCarbon = Carbon::createFromFormat('Y-m-d', $workDate)->startOfDay();
            $postedCarbon = Carbon::createFromFormat('Y-m-d', $postedDate)->startOfDay();
            $daysDiff = (int) $postedCarbon->diffInDays($targetCarbon, false);
            $targetDow = (int) $targetCarbon->dayOfWeek;
        } catch (\Throwable) {
            $daysDiff = $postedDate === $workDate ? 0 : 1;
            $targetDow = (int) date('w', strtotime($workDate));
        }

        if ($daysDiff === 0) {
            $work = $todaySection !== '' ? $todaySection : $nextDaySection;
            if ($work === '' && $nextHeader === '') {
                $work = $this->firstSentence($normalized, 140);
            }
            $appliesToDate = $work !== '' && ! $this->isRestWork($work);
        } elseif ($daysDiff > 0) {
            $explicitDow = $this->detectExplicitWeekday($nextHeader);
            if ($explicitDow !== null) {
                // 例: 「[2]月曜日の作業」→ 月曜のみ true、土曜では false
                if ($explicitDow === $targetDow && $daysDiff <= 4) {
                    $work = $nextDaySection;
                    $appliesToDate = $work !== '' && ! $this->isRestWork($work);
                }
            } elseif (mb_stripos($nextHeader, '来週') !== false) {
                if ($targetDow === Carbon::MONDAY && $daysDiff <= 4) {
                    $work = $nextDaySection;
                    $appliesToDate = $work !== '' && ! $this->isRestWork($work);
                }
            } else {
                // 「[2]明日の作業」または自由記述
                $candidate = $nextDaySection !== ''
                    ? $nextDaySection
                    : ($todaySection === '' ? $this->firstSentence($normalized, 140) : '');

                if ($daysDiff === 1 && $targetDow !== Carbon::SUNDAY) {
                    $work = $candidate;
                    $appliesToDate = $work !== '' && ! $this->isRestWork($work);
                } elseif ($targetDow === Carbon::SUNDAY && $daysDiff <= 2 && preg_match('/日曜/u', $candidate.' '.$noticeSection)) {
                    $work = $candidate;
                    $appliesToDate = $work !== '' && ! $this->isRestWork($work);
                } elseif ($targetDow === Carbon::MONDAY && $daysDiff <= 3) {
                    $work = $candidate;
                    $appliesToDate = $work !== '' && ! $this->isRestWork($work);
                }
            }
        }

        if ($work !== '' && $siteTokens !== []) {
            $filtered = $this->filterMultiSiteLines($work, $siteTokens);
            if ($filtered !== '') {
                $work = $filtered;
            }
        }

        // 「本日続き」「同上」のように前日作業を参照している場合、同投稿の[1]今日の作業を補足する
        if ($work !== '' && $todaySection !== '' && preg_match('/(?:本日(?:の)?続き|今日(?:の)?続き|同上)/u', $work)) {
            $refToday = $siteTokens !== [] ? $this->filterMultiSiteLines($todaySection, $siteTokens) : $todaySection;
            if ($refToday !== '') {
                $work .= '（※前日内容：'.$this->firstSentence($refToday, 55).'）';
            }
        }

        if ($this->isRestWork($work)) {
            $work = '';
            $appliesToDate = false;
        }

        return [
            'work' => mb_substr(trim($work), 0, 260),
            'notice' => $this->cleanNotice($noticeSection),
            'applies_to_date' => $appliesToDate,
        ];
    }

    /**
     * 後方互換ヘルパー。
     *
     * @param  list<string>  $siteTokens
     * @return array{work: string, notice: ?string}
     */
    public function extractSectionsFromReport(string $body, bool $preferTodaySection, array $siteTokens = []): array
    {
        $target = '2026-12-02';
        $posted = $preferTodaySection ? '2026-12-02' : '2026-12-01';
        $res = $this->extractSectionsForDate($body, $posted, $target, $siteTokens);

        return ['work' => $res['work'], 'notice' => $res['notice']];
    }

    private function detectExplicitWeekday(string $header): ?int
    {
        if ($header === '') {
            return null;
        }
        $map = [
            '日曜' => Carbon::SUNDAY,
            '月曜' => Carbon::MONDAY,
            '火曜' => Carbon::TUESDAY,
            '水曜' => Carbon::WEDNESDAY,
            '木曜' => Carbon::THURSDAY,
            '金曜' => Carbon::FRIDAY,
            '土曜' => Carbon::SATURDAY,
        ];
        foreach ($map as $label => $dow) {
            if (mb_stripos($header, $label) !== false) {
                return $dow;
            }
        }

        return null;
    }

    private function isRestWork(string $text): bool
    {
        $clean = trim((string) preg_replace('/[\s　・。．、]+/u', '', $text));
        if ($clean === '') {
            return true;
        }

        return in_array($clean, [
            '休工',
            '現場休工',
            '休み',
            'お休み',
            '休日',
            '作業なし',
            '作業無し',
            '予定なし',
            '予定無し',
            '稼働なし',
            'なし',
            '無し',
            '-',
            '―',
        ], true);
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
     * @param  list<string>  $primaryTokens
     * @param  list<string>  $aliasTokens
     * @param  list<string>  $assignedStaffNames
     * @param  list<string>  $recentStaffNames
     */
    private function scoreThreadMatch(
        array $thread,
        array $primaryTokens,
        array $aliasTokens,
        array $assignedStaffNames,
        array $recentStaffNames,
        bool $isCompany,
    ): int {
        $title = (string) $thread['title'];
        $body = (string) $thread['body'];
        $author = $this->normalizePersonName((string) $thread['author_name']);
        $score = 0;

        foreach ($primaryTokens as $token) {
            if (mb_strlen($token) < 2) {
                continue;
            }
            if (mb_stripos($title, $token) !== false) {
                $score += $isCompany ? 30 : 60;
            } elseif (mb_stripos($body, $token) !== false) {
                $score += $isCompany ? 15 : 35;
            }
        }

        foreach ($aliasTokens as $alias) {
            if (mb_strlen($alias) < 2) {
                continue;
            }
            if (mb_stripos($title, $alias) !== false) {
                $score += 45;
            } elseif (mb_stripos($body, $alias) !== false) {
                $score += 25;
            }
        }

        if ($author !== '' && ! $isCompany) {
            foreach ($assignedStaffNames as $name) {
                if ($this->normalizePersonName($name) === $author) {
                    $score += 20;
                    break;
                }
            }
            if ($score > 0) {
                foreach ($recentStaffNames as $name) {
                    if ($this->normalizePersonName($name) === $author) {
                        $score += 10;
                        break;
                    }
                }
            }
        }

        return $score;
    }

    /**
     * 現場名（例: "R08吉岡" / "R08-12 岩部線" / "R08滝ノ下" / "R08桧倉維持"）から照合用主キーワードを抽出する。
     *
     * @return list<string>
     */
    public function extractSiteTokens(string $workplaceName): array
    {
        $clean = trim($workplaceName);
        if ($clean === '') {
            return [];
        }

        // "R08吉岡", "R08-11 吉岡", "令和8年 吉岡", "No.15 会社" 等の先頭記号を除去
        $stripped = trim((string) preg_replace('/^(?:R\d{1,2}(?:[-－]\d+)?\s*|令和\d+年度?\s*|№\d+\s*|No\.?\d+\s*)/ui', '', $clean));
        $candidates = [
            $clean,
            $stripped,
            ...preg_split('/[\s　・\/／\-－()（）]+/u', $stripped) ?: [],
        ];

        // 末尾の一般語（維持・工事・漁港・線 等）を除いたコア地名も追加（2文字以上残る場合のみ）
        foreach (array_values($candidates) as $cand) {
            $core = trim((string) preg_replace('/(?:維持|工事|現場|漁港|海岸|治山|林道|支線|補修|改良|線)$/u', '', $cand));
            if (mb_strlen($core) >= 2 && $core !== $cand) {
                $candidates[] = $core;
            }
        }

        // カタカナ「ノ」とひらがな「の」の表記ゆれを相互展開（滝ノ下 ⇔ 滝の下）
        foreach (array_values($candidates) as $cand) {
            if (str_contains($cand, 'ノ')) {
                $candidates[] = str_replace('ノ', 'の', $cand);
            }
            if (str_contains($cand, 'の')) {
                $candidates[] = str_replace('の', 'ノ', $cand);
            }
        }

        $tokens = array_filter(array_unique($candidates), static fn (string $t): bool => mb_strlen(trim($t)) >= 2);

        return array_values($tokens);
    }

    /**
     * 主トークンに紐づく工区名・漁港名などの別名トークンを返す。
     *
     * @param  list<string>  $primaryTokens
     * @return list<string>
     */
    private function extractAliasTokens(array $primaryTokens): array
    {
        $aliasMap = (array) config('daily_dashboard.site_aliases', []);
        $aliases = [];

        foreach ($aliasMap as $key => $list) {
            if (! is_string($key) || $key === '' || ! is_array($list)) {
                continue;
            }
            foreach ($primaryTokens as $pt) {
                if (mb_stripos($pt, $key) !== false) {
                    foreach ($list as $item) {
                        $val = trim((string) $item);
                        if (mb_strlen($val) >= 2) {
                            $aliases[] = $val;
                        }
                    }
                    break;
                }
            }
        }

        return array_values(array_unique($aliases));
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
            'v' => 3,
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
