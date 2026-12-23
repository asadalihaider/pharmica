<?php

namespace App\Http\Middleware;

use App\Modules\Tenancy\TenantHosts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the Livewire update route, which both panels share: the Netrex panel's context on its own
 * host, otherwise the store's tenant transaction (TEN-2, PRM-4).
 */
final class WebContext
{
    public function __construct(
        private readonly TenantWebContext $store,
        private readonly NetrexContext $netrex,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $request->getHost() === TenantHosts::netrexHost()
            ? $this->netrex->handle($request, $next)
            : $this->store->handle($request, $next);
    }
}
