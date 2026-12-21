@if ($unpaid)
<div role="alert" data-testid="billing-notice" style="margin-bottom: 1rem; padding: 0.75rem 1rem; border-radius: 0.5rem; background: var(--danger-50); border: 1px solid var(--danger-300); color: var(--danger-900);">
    <p>This store is unpaid: new entries are blocked. You can still view, export and sync.</p>
</div>
@else
<div role="status" data-testid="billing-notice" style="margin-bottom: 1rem; padding: 0.75rem 1rem; border-radius: 0.5rem; background: var(--warning-50); border: 1px solid var(--warning-300); color: var(--warning-900);">
    <p>Payment due: this store becomes read-only for new entries on {{ $readOnlyOn }}.</p>
</div>
@endif
