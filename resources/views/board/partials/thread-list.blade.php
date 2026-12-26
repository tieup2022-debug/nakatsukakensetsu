@if ($unreadOnly)
    <p class="small text-muted mb-2">{{ $keyword !== '' ? '「'.$keyword.'」の検索結果：' : '' }}未読 {{ number_format($threads->total()) }}件</p>
@elseif ($keyword !== '')
    <p class="small text-muted mb-2">「{{ $keyword }}」の検索結果：{{ number_format($threads->total()) }}件</p>
@else
    <p class="small text-muted mb-2">全{{ number_format($threads->total()) }}件</p>
@endif

<div class="card border-0 shadow-sm overflow-hidden">
    <div class="table-responsive d-none d-md-block">
        <table class="table table-hover align-middle mb-0 board-list-table">
            <thead class="table-light">
                <tr>
                    <th>タイトル</th>
                    <th class="text-nowrap">投稿者</th>
                    <th class="text-nowrap text-end">反応</th>
                    <th class="text-nowrap">最終更新</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($threads as $thread)
                    <tr>
                        <td>
                            <a href="{{ route('board.show', ['thread' => $thread->id]) }}" class="text-decoration-none stretched-link-scope">
                                @include('board.partials.thread-title')
                            </a>
                            @if ((int) $thread->reply_count > 0)
                                <span class="badge rounded-pill text-bg-light border ms-1">返信 {{ number_format($thread->reply_count) }}</span>
                            @endif
                        </td>
                        <td class="text-nowrap">{{ $thread->author_name }}</td>
                        <td class="text-nowrap text-end small text-muted">
                            <span title="閲覧数">👁 {{ number_format($thread->view_count) }}</span>
                            <span class="ms-2" title="いいね">👍 {{ number_format($thread->like_count) }}</span>
                        </td>
                        <td class="text-nowrap small text-muted">
                            {{ \App\Support\DatetimeDisplay::formatWallClock($thread->activity_jst) }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-center text-muted py-5">該当する投稿はありません。</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="d-md-none list-group list-group-flush">
        @forelse ($threads as $thread)
            <a href="{{ route('board.show', ['thread' => $thread->id]) }}" class="list-group-item list-group-item-action py-3">
                <div class="mb-1">@include('board.partials.thread-title')</div>
                <div class="d-flex flex-wrap gap-2 small text-muted">
                    <span>{{ $thread->author_name }}</span>
                    <span>👁 {{ number_format($thread->view_count) }}</span>
                    <span>👍 {{ number_format($thread->like_count) }}</span>
                    @if ((int) $thread->reply_count > 0)
                        <span>返信 {{ number_format($thread->reply_count) }}</span>
                    @endif
                </div>
                <div class="small text-muted mt-1">{{ \App\Support\DatetimeDisplay::formatWallClock($thread->activity_jst) }}</div>
            </a>
        @empty
            <div class="list-group-item text-center text-muted py-5">該当する投稿はありません。</div>
        @endforelse
    </div>
</div>

@if ($threads->hasPages())
    <div class="mt-3 d-flex justify-content-center">
        {{ $threads->onEachSide(1)->links('pagination::bootstrap-5') }}
    </div>
@endif
