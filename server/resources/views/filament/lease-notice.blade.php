<div role="status" data-testid="lease-notice" style="margin-bottom: 1rem; padding: 0.75rem 1rem; border-radius: 0.5rem; background: var(--warning-50); border: 1px solid var(--warning-300); color: var(--warning-900);">
    @foreach ($counters as $counter)
        <p>Counter {{ $counter['code'] }}: its licence lease ends on {{ $counter['lease_ends_at']->setTimezone('Asia/Karachi')->format('j M Y, g:i A') }}. Sync it soon (a phone hotspot works), or it stops taking new sales after its next shift close.</p>
    @endforeach
</div>
