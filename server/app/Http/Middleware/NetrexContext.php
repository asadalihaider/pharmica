<?php

namespace App\Http\Middleware;

use App\Modules\Support\Models\Staff;
use App\Modules\Tenancy\TenantHosts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Netrex panel, on netrex.<product domain> only (PRM-4, Q-254). It opens no tenant
 * transaction, so with no store named row-level security shows it no store's rows; NetrexDesk
 * opens one for the store it acts on. A disabled staff member's session ends at their next
 * request. Must run after StartSession.
 */
final class NetrexContext
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->getHost() === TenantHosts::netrexHost(), 404);

        $staff = Auth::guard('staff')->user();
        if ($staff instanceof Staff && $staff->isDisabled()) {
            Auth::guard('staff')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $next($request);
    }
}
