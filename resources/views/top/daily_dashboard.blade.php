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
    }
    .dd-kpi-label {
        font-size: 0.78rem;
        font-weight: 600;
        color: #64748b;
        letter-spacing: 0.02em;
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
</style>
@endpush

@section('content')
@php
    $kpis = $dashboard['kpis'];
    $workDate = $dashboard['work_date'];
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

    {{-- KPI サマリー 4カード --}}
    <div class="row g-3">
        <div class="col-6 col-xl-3">
            <div class="dd-kpi-card shadow-sm">
                <div class="dd-kpi-label">稼働現場数</div>
                <div class="dd-kpi-value mt-1">{{ $kpis['active_sites'] }} <span class="fs-6 fw-normal text-muted">現場</span></div>
                <div class="dd-kpi-sub">
                    @if ($kpis['alert_sites'] > 0)
                        <span class="text-warning-emphasis fw-semibold">⚠ 注意・特記あり {{ $kpis['alert_sites'] }}件</span>
                    @else
                        大きな特記・注意なし
                    @endif
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="dd-kpi-card shadow-sm">
                <div class="dd-kpi-label">出動人員</div>
                <div class="dd-kpi-value mt-1">{{ $kpis['total_staff'] }} <span class="fs-6 fw-normal text-muted">名</span></div>
                <div class="dd-kpi-sub">
                    技術 {{ $kpis['technicians'] }} / OP {{ $kpis['operators'] }} / 作業員 {{ $kpis['workers'] }}
                    @if ($kpis['soumu'] > 0)
                        / 総務 {{ $kpis['soumu'] }}
                    @endif
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="dd-kpi-card shadow-sm">
                <div class="dd-kpi-label">重機・車両稼働</div>
                <div class="dd-kpi-value mt-1">
                    {{ $kpis['equipments'] }} <span class="fs-6 fw-normal text-muted">重機</span>
                    <span class="fs-5 text-muted fw-normal">/ {{ $kpis['vehicles'] }} 車両</span>
                </div>
                <div class="dd-kpi-sub">
                    @if ($kpis['cranes'] > 0)
                        <span class="text-warning-emphasis fw-semibold">🏗️ クレーン系 {{ $kpis['cranes'] }}台稼働</span>
                    @else
                        クレーン系配置なし
                    @endif
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="dd-kpi-card shadow-sm">
                <div class="dd-kpi-label">事務所予定・休み</div>
                <div class="dd-kpi-value mt-1">{{ $kpis['office_schedules'] }} <span class="fs-6 fw-normal text-muted">件</span></div>
                <div class="dd-kpi-sub">
                    休み・有給 {{ $kpis['absences'] }}名 / 使用不可機械 {{ $kpis['unavailable_machines'] }}台
                </div>
            </div>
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
                対象日（{{ $dashboard['work_date_label'] }}）に配置されている重機・クレーンはありません。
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
                    <div class="fw-semibold mb-1">対象日（{{ $dashboard['work_date_label'] }}）の配置データがありません。</div>
                    <div class="small mb-3">配置一覧から現場配置を登録すると、ここに各現場の人員・重機・日報サマリーが表示されます。</div>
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

            {{-- 配置未紐付けの直近日報（拾い漏れ防止） --}}
            @if ($dashboard['unmatched_reports'] !== [])
                <div class="dd-side-card shadow-sm">
                    <div class="dd-side-card-header d-flex justify-content-between align-items-center">
                        <span>📋 その他の直近日報（配置未紐付け {{ count($dashboard['unmatched_reports']) }}件）</span>
                        <a href="{{ route('board.index') }}" class="small fw-normal text-decoration-none">掲示板一覧へ</a>
                    </div>
                    <div class="list-group list-group-flush">
                        @foreach ($dashboard['unmatched_reports'] as $rep)
                            <a href="{{ route('board.show', ['thread' => $rep['thread_id']]) }}"
                               class="list-group-item list-group-item-action py-2 px-3">
                                <div class="d-flex justify-content-between align-items-center gap-2">
                                    <strong class="small text-dark">{{ $rep['title'] }}</strong>
                                    <span class="small text-muted flex-shrink-0">{{ $rep['author'] }} / {{ $rep['posted_at'] }}</span>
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
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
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
