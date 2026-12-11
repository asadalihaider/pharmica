<?php

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * For queued jobs that act for a tenant. The tenant context is captured from the
 * dispatching request or job when the job is dispatched, travels with the job, and
 * the job then runs in its own tenant transaction (TEN-2). A job dispatched without
 * context fails closed when it runs.
 */
trait TenantJob
{
    use InteractsWithQueue, Queueable, SerializesModels;

    /** @var array<string, int|string|null>|null */
    public ?array $tenantContext = null;

    public static function dispatch(mixed ...$arguments): PendingDispatch
    {
        $job = new static(...$arguments);
        $job->tenantContext = app(TenantTransaction::class)->current()?->toArray();

        return new PendingDispatch($job);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RunInTenantContext];
    }
}
