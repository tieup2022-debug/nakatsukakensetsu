@extends('layouts.app')

@push('styles')
<style>
    .dd-header-bar {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 0.75rem;
        padding: 1rem 1.25rem;
    }
    .dd-kpi-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 0.75rem;
        padding: 0.9rem 1rem;
        height: 100%;
        width: 100%;
        text-align: left;
        display: block;
        cursor: pointer;
        transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.1s ease;
    }
    .dd-kpi-card:hover,
    .dd-kpi-card:focus-visible {
        border-color: #3b82f6;
        box-shadow: 0 6px 16px rgba(29, 78, 216, 0.1) !important;
        transform: translateY(-1px);
        outline: none;
    }
    .dd-kpi-card:active {
        transform: translateY(0);
    }
    .dd-kpi-label {
        font-size: 0.78rem;
        font-weight: 600;
        color: #64748b;
        letter-spacing: 0.02em;
    }
    .dd-kpi-more {
        font-size: 0.7rem;
        font-weight: 600;
        color: #2563eb;
        background: #eff6ff;
        padding: 0.1rem 0.45rem;
        border-radius: 999px;
        white-space: nowrap;
    }
    .dd-kpi-value {
        font-size: 1.65rem;
        font-weight: 700;
        color: #0f172a;
        line-height: 1.2;
    }
    .dd-kpi-sub {
        font-size: 0.76rem;
        color: #64748b;
        margin-top: 0.25rem;
    }
    .dd-crane-panel {
        background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
        border: 1px solid #f59e0b;
        border-left: 5px solid #d97706;
        border-radius: 0.75rem;
        padding: 1rem 1.25rem;
    }
    .dd-crane-row {
        background: rgba(255, 255, 255, 0.88);
        border: 1px solid rgba(217, 119, 6, 0.25);
        border-radius: 0.5rem;
        padding: 0.65rem 0.85rem;
    }
    .dd-site-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 0.75rem;
        transition: box-shadow 0.15s ease, border-color 0.15s ease;
    }
    .dd-site-card:hover {
        border-color: #cbd5e1;
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.06);
    }
    .dd-site-card.has-warn {
        border-left: 4px solid #f59e0b;
    }
    .dd-site-card.has-crane {
        border-left: 4px solid #d97706;
    }
    .dd-work-box {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 0.5rem;
        padding: 0.7rem 0.85rem;
        font-size: 0.92rem;
        line-height: 1.6;
        color: #1e293b;
    }
    .dd-alert-box {
        background: #fffbeb;
        border: 1px solid #fde68a;
        border-radius: 0.5rem;
        padding: 0.55rem 0.8rem;
        font-size: 0.86rem;
        color: #92400e;
    }
    .dd-memo-box {
        background: #f0f9ff;
        border: 1px solid #bae6fd;
        border-radius: 0.5rem;
        padding: 0.65rem 0.85rem;
    }
    .dd-chip {
        display: inline-flex;
        align-items: center;
        gap: 0.25rem;
        font-size: 0.78rem;
        padding: 0.2rem 0.5rem;
        border-radius: 999px;
        font-weight: 500;
        line-height: 1.25;
    }
    .dd-chip-tech { background: #dbeafe; color: #1e40af; }
    .dd-chip-op { background: #e0e7ff; color: #3730a3; }
    .dd-chip-worker { background: #f1f5f9; color: #334155; }
    .dd-chip-soumu { background: #f3e8ff; color: #6b21a8; }
    .dd-chip-crane { background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; font-weight: 700; }
    .dd-chip-equip { background: #ffedd5; color: #9a3412; }
    .dd-chip-vehicle { background: #ecfdf5; color: #065f46; }
    .dd-side-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 0.75rem;
        overflow: hidden;
    }
    .dd-side-card-header {
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
        padding: 0.75rem 1rem;
        font-weight: 700;
        font-size: 0.92rem;
        color: #0f172a;
    }
    .dd-schedule-time {
        min-width: 3.4rem;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 0.82rem;
        font-weight: 600;
        color: #1d4ed8;
    }
    .dd-filter-btn.active {
        background-color: #1d4ed8;
        color: #ffffff;
        border-color: #1d4ed8;
    }
    details.dd-parked-details > summary {
        list-style: none;
        cursor: pointer;
    }
    details.dd-parked-details > summary::-webkit-details-marker {
        display: none;
    }
</style>
@endpush

@section('content')
@php
    $kpis = $dashboard['kpis'];
    $workDate = $dashboard['work_date'];
    $parkedSites = $dashboard['parked_sites'] ?? [];
    $parkedMovements = $dashboard['parked_movements'] ?? [];
    $parkedMachineTotal = ($kpis['parked_equipments'] ?? 0) + ($kpis['parked_vehicles'] ?? 0);
@endphp

<div class="d-flex flex-column gap-3">
    {{-- ヘッダー＆日付切替 --}}
    <div class="dd-header-bar shadow-sm">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h1 class="h4 fw-bold mb-0 text-dark">📊 今日の現場ダッシュボード</h1>
                    @if ($dashboard['summary_generated_by'] === 'ai')
                        <span class="badge rounded-pill text-bg-primary">AI要約</span>
                    @else
                        <span class="badge rounded-pill text-bg-secondary">自動抽出</span>
                    @endif
                </div>
                <div class="text-muted small mt-1 d-flex flex-wrap gap-3">
                    <span>対象日: <strong class="text-dark">{{ $dashboard['work_date_label'] }}</strong></span>
                    @if (!empty($dashboard['last_synced_at']))
                        <span>最終更新: {{ $dashboard['last_synced_at'] }}</span>
                    @endif
                    <span>配置一覧＋社内掲示板日報＋事務所予定表を統合表示</span>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ route('top.daily.dashboard', ['work_date' => $dashboard['prev_date']]) }}"
                   class="btn btn-outline-secondary btn-sm" title="前日">◀ 前日</a>

                <form method="GET" action="{{ route('top.daily.dashboard') }}" class="d-inline-flex align-items-center">
                    <input
                        type="text"
                        name="work_date"
                        value="{{ $workDate }}"
                        class="form-control form-control-sm js-datepicker text-center fw-semibold"
                        style="width: 8.5rem;"
                        data-datepicker-submit
                        readonly
                        aria-label="対象日を選択"
                    >
                </form>

                <a href="{{ route('top.daily.dashboard', ['work_date' => $dashboard['next_date']]) }}"
                   class="btn btn-outline-secondary btn-sm" title="翌日">翌日 ▶</a>

                @if ($workDate !== $dashboard['today_date'])
                    <a href="{{ route('top.daily.dashboard', ['work_date' => $dashboard['today_date']]) }}"
                       class="btn btn-outline-primary btn-sm">今日へ</a>
                @endif

                @if ($canManageDashboard)
                    <form method="POST" action="{{ route('top.daily.dashboard.refresh') }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="work_date" value="{{ $workDate }}">
                        <button type="submit" class="btn btn-primary btn-sm">🔄 サマリー再更新</button>
                    </form>
                @endif
            </div>
        </div>
    </div>

    {{-- KPI サマリー 4カード（タップで内訳モーダルを開く） --}}
    <div class="row g-3">
        <div class="col-6 col-xl-3">
            <button type="button"
                    class="dd-kpi-card shadow-sm"
                    data-bs-toggle="modal"
                    data-bs-target="#ddKpiModalSites"
                    aria-label="稼働現場数の内訳を表示">
                <div class="d-flex justify-content-between align-items-center gap-1">
                    <span class="dd-kpi-label">稼働現場数</span>
                    <span class="dd-kpi-more">内訳 ›</span>
                </div>
                <div class="dd-kpi-value mt-1">{{ $kpis['active_sites'] }} <span class="fs-6 fw-normal text-muted">現場</span></div>
                <div class="dd-kpi-sub">
                    @if ($kpis['alert_sites'] > 0)
                        <span class="text-warning-emphasis fw-semibold">⚠ 注意・特記 {{ $kpis['alert_sites'] }}件</span>
                    @else
                        大きな特記・注意なし
                    @endif
                    @if (($kpis['parked_sites'] ?? 0) > 0)
                        <span class="d-block text-muted">（ほか機械留置のみ {{ $kpis['parked_sites'] }}現場）</span>
                    @endif
                </div>
            </button>
        </div>

        <div class="col-6 col-xl-3">
            <button type="button"
                    class="dd-kpi-card shadow-sm"
                    data-bs-toggle="modal"
                    data-bs-target="#ddKpiModalStaff"
                    aria-label="出動人員の内訳を表示">
                <div class="d-flex justify-content-between align-items-center gap-1">
                    <span class="dd-kpi-label">出動人員</span>
                    <span class="dd-kpi-more">内訳 ›</span>
                </div>
                <div class="dd-kpi-value mt-1">{{ $kpis['total_staff'] }} <span class="fs-6 fw-normal text-muted">名</span></div>
                <div class="dd-kpi-sub">
                    技術 {{ $kpis['technicians'] }} / OP {{ $kpis['operators'] }} / 作業員 {{ $kpis['workers'] }}
                    @if ($kpis['soumu'] > 0)
                        / 総務 {{ $kpis['soumu'] }}
                    @endif
                    @if (($kpis['report_only_sites'] ?? 0) > 0)
                        <span class="d-block text-primary-emphasis">＋日報稼働（協力会社等）{{ $kpis['report_only_sites'] }}現場</span>
                    @endif
                </div>
            </button>
        </div>

        <div class="col-6 col-xl-3">
            <button type="button"
                    class="dd-kpi-card shadow-sm"
                    data-bs-toggle="modal"
                    data-bs-target="#ddKpiModalMachines"
                    aria-label="重機・車両稼働の内訳を表示">
                <div class="d-flex justify-content-between align-items-center gap-1">
                    <span class="dd-kpi-label">重機・車両稼働</span>
                    <span class="dd-kpi-more">内訳 ›</span>
                </div>
                <div class="dd-kpi-value mt-1">
                    {{ $kpis['equipments'] }} <span class="fs-6 fw-normal text-muted">重機</span>
                    <span class="fs-5 text-muted fw-normal">/ {{ $kpis['vehicles'] }} 車両</span>
                </div>
                <div class="dd-kpi-sub">
                    @if ($kpis['cranes'] > 0)
                        <span class="text-warning-emphasis fw-semibold">🏗️ クレーン系 {{ $kpis['cranes'] }}台稼働</span>
                    @else
                        クレーン系稼働なし
                    @endif
                    @if ($parkedMachineTotal > 0)
                        <span class="d-block text-muted">（ほか休工留置 {{ $parkedMachineTotal }}台）</span>
                    @endif
                </div>
            </button>
        </div>

        <div class="col-6 col-xl-3">
            <button type="button"
                    class="dd-kpi-card shadow-sm"
                    data-bs-toggle="modal"
                    data-bs-target="#ddKpiModalSchedules"
                    aria-label="事務所予定・休みの内訳を表示">
                <div class="d-flex justify-content-between align-items-center gap-1">
                    <span class="dd-kpi-label">事務所予定・休み</span>
                    <span class="dd-kpi-more">内訳 ›</span>
                </div>
                <div class="dd-kpi-value mt-1">{{ $kpis['office_schedules'] }} <span class="fs-6 fw-normal text-muted">件</span></div>
                <div class="dd-kpi-sub">
                    休み・有給 {{ $kpis['absences'] }}名 / 使用不可機械 {{ $kpis['unavailable_machines'] }}台
                </div>
            </button>
        </div>
    </div>

    {{-- クレーン・重機の動き ハイライト（ABCセンター確認用） --}}
    <section class="dd-crane-panel shadow-sm" aria-label="クレーン・重機の動き">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <div>
                <h2 class="h6 fw-bold mb-0 text-dark">🏗️ クレーン・重機の動き（ABCセンター確認用）</h2>
                <div class="small text-muted">どの重機・クレーンが、どの現場で、誰の担当で何の作業を行うかを一覧表示</div>
            </div>
            <a href="{{ route('top.machine.schedule', ['start_date' => $workDate]) }}" class="btn btn-sm btn-outline-dark bg-white">
                🛠️ 機械予定表を開く
            </a>
        </div>

        @if ($dashboard['crane_movements'] === [])
            <div class="bg-white bg-opacity-75 rounded p-3 small text-muted">
                対象日（{{ $dashboard['work_date_label'] }}）に稼働現場へ配置されている重機・クレーンはありません。
            </div>
        @else
            <div class="d-flex flex-column gap-2">
                @foreach ($dashboard['crane_movements'] as $mv)
                    <div class="dd-crane-row d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            @if ($mv['is_crane'])
                                <span class="badge text-bg-warning text-dark">クレーン</span>
                            @else
                                <span class="badge text-bg-secondary">重機</span>
                            @endif
                            <strong class="text-dark">{{ $mv['machine_name'] }}</strong>
                            <span class="text-muted">→</span>
                            <a href="#site-card-{{ $mv['workplace_id'] }}" class="fw-bold text-primary text-decoration-none">
                                {{ $mv['workplace_name'] }}
                            </a>
                            @if ($mv['operators'] !== [])
                                <span class="small text-muted">（担当: {{ implode('・', $mv['operators']) }}）</span>
                            @endif
                        </div>
                        <div class="small text-dark flex-md-grow-1 text-md-end">
                            @if ($mv['purpose'] !== '')
                                <span>{{ $mv['purpose'] }}</span>
                                @if (!empty($mv['source_author']))
                                    <span class="text-muted ms-1">（投稿：{{ $mv['source_author'] }}）</span>
                                @endif
                            @else
                                <span class="text-muted">作業内容：日報未連携（現場カードで補完メモ入力可）</span>
                            @endif
                            @if (!empty($mv['memo']))
                                <div class="text-primary fw-semibold mt-1">💬 補完: {{ $mv['memo'] }}</div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($parkedMovements !== [])
            <details class="dd-parked-details mt-2">
                <summary class="small text-muted fw-semibold py-1">
                    ▸ 休工・配置未入力現場の留置機械を表示（{{ count($parkedMovements) }}台）
                </summary>
                <div class="d-flex flex-column gap-1 mt-2">
                    @foreach ($parkedMovements as $pmv)
                        <div class="bg-white bg-opacity-75 rounded px-3 py-2 small d-flex flex-wrap justify-content-between align-items-center gap-2 border">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="badge text-bg-light border text-secondary">現場留置</span>
                                <strong class="text-secondary">{{ $pmv['machine_name'] }}</strong>
                                <span class="text-muted">→ {{ $pmv['workplace_name'] }}</span>
                            </div>
                            <span class="text-muted">人員配置・本日の作業日報なし</span>
                        </div>
                    @endforeach
                </div>
            </details>
        @endif
    </section>

    {{-- メイン 2カラム --}}
    <div class="row g-3 align-items-start">
        {{-- 左：現場ごとの動き --}}
        <div class="col-12 col-xl-8 d-flex flex-column gap-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h5 fw-bold mb-0 text-dark">現場ごとの動き（配置 × 日報）</h2>
                <div class="btn-group btn-group-sm" role="group" aria-label="現場フィルター">
                    <button type="button" class="btn btn-outline-secondary dd-filter-btn active" data-site-filter="all">
                        すべて ({{ count($dashboard['sites']) }})
                    </button>
                    <button type="button" class="btn btn-outline-secondary dd-filter-btn" data-site-filter="heavy">
                        重機・クレーン
                    </button>
                    <button type="button" class="btn btn-outline-secondary dd-filter-btn" data-site-filter="alert">
                        注意・特記あり ({{ $kpis['alert_sites'] }})
                    </button>
                </div>
            </div>

            @if ($dashboard['sites'] === [])
                <div class="dd-site-card p-4 text-center text-muted shadow-sm">
                    <div class="fw-semibold mb-1">対象日（{{ $dashboard['work_date_label'] }}）の稼働現場データがありません。</div>
                    <div class="small mb-3">配置一覧への登録、または社内掲示板への作業日報（「[2]明日の作業」等）があると自動で表示されます。</div>
                    <a href="{{ route('top.assignment', ['work_date' => $workDate]) }}" class="btn btn-outline-primary btn-sm">
                        📋 配置一覧を開く
                    </a>
                </div>
            @else
                <div class="d-flex flex-column gap-3" id="ddSiteCardList">
                    @foreach ($dashboard['sites'] as $site)
                        @php
                            $wpId = $site['workplace_id'];
                            $cardClass = $site['has_crane'] ? 'has-crane' : ($site['has_alert'] ? 'has-warn' : '');
                        @endphp
                        <article
                            id="site-card-{{ $wpId }}"
                            class="dd-site-card {{ $cardClass }} p-3 shadow-sm"
                            data-site-card
                            data-has-heavy="{{ $site['has_heavy_equipment'] ? '1' : '0' }}"
                            data-has-alert="{{ $site['has_alert'] ? '1' : '0' }}"
                        >
                            {{-- 現場ヘッダー --}}
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <h3 class="h6 fw-bold mb-0 text-dark">{{ $site['workplace_name'] }}</h3>
                                    @if ($site['is_company'])
                                        <span class="badge text-bg-light border text-secondary">社内・土場</span>
                                    @endif
                                    @if (!empty($site['is_report_only']))
                                        <span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle">日報より稼働（社員配置なし）</span>
                                    @endif
                                    @if ($site['has_crane'])
                                        <span class="badge text-bg-warning text-dark">クレーン稼働</span>
                                    @endif
                                    @if (!empty($site['alert_badge']))
                                        <span class="badge {{ $site['alert_level'] === 'warn' ? 'text-bg-danger' : 'text-bg-info text-dark' }}">
                                            {{ $site['alert_badge'] }}
                                        </span>
                                    @endif
                                </div>
                                <div class="d-flex align-items-center gap-2 small text-muted">
                                    <span>人員 <strong>{{ $site['staff_total'] }}</strong>名</span>
                                    <span>・</span>
                                    <span>機械 <strong>{{ $site['machine_total'] }}</strong>台</span>
                                    <a href="{{ route('top.assignment', ['work_date' => $workDate, 'workplace_id' => $wpId]) }}"
                                       class="btn btn-link btn-sm p-0 text-decoration-none ms-1">配置詳細</a>
                                </div>
                            </div>

                            {{-- 今日の作業内容 --}}
                            <div class="dd-work-box mb-2">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                    <span class="small fw-semibold text-muted">本日の作業予定（日報抽出）</span>
                                    @if (!empty($site['source_author']))
                                        <span class="badge text-bg-light border text-dark fw-semibold">
                                            👤 投稿者：{{ $site['source_author'] }}@if (!empty($site['source_posted_at']))（{{ $site['source_posted_at'] }}）@endif
                                        </span>
                                    @endif
                                </div>
                                @if ($site['today_work'] !== '')
                                    <div>{{ $site['today_work'] }}</div>
                                @else
                                    <div class="text-muted small">対応する作業日報がまだ見つかっていません。必要に応じて下の補完メモをご記入ください。</div>
                                @endif
                            </div>

                            {{-- 特記事項・注意点 --}}
                            @if (!empty($site['alert_note']))
                                <div class="dd-alert-box mb-2">
                                    <strong>⚠ 特記・注意点：</strong>{{ $site['alert_note'] }}
                                    @if (!empty($site['source_author']))
                                        <span class="small text-muted ms-1">（投稿者：{{ $site['source_author'] }}）</span>
                                    @endif
                                </div>
                            @endif

                            {{-- 稼働人員・重機・車両 --}}
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                @foreach ($site['technicians'] as $st)
                                    <span class="dd-chip dd-chip-tech">技術: {{ $st['name'] }}</span>
                                @endforeach
                                @foreach ($site['operators'] as $st)
                                    <span class="dd-chip dd-chip-op">OP: {{ $st['name'] }}</span>
                                @endforeach
                                @foreach ($site['workers'] as $st)
                                    <span class="dd-chip dd-chip-worker">{{ $st['name'] }}</span>
                                @endforeach
                                @foreach ($site['soumu'] as $st)
                                    <span class="dd-chip dd-chip-soumu">総務: {{ $st['name'] }}</span>
                                @endforeach
                                @foreach ($site['equipments'] as $eq)
                                    @php
                                        $isCraneEq = !empty($eq['is_crane']);
                                    @endphp
                                    <span class="dd-chip {{ $isCraneEq ? 'dd-chip-crane' : 'dd-chip-equip' }}">
                                        {{ $isCraneEq ? '🏗️' : '🚜' }} {{ $eq['name'] }}
                                    </span>
                                @endforeach
                                @foreach ($site['vehicles'] as $vh)
                                    <span class="dd-chip dd-chip-vehicle">🚚 {{ $vh['name'] }}</span>
                                @endforeach
                            </div>

                            {{-- 元日報リンク --}}
                            @if (!empty($site['source_thread_id']))
                                <div class="small text-muted mb-2 d-flex flex-wrap align-items-center gap-2">
                                    <span>📄 元日報:</span>
                                    <a href="{{ route('board.show', ['thread' => $site['source_thread_id']]) }}"
                                       class="text-decoration-none fw-semibold">
                                        {{ $site['source_thread_title'] ?: '掲示板スレッド #'.$site['source_thread_id'] }}
                                    </a>
                                    @if (!empty($site['source_author']))
                                        <span>（{{ $site['source_author'] }} / {{ $site['source_posted_at'] }}）</span>
                                    @endif
                                </div>
                            @endif

                            {{-- 専務・管理者 補完メモ --}}
                            @if ($canManageDashboard)
                                <div class="dd-memo-box mt-2">
                                    <form method="POST"
                                          action="{{ route('top.daily.dashboard.memo') }}"
                                          class="js-dd-memo-form"
                                          data-workplace-id="{{ $wpId }}">
                                        @csrf
                                        <input type="hidden" name="work_date" value="{{ $workDate }}">
                                        <input type="hidden" name="workplace_id" value="{{ $wpId }}">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                            <label for="memo-{{ $wpId }}" class="small fw-bold text-primary-emphasis mb-0">
                                                💬 補完メモ（社長・幹部への補足説明）
                                            </label>
                                            <span class="small text-muted js-memo-meta">
                                                @if (!empty($site['memo_updated_by']))
                                                    更新: {{ $site['memo_updated_by'] }}（{{ $site['memo_updated_at'] }}）
                                                @endif
                                            </span>
                                        </div>
                                        <div class="d-flex flex-column flex-sm-row gap-2">
                                            <input
                                                id="memo-{{ $wpId }}"
                                                type="text"
                                                name="memo"
                                                value="{{ $site['memo'] }}"
                                                maxlength="2000"
                                                class="form-control form-control-sm"
                                                placeholder="例: クレーンは午前中にABCセンターから出庫し、午後からブロック吊込予定"
                                            >
                                            <button type="submit" class="btn btn-sm btn-outline-primary flex-shrink-0">
                                                保存
                                            </button>
                                        </div>
                                        <div class="small mt-1 js-memo-status" aria-live="polite"></div>
                                    </form>
                                </div>
                            @elseif ($site['memo'] !== '')
                                <div class="dd-memo-box mt-2">
                                    <div class="small fw-bold text-primary-emphasis mb-1">
                                        💬 補完メモ
                                        @if (!empty($site['memo_updated_by']))
                                            <span class="fw-normal text-muted ms-1">（{{ $site['memo_updated_by'] }} / {{ $site['memo_updated_at'] }}）</span>
                                        @endif
                                    </div>
                                    <div class="small text-dark">{{ $site['memo'] }}</div>
                                </div>
                            @endif
                        </article>
                    @endforeach
                </div>
            @endif

            {{-- 機械留置のみ（人員配置・当日の作業日報なし）の現場 --}}
            @if ($parkedSites !== [])
                <details class="dd-side-card dd-parked-details shadow-sm">
                    <summary class="dd-side-card-header d-flex justify-content-between align-items-center">
                        <span>⏸️ 重機・車両の現場留置のみ（人員配置・作業日報なし：{{ count($parkedSites) }}現場）</span>
                        <span class="small fw-normal text-primary">展開 ▾</span>
                    </summary>
                    <div class="p-3 d-flex flex-column gap-3">
                        <div class="small text-muted">
                            機械予定表で重機・車両が配置されていますが、対象日の社員配置および作業日報が無い現場です（補完メモを入力すると稼働現場へ移動します）。
                        </div>
                        @foreach ($parkedSites as $ps)
                            <div class="border rounded p-2 bg-light">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                    <strong class="small text-dark">{{ $ps['workplace_name'] }}</strong>
                                    <span class="small text-muted">機械 {{ $ps['machine_total'] }}台留置</span>
                                </div>
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    @foreach ($ps['equipments'] as $eq)
                                        <span class="dd-chip {{ !empty($eq['is_crane']) ? 'dd-chip-crane' : 'dd-chip-equip' }}">
                                            {{ !empty($eq['is_crane']) ? '🏗️' : '🚜' }} {{ $eq['name'] }}
                                        </span>
                                    @endforeach
                                    @foreach ($ps['vehicles'] as $vh)
                                        <span class="dd-chip dd-chip-vehicle">🚚 {{ $vh['name'] }}</span>
                                    @endforeach
                                </div>
                                @if ($canManageDashboard)
                                    <form method="POST" action="{{ route('top.daily.dashboard.memo') }}" class="d-flex gap-2">
                                        @csrf
                                        <input type="hidden" name="work_date" value="{{ $workDate }}">
                                        <input type="hidden" name="workplace_id" value="{{ $ps['workplace_id'] }}">
                                        <input type="text" name="memo" class="form-control form-control-sm" placeholder="稼働している場合は補完メモを入力して保存">
                                        <button type="submit" class="btn btn-sm btn-outline-primary flex-shrink-0">保存</button>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif

            {{-- 配置未紐付けの直近日報（拾い漏れ防止） --}}
            @if ($dashboard['unmatched_reports'] !== [])
                <div class="dd-side-card shadow-sm">
                    <div class="dd-side-card-header d-flex justify-content-between align-items-center">
                        <span>📋 その他の直近日報（現場マスタ未一致 {{ count($dashboard['unmatched_reports']) }}件）</span>
                        <a href="{{ route('board.index') }}" class="small fw-normal text-decoration-none">掲示板一覧へ</a>
                    </div>
                    <div class="list-group list-group-flush">
                        @foreach ($dashboard['unmatched_reports'] as $rep)
                            <a href="{{ route('board.show', ['thread' => $rep['thread_id']]) }}"
                               class="list-group-item list-group-item-action py-2 px-3">
                                <div class="d-flex justify-content-between align-items-center gap-2">
                                    <strong class="small text-dark">{{ $rep['title'] }}</strong>
                                    <span class="small text-muted flex-shrink-0">👤 {{ $rep['author'] }} / {{ $rep['posted_at'] }}</span>
                                </div>
                                <div class="small text-muted mt-1">{{ $rep['summary'] }}</div>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        {{-- 右：事務所予定表・休み/有給・使用不可機械 --}}
        <div class="col-12 col-xl-4 d-flex flex-column gap-3">
            {{-- 事務所予定表 --}}
            <section class="dd-side-card shadow-sm" aria-label="本日の事務所予定">
                <div class="dd-side-card-header d-flex justify-content-between align-items-center">
                    <span>📅 本日の事務所予定</span>
                    <span class="badge text-bg-light border text-secondary">{{ count($dashboard['office_schedules']) }}件</span>
                </div>
                <div class="p-3">
                    @if ($dashboard['office_schedules'] === [])
                        <div class="small text-muted">
                            対象日の事務所予定は登録されていません。
                            @if (! $dashboard['sync_enabled'] && empty($dashboard['last_synced_at']))
                                <div class="mt-1">※ 旧イントラ自動同期を実行すると、事務所予定表が自動反映されます。</div>
                            @endif
                        </div>
                    @else
                        <div class="d-flex flex-column gap-2">
                            @foreach ($dashboard['office_schedules'] as $sch)
                                <div class="border-bottom pb-2">
                                    <div class="d-flex align-items-start gap-2">
                                        <span class="dd-schedule-time">{{ $sch['start_time'] ?: '終日' }}</span>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold small text-dark" style="white-space: pre-line;">{{ $sch['title'] }}</div>
                                            <div class="small text-muted d-flex flex-wrap gap-2 mt-1">
                                                @if (!empty($sch['location']))
                                                    <span>📍 {{ $sch['location'] }}</span>
                                                @endif
                                                @if (!empty($sch['assignee']))
                                                    <span>👤 {{ $sch['assignee'] }}</span>
                                                @endif
                                            </div>
                                            @if (!empty($sch['note']))
                                                <div class="small text-secondary mt-1">{{ $sch['note'] }}</div>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            {{-- 休み・有給 --}}
            <section class="dd-side-card shadow-sm" aria-label="休み・有給の社員">
                <div class="dd-side-card-header d-flex justify-content-between align-items-center">
                    <span>🗓️ 休み・有給（社員）</span>
                    <span class="badge text-bg-light border text-secondary">{{ count($dashboard['absences']) }}名</span>
                </div>
                <div class="p-3">
                    @if ($dashboard['absences'] === [])
                        <div class="small text-muted">対象日の欠勤・承認済み有給はありません。</div>
                    @else
                        <div class="d-flex flex-column gap-2">
                            @foreach ($dashboard['absences'] as $ab)
                                <div class="d-flex justify-content-between align-items-center gap-2 border-bottom pb-2">
                                    <div>
                                        <div class="small fw-semibold text-dark">{{ $ab['staff_name'] }}</div>
                                        @if (!empty($ab['detail']))
                                            <div class="small text-muted">{{ $ab['detail'] }}</div>
                                        @endif
                                    </div>
                                    <span class="badge {{ $ab['badge_class'] }}">{{ $ab['type_label'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            {{-- 使用不可の車両・重機 --}}
            <section class="dd-side-card shadow-sm" aria-label="使用不可の車両・重機">
                <div class="dd-side-card-header d-flex justify-content-between align-items-center">
                    <span>🔧 使用不可の車両・重機</span>
                    <span class="badge text-bg-light border text-secondary">{{ count($dashboard['unavailable_machines']) }}台</span>
                </div>
                <div class="p-3">
                    @if ($dashboard['unavailable_machines'] === [])
                        <div class="small text-muted">車検・点検・修理等で使用不可の機械はありません。</div>
                    @else
                        <div class="d-flex flex-column gap-2">
                            @foreach ($dashboard['unavailable_machines'] as $um)
                                <div class="border-bottom pb-2">
                                    <div class="d-flex justify-content-between align-items-center gap-2">
                                        <strong class="small text-dark">{{ $um['vehicle_name'] }}</strong>
                                        <span class="badge text-bg-danger">{{ $um['reason_label'] }}</span>
                                    </div>
                                    <div class="small text-muted mt-1">
                                        期間: {{ $um['start_date'] }} 〜 {{ $um['end_date'] }}
                                    </div>
                                    @if (!empty($um['note']))
                                        <div class="small text-secondary mt-1">{{ $um['note'] }}</div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>
</div>

{{-- 内訳モーダル①: 稼働現場数 --}}
<div class="modal fade" id="ddKpiModalSites" tabindex="-1" aria-labelledby="ddKpiModalSitesLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="ddKpiModalSitesLabel">
                    稼働現場の内訳（{{ $kpis['active_sites'] }}現場） - {{ $dashboard['work_date_label'] }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
            </div>
            <div class="modal-body">
                @if ($dashboard['sites'] === [])
                    <div class="text-muted small">対象日の稼働現場はありません。</div>
                @else
                    <div class="list-group mb-3">
                        @foreach ($dashboard['sites'] as $site)
                            <a href="#site-card-{{ $site['workplace_id'] }}"
                               class="list-group-item list-group-item-action js-dd-jump-link">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <strong class="text-dark">{{ $site['workplace_name'] }}</strong>
                                        @if (!empty($site['is_report_only']))
                                            <span class="badge bg-primary-subtle text-primary-emphasis">日報より稼働（社員配置なし）</span>
                                        @else
                                            <span class="badge text-bg-light border text-secondary">社員 {{ $site['staff_total'] }}名</span>
                                        @endif
                                        @if ($site['machine_total'] > 0)
                                            <span class="badge text-bg-light border text-secondary">機械 {{ $site['machine_total'] }}台</span>
                                        @endif
                                    </div>
                                    @if (!empty($site['source_author']))
                                        <span class="small text-muted">👤 投稿者：{{ $site['source_author'] }}</span>
                                    @endif
                                </div>
                                @if ($site['today_work'] !== '')
                                    <div class="small text-secondary mt-1">{{ $site['today_work'] }}</div>
                                @endif
                            </a>
                        @endforeach
                    </div>
                @endif

                @if ($parkedSites !== [])
                    <h6 class="fw-bold small text-secondary mt-3 mb-2">
                        ⏸️ 重機・車両の現場留置のみ（{{ count($parkedSites) }}現場 ※稼働現場数には含めていません）
                    </h6>
                    <div class="list-group">
                        @foreach ($parkedSites as $ps)
                            <div class="list-group-item bg-light small">
                                <div class="d-flex justify-content-between align-items-center">
                                    <strong>{{ $ps['workplace_name'] }}</strong>
                                    <span class="text-muted">留置機械 {{ $ps['machine_total'] }}台 / 社員配置・日報なし</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

{{-- 内訳モーダル②: 出動人員 --}}
<div class="modal fade" id="ddKpiModalStaff" tabindex="-1" aria-labelledby="ddKpiModalStaffLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="ddKpiModalStaffLabel">
                    出動人員の内訳（計 {{ $kpis['total_staff'] }}名） - {{ $dashboard['work_date_label'] }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="dd-chip dd-chip-tech">技術者: {{ $kpis['technicians'] }}名</span>
                    <span class="dd-chip dd-chip-op">OP: {{ $kpis['operators'] }}名</span>
                    <span class="dd-chip dd-chip-worker">作業員: {{ $kpis['workers'] }}名</span>
                    @if ($kpis['soumu'] > 0)
                        <span class="dd-chip dd-chip-soumu">総務部: {{ $kpis['soumu'] }}名</span>
                    @endif
                </div>

                @if ($kpis['total_staff'] === 0 && $dashboard['sites'] === [])
                    <div class="text-muted small">対象日に配置されている社員はいません。</div>
                @else
                    <div class="list-group">
                        @foreach ($dashboard['sites'] as $site)
                            <div class="list-group-item">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <strong class="text-dark">{{ $site['workplace_name'] }}</strong>
                                    <span class="small text-muted">{{ $site['staff_total'] }}名</span>
                                </div>
                                @if ($site['staff_total'] === 0)
                                    <div class="small text-primary-emphasis">
                                        社員配置なし（日報より稼働確認：協力会社作業または配置未入力）
                                    </div>
                                @else
                                    <div class="d-flex flex-wrap gap-1">
                                        @foreach ($site['technicians'] as $st)
                                            <span class="dd-chip dd-chip-tech">技術: {{ $st['name'] }}</span>
                                        @endforeach
                                        @foreach ($site['operators'] as $st)
                                            <span class="dd-chip dd-chip-op">OP: {{ $st['name'] }}</span>
                                        @endforeach
                                        @foreach ($site['workers'] as $st)
                                            <span class="dd-chip dd-chip-worker">{{ $st['name'] }}</span>
                                        @endforeach
                                        @foreach ($site['soumu'] as $st)
                                            <span class="dd-chip dd-chip-soumu">総務: {{ $st['name'] }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

{{-- 内訳モーダル③: 重機・車両稼働 --}}
<div class="modal fade" id="ddKpiModalMachines" tabindex="-1" aria-labelledby="ddKpiModalMachinesLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="ddKpiModalMachinesLabel">
                    重機・車両の内訳（稼働 {{ $kpis['equipments'] }}重機 / {{ $kpis['vehicles'] }}車両） - {{ $dashboard['work_date_label'] }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
            </div>
            <div class="modal-body">
                <h6 class="fw-bold small text-dark mb-2">🏗️ 稼働現場のクレーン・重機（{{ count($dashboard['crane_movements']) }}台）</h6>
                @if ($dashboard['crane_movements'] === [])
                    <div class="text-muted small mb-3">稼働現場に配置されているクレーン・重機はありません。</div>
                @else
                    <div class="list-group mb-3">
                        @foreach ($dashboard['crane_movements'] as $mv)
                            <div class="list-group-item small">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div>
                                        @if ($mv['is_crane'])
                                            <span class="badge text-bg-warning text-dark me-1">クレーン</span>
                                        @else
                                            <span class="badge text-bg-secondary me-1">重機</span>
                                        @endif
                                        <strong>{{ $mv['machine_name'] }}</strong>
                                        <span class="text-muted mx-1">→</span>
                                        <strong class="text-primary">{{ $mv['workplace_name'] }}</strong>
                                        @if ($mv['operators'] !== [])
                                            <span class="text-muted ms-1">（担当: {{ implode('・', $mv['operators']) }}）</span>
                                        @endif
                                    </div>
                                    @if (!empty($mv['source_author']))
                                        <span class="text-muted">投稿：{{ $mv['source_author'] }}</span>
                                    @endif
                                </div>
                                @if ($mv['purpose'] !== '')
                                    <div class="text-secondary mt-1">{{ $mv['purpose'] }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif

                <h6 class="fw-bold small text-dark mb-2">🚚 稼働現場の車両（{{ $kpis['vehicles'] }}台）</h6>
                @php
                    $activeVehicles = [];
                    foreach ($dashboard['sites'] as $site) {
                        foreach ($site['vehicles'] as $vh) {
                            $activeVehicles[] = ['name' => $vh['name'], 'workplace' => $site['workplace_name']];
                        }
                    }
                @endphp
                @if ($activeVehicles === [])
                    <div class="text-muted small mb-3">稼働現場に配置されている車両はありません。</div>
                @else
                    <div class="list-group mb-3">
                        @foreach ($activeVehicles as $av)
                            <div class="list-group-item small d-flex justify-content-between align-items-center">
                                <strong>🚚 {{ $av['name'] }}</strong>
                                <span class="text-primary fw-semibold">{{ $av['workplace'] }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($parkedSites !== [])
                    <h6 class="fw-bold small text-secondary mt-3 mb-2">
                        ⏸️ 休工・未稼働現場の留置機械（重機 {{ $kpis['parked_equipments'] ?? 0 }}台 / 車両 {{ $kpis['parked_vehicles'] ?? 0 }}台）
                    </h6>
                    <div class="list-group">
                        @foreach ($parkedSites as $ps)
                            @foreach ($ps['equipments'] as $eq)
                                <div class="list-group-item bg-light small d-flex justify-content-between align-items-center">
                                    <span>{{ !empty($eq['is_crane']) ? '🏗️' : '🚜' }} {{ $eq['name'] }}</span>
                                    <span class="text-muted">{{ $ps['workplace_name'] }}（留置）</span>
                                </div>
                            @endforeach
                            @foreach ($ps['vehicles'] as $vh)
                                <div class="list-group-item bg-light small d-flex justify-content-between align-items-center">
                                    <span>🚚 {{ $vh['name'] }}</span>
                                    <span class="text-muted">{{ $ps['workplace_name'] }}（留置）</span>
                                </div>
                            @endforeach
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

{{-- 内訳モーダル④: 事務所予定・休み・使用不可機械 --}}
<div class="modal fade" id="ddKpiModalSchedules" tabindex="-1" aria-labelledby="ddKpiModalSchedulesLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="ddKpiModalSchedulesLabel">
                    事務所予定・休み・使用不可機械の内訳 - {{ $dashboard['work_date_label'] }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
            </div>
            <div class="modal-body">
                <h6 class="fw-bold small text-dark mb-2">📅 本日の事務所予定（{{ count($dashboard['office_schedules']) }}件）</h6>
                @if ($dashboard['office_schedules'] === [])
                    <div class="text-muted small mb-3">登録されている予定はありません。</div>
                @else
                    <div class="list-group mb-3">
                        @foreach ($dashboard['office_schedules'] as $sch)
                            <div class="list-group-item small">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div>
                                        <span class="dd-schedule-time me-2">{{ $sch['start_time'] ?: '終日' }}</span>
                                        <strong>{{ $sch['title'] }}</strong>
                                    </div>
                                    @if (!empty($sch['assignee']))
                                        <span class="text-muted">👤 {{ $sch['assignee'] }}</span>
                                    @endif
                                </div>
                                @if (!empty($sch['location']) || !empty($sch['note']))
                                    <div class="text-muted mt-1">
                                        @if (!empty($sch['location'])) 📍 {{ $sch['location'] }} @endif
                                        @if (!empty($sch['note'])) / {{ $sch['note'] }} @endif
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif

                <h6 class="fw-bold small text-dark mb-2">🗓️ 休み・有給の社員（{{ count($dashboard['absences']) }}名）</h6>
                @if ($dashboard['absences'] === [])
                    <div class="text-muted small mb-3">対象日の欠勤・承認済み有給はありません。</div>
                @else
                    <div class="list-group mb-3">
                        @foreach ($dashboard['absences'] as $ab)
                            <div class="list-group-item small d-flex justify-content-between align-items-center">
                                <div>
                                    <strong>{{ $ab['staff_name'] }}</strong>
                                    @if (!empty($ab['detail']))
                                        <span class="text-muted ms-2">（{{ $ab['detail'] }}）</span>
                                    @endif
                                </div>
                                <span class="badge {{ $ab['badge_class'] }}">{{ $ab['type_label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif

                <h6 class="fw-bold small text-dark mb-2">🔧 使用不可の車両・重機（{{ count($dashboard['unavailable_machines']) }}台）</h6>
                @if ($dashboard['unavailable_machines'] === [])
                    <div class="text-muted small">車検・点検・修理等で使用不可の機械はありません。</div>
                @else
                    <div class="list-group">
                        @foreach ($dashboard['unavailable_machines'] as $um)
                            <div class="list-group-item small d-flex justify-content-between align-items-center">
                                <div>
                                    <strong>{{ $um['vehicle_name'] }}</strong>
                                    <span class="text-muted ms-2">{{ $um['start_date'] }} 〜 {{ $um['end_date'] }}</span>
                                    @if (!empty($um['note']))
                                        <div class="text-secondary">{{ $um['note'] }}</div>
                                    @endif
                                </div>
                                <span class="badge text-bg-danger">{{ $um['reason_label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    // モーダル内の現場リンク押下時にモーダルを閉じてスクロールする
    document.querySelectorAll('.js-dd-jump-link').forEach(function (link) {
        link.addEventListener('click', function (event) {
            var href = link.getAttribute('href') || '';
            var target = href.startsWith('#') ? document.querySelector(href) : null;
            var modalEl = link.closest('.modal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                var instance = bootstrap.Modal.getInstance(modalEl);
                if (instance) {
                    event.preventDefault();
                    modalEl.addEventListener('hidden.bs.modal', function onHidden() {
                        modalEl.removeEventListener('hidden.bs.modal', onHidden);
                        if (target) {
                            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                    });
                    instance.hide();
                }
            }
        });
    });

    // 現場カードフィルター
    var filterButtons = document.querySelectorAll('[data-site-filter]');
    var siteCards = document.querySelectorAll('[data-site-card]');
    filterButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var mode = btn.getAttribute('data-site-filter');
            filterButtons.forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');
            siteCards.forEach(function (card) {
                var show = true;
                if (mode === 'heavy') {
                    show = card.getAttribute('data-has-heavy') === '1';
                } else if (mode === 'alert') {
                    show = card.getAttribute('data-has-alert') === '1';
                }
                card.classList.toggle('d-none', !show);
            });
        });
    });

    @if ($canManageDashboard)
    // 補完メモの非同期保存
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
    document.querySelectorAll('.js-dd-memo-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var statusEl = form.querySelector('.js-memo-status');
            var metaEl = form.querySelector('.js-memo-meta');
            var submitBtn = form.querySelector('button[type="submit"]');
            var formData = new FormData(form);

            if (submitBtn) submitBtn.disabled = true;
            if (statusEl) {
                statusEl.className = 'small mt-1 text-muted js-memo-status';
                statusEl.textContent = '保存中...';
            }

            fetch(form.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            })
            .then(function (res) { return res.json().then(function (data) { return { ok: res.ok, data: data }; }); })
            .then(function (result) {
                if (!result.ok || !result.data.ok) {
                    throw new Error((result.data && result.data.message) || '保存に失敗しました。');
                }
                if (statusEl) {
                    statusEl.className = 'small mt-1 text-success fw-semibold js-memo-status';
                    statusEl.textContent = '✓ ' + (result.data.message || '保存しました。');
                }
                if (metaEl) {
                    metaEl.textContent = result.data.updated_by_name
                        ? '更新: ' + result.data.updated_by_name + '（' + (result.data.updated_at || '') + '）'
                        : '';
                }
            })
            .catch(function (err) {
                if (statusEl) {
                    statusEl.className = 'small mt-1 text-danger js-memo-status';
                    statusEl.textContent = err.message || '保存に失敗しました。';
                }
            })
            .finally(function () {
                if (submitBtn) submitBtn.disabled = false;
            });
        });
    });
    @endif
});
</script>
@endpush
