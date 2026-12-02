@php
    $dismiss = !empty($dismissOffcanvas);
@endphp
@if (! $dismiss)
    <div class="mb-4 small text-uppercase text-gray-400">メニュー</div>
@endif
<ul class="nav nav-pills flex-column gap-1">
    <li class="nav-item">
        <a href="{{ route('top.daily.dashboard') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('top.daily.dashboard*') ? 'active' : 'text-white-50' }}">
            <span class="me-2">📊</span> 今日の現場
        </a>
    </li>
    <li class="nav-item">
        {{-- data-bs-dismiss を付けない: モバイルで dismiss が先に効き href 遷移が阻害されることがある --}}
        <a href="{{ route('top.attendance') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('top.attendance') ? 'active' : 'text-white-50' }}">
            <span class="me-2">🕒</span> 勤怠
        </a>
    </li>
    <li class="nav-item">
        <a href="{{ route('top.assignment') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('top.assignment') ? 'active' : 'text-white-50' }}">
            <span class="me-2">📋</span> 配置一覧
        </a>
    </li>
    <li class="nav-item">
        <a href="{{ route('top.machine.schedule') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('top.machine.schedule') ? 'active' : 'text-white-50' }}">
            <span class="me-2">🛠️</span> 機械予定表
        </a>
    </li>
    <li class="nav-item">
        <a href="{{ route('board.index') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('board.*') ? 'active' : 'text-white-50' }}">
            <span class="me-2">📣</span> 掲示板
        </a>
    </li>
    <li class="nav-item mt-3">
        <div class="small text-uppercase text-gray-400 mb-1">設定</div>
    </li>
    <li class="nav-item">
        <a href="{{ route('top.setting') }}" class="nav-link d-flex align-items-start {{ request()->routeIs('top.setting') ? 'active' : 'text-white-50' }}">
            <span class="me-2 flex-shrink-0">⚙️</span>
            <span class="lh-sm text-start">設定<br>トップ</span>
        </a>
    </li>
    <li class="nav-item">
        <a href="{{ route('setting.attendance.manage') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('setting.attendance.*') ? 'active' : 'text-white-50' }}">
            <span class="me-2">🕒</span> 勤怠管理
        </a>
    </li>
    <li class="nav-item">
        @if (!empty($canAccessAssignmentSettings))
            <a href="{{ route('setting.assignment.manage') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('setting.assignment.*') ? 'active' : 'text-white-50' }}">
                <span class="me-2">📋</span> 配置入力
            </a>
        @endif
    </li>
    <li class="nav-item mt-2">
        <a href="{{ route('paid-leave.index') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('paid-leave.*') ? 'active' : 'text-white-50' }}">
            <span class="me-2">🗓️</span> 有給申請
        </a>
    </li>
    {{-- 感謝ポイントは準備中のため一旦非表示（再表示時はこのコメントを外す）
    <li class="nav-item">
        <a href="{{ route('gratitude-points.index') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('gratitude-points.*') ? 'active' : 'text-white-50' }}">
            <span class="me-2">💐</span> 感謝ポイント
        </a>
    </li>
    --}}
    @php
        // 現場3D: 押すと「一覧」と、年度ごとの工事が開く。工事を押すと工程表の種類（契約・計画・変更・実施・ネットワーク工程表）が開く。
        // PC用とスマホ用で2回読み込まれるので id を分ける。
        $genba3dProjects = \App\Support\Genba3dCatalog::activeProjects();
        $genba3dOpen = request()->routeIs('genba3d.*');
        $genba3dCurrent = (string) request()->route('site');
        $genba3dCurrentProject = \App\Support\Genba3dCatalog::currentProjectKey();
        $genba3dCurrentPhase = \App\Support\Genba3dCatalog::currentPhase();
        $genba3dListId = $dismiss ? 'genba3dNavMobile' : 'genba3dNavDesktop';
    @endphp
    @if (! empty($genba3dProjects))
        <li class="nav-item mt-3">
            <button
                type="button"
                class="nav-link d-flex align-items-center w-100 text-start {{ $genba3dOpen ? 'text-white' : 'text-white-50' }}"
                data-bs-toggle="collapse"
                data-bs-target="#{{ $genba3dListId }}"
                aria-expanded="{{ $genba3dOpen ? 'true' : 'false' }}"
                aria-controls="{{ $genba3dListId }}"
            >
                <span class="me-2">🏗️</span> 現場3D
                <span class="ms-auto small" aria-hidden="true">▾</span>
            </button>
            <ul id="{{ $genba3dListId }}" class="collapse {{ $genba3dOpen ? 'show' : '' }} list-unstyled ms-3 ps-2 mt-1 mb-0 border-start border-secondary border-opacity-50">
                <li class="nav-item">
                    <a href="{{ route('genba3d.index') }}" class="nav-link py-1 small {{ request()->routeIs('genba3d.index') ? 'active' : 'text-white-50' }}">
                        一覧
                    </a>
                </li>
                {{-- 年度 › 工事 › 工程表の種類（契約・計画・変更・実施・ネットワーク工程表）。開いている工事だけ広げる --}}
                @foreach (\App\Support\Genba3dCatalog::byYear($genba3dProjects) as $genba3dYearKey => $genba3dYear)
                    <li class="nav-item mt-2">
                        <div class="px-3 pt-1 pb-1 small text-white-50 fw-semibold" style="font-size:.72rem;letter-spacing:.06em">{{ $genba3dYear['label'] }}</div>
                        <ul class="list-unstyled mb-0">
                            @foreach ($genba3dYear['projects'] as $genba3dKey => $genba3dProject)
                                @php
                                    $genba3dIsCurrent = $genba3dCurrentProject === $genba3dKey;
                                    $genba3dSubId = $genba3dListId.'-'.$genba3dKey;
                                @endphp
                                <li class="nav-item">
                                    <button type="button"
                                        class="nav-link py-1 small d-flex align-items-center w-100 text-start {{ $genba3dIsCurrent ? 'text-white fw-semibold' : 'text-white-50' }}"
                                        data-bs-toggle="collapse" data-bs-target="#{{ $genba3dSubId }}"
                                        aria-expanded="{{ $genba3dIsCurrent ? 'true' : 'false' }}" aria-controls="{{ $genba3dSubId }}">
                                        {{ $genba3dProject['name'] }}
                                        <span class="ms-auto" aria-hidden="true" style="font-size:.65rem">▾</span>
                                    </button>
                                    <ul id="{{ $genba3dSubId }}" class="collapse {{ $genba3dIsCurrent ? 'show' : '' }} list-unstyled ms-3 ps-2 mb-1 border-start border-secondary border-opacity-50">
                                        @foreach (\App\Support\Genba3dCatalog::PHASES as $genba3dPhase => $genba3dPhaseLabel)
                                            @php $genba3dOn = $genba3dIsCurrent && $genba3dCurrentPhase === $genba3dPhase; @endphp
                                            <li class="nav-item">
                                                <a href="{{ \App\Support\Genba3dCatalog::phaseUrl($genba3dKey, $genba3dProject, $genba3dPhase) }}"
                                                    class="nav-link py-1 small {{ $genba3dOn ? 'active' : 'text-white-50' }}" @if ($genba3dOn) aria-current="page" @endif>{{ $genba3dPhaseLabel }}</a>
                                            </li>
                                        @endforeach
                                    </ul>
                                </li>
                            @endforeach
                        </ul>
                    </li>
                @endforeach
            </ul>
        </li>
    @endif
    <li class="nav-item mt-4 pt-3 border-top border-secondary border-opacity-25">
        <a href="{{ route('inquiry.create') }}" class="nav-link d-flex align-items-center {{ request()->routeIs('inquiry.*') ? 'active' : 'text-white-50' }}">
            <span class="me-2">✉️</span> お問い合わせ
        </a>
    </li>
</ul>
