<?php

namespace App\Http\Middleware;

use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantHosts;
use App\Modules\Tenancy\TenantTransaction;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back office on {slug}.<product domain>: the whole request runs in one tenant
 * transaction for the subdomain's tenant (TEN-2, TEN-4). The user's role is set
 * once the session user is known (TenantTransaction::bindUser). Must run after StartSession.
 */
final class TenantWebContext
{
    public function __construct(
        private readonly TenantHosts $hosts,
        private readonly TenantTransaction $transaction,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->hosts->tenantIdForHost($request->getHost());

        abort_if($tenantId === null, 404);

        try {
            $response = $this->transaction->run(
                new TenantContext(tenantId: $tenantId, role: ''),
                function () use ($request, $next): Response {
                    if ($user = Auth::guard()->user()) {
                        if ($user instanceof User && $user->isDisabled()) {
                            // A disabled user's open session ends at its next request (Q-119), before
                            // their role is bound; the panel then sends the request to the login page.
                            Auth::guard()->logout();
                            $request->session()->invalidate();
                            $request->session()->regenerateToken();
                        } else {
                            $this->transaction->bindUser($user);
                        }
                    }

                    return $next($request);
                },
                commitWhen: fn (Response $response): bool => $response->getStatusCode() < 400
                    && ($response->exception ?? null) === null,
            );
        } catch (TenantMismatch $e) {
            Auth::guard()->logout();

            throw $e;
        }

        if (($response->exception ?? null) instanceof TenantMismatch) {
            Auth::guard()->logout();
        }

        return $response;
    }
}
