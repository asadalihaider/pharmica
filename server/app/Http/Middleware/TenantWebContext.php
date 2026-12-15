<?php

namespace App\Http\Middleware;

use App\Modules\Audit\Audit;
use App\Modules\Support\SupportSessions;
use App\Modules\Tenancy\Exceptions\TenantMismatch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantHosts;
use App\Modules\Tenancy\TenantTransaction;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back office on {slug}.<product domain>: the whole request runs in one tenant
 * transaction for the subdomain's tenant (TEN-2, TEN-4). The user's role is set
 * once the session user is known (TenantTransaction::bindUser); Netrex staff are bound under their
 * support grant (PRM-4). Must run after StartSession.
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
                            $this->signOut($request);
                        } elseif ($user instanceof User && $user->role === 'support') {
                            // Netrex staff: the grant must still be active (PRM-4, Q-187).
                            $this->enterSupport($request);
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

    private function signOut(Request $request): void
    {
        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Binds the staff member under their grant, or ends the session when the grant has ended or
     * expired, or the staff account is disabled. Each page they open is an audit event, written
     * on the audit connection so a read-only transaction does not stop it.
     */
    private function enterSupport(Request $request): void
    {
        try {
            app(SupportSessions::class)->enter(
                (int) $request->session()->get(SupportSessions::SESSION_GRANT),
                (int) $request->session()->get(SupportSessions::SESSION_STAFF),
            );
        } catch (AuthorizationException) {
            $this->signOut($request);

            return;
        }

        if ($request->isMethod('GET') && ! $request->hasHeader('X-Livewire')) {
            app(Audit::class)->outside('support.page_view', after: ['path' => $request->getPathInfo()]);
        }
    }
}
