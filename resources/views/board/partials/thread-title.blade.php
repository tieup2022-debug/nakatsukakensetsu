@if ($thread->is_read)
    <span class="badge rounded-pill border bg-light text-secondary me-1">既読</span>
    <span class="text-secondary">{{ $thread->title }}</span>
@else
    <span class="badge rounded-pill border border-primary text-bg-primary me-1">未読</span>
    <span class="fw-semibold">{{ $thread->title }}</span>
@endif
