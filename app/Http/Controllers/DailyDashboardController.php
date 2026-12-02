<?php

namespace App\Http\Controllers;

use App\Services\DailyDashboardService;
use App\Services\UserService;
use App\Support\UserPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 今日の現場ダッシュボード（社長・幹部向け朝礼ビュー）。
 */
class DailyDashboardController extends Controller
{
    public function __construct(
        private readonly DailyDashboardService $dashboardService,
        private readonly UserService $userService,
    ) {}

    public function index(Request $request): View
    {
        $requestedDate = (string) $request->query('work_date', '');
        $workDate = $requestedDate !== ''
            ? $this->dashboardService->normalizeDate($requestedDate)
            : now()->format('Y-m-d');

        $dashboard = $this->dashboardService->getDashboardData($workDate);
        $user = $this->currentUser($request);
        $canManageDashboard = $user !== null && UserPermission::isManager($user->permission ?? null);

        return view('top.daily_dashboard', [
            'title' => '今日の現場ダッシュボード',
            'dashboard' => $dashboard,
            'canManageDashboard' => $canManageDashboard,
        ]);
    }

    public function saveMemo(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'workplace_id' => ['required', 'integer', 'min:0'],
            'memo' => ['nullable', 'string', 'max:2000'],
        ]);

        $user = $this->currentUser($request);
        $result = $this->dashboardService->saveMemo(
            (string) $validated['work_date'],
            (int) $validated['workplace_id'],
            (string) ($validated['memo'] ?? ''),
            $user ? (int) $user->id : null,
            $user ? (string) ($user->user_name ?? '') : null,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $result['ok'],
                'memo' => $result['memo'],
                'updated_by_name' => $result['updated_by_name'],
                'updated_at' => $result['updated_at'],
                'message' => $result['memo'] === '' ? '補完メモをクリアしました。' : '補完メモを保存しました。',
            ], $result['ok'] ? 200 : 500);
        }

        return redirect()
            ->route('top.daily.dashboard', ['work_date' => $validated['work_date']])
            ->with($result['ok'] ? 'status' : 'error', $result['ok'] ? '補完メモを保存しました。' : '補完メモの保存に失敗しました。');
    }

    public function refresh(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $res = $this->dashboardService->refreshSummary((string) $validated['work_date'], force: true);
        $modeLabel = $res['generated_by'] === 'ai' ? 'AI要約' : '自動抽出';

        return redirect()
            ->route('top.daily.dashboard', ['work_date' => $validated['work_date']])
            ->with('status', sprintf('最新の配置・日報からサマリーを更新しました（%s・対象現場 %d件）。', $modeLabel, $res['site_count']));
    }

    private function currentUser(Request $request): ?object
    {
        $uid = (int) $request->session()->get('login_user_id');
        if ($uid <= 0) {
            return null;
        }

        $user = $this->userService->GetUser($uid);

        return is_object($user) ? $user : null;
    }
}
