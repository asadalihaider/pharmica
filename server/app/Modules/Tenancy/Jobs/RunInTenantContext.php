<?php

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Closure;

/** Job middleware: runs the job in a tenant transaction built from its dispatch context (TEN-2). */
final class RunInTenantContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $values = $job->tenantContext ?? null;

        if (! is_array($values)) {
            throw new MissingTenantContext($job::class.' was dispatched without tenant context.');
        }

        return app(TenantTransaction::class)->run(TenantContext::fromArray($values), fn () => $next($job));
    }
}
