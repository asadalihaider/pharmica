<?php

namespace App\Http\Middleware;

use App\Modules\Sync\ServerMeta;
use App\Modules\Tenancy\DeviceTokens;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Device requests: the bearer token names the tenant, the request runs in one tenant
 * transaction with role "device", and the device, legal entity and branch come from
 * the token row (TEN-2, TEN-3, Q-030). Every failure gets the same 401.
 */
final class DeviceContext
{
    public function __construct(
        private readonly DeviceTokens $tokens,
        private readonly TenantTransaction $transaction,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $tenantId = $this->tokens->tenantIdOf($token);

        if ($tenantId === null) {
            return $this->unauthenticated();
        }

        return $this->transaction->run(
            new TenantContext(tenantId: $tenantId, role: 'device'),
            function () use ($request, $next, $token): Response {
                $row = $this->tokens->findActive($token);

                if ($row === null) {
                    return $this->unauthenticated();
                }

                $this->transaction->bindDevice($row->device_id, $row->install_epoch, $row->legal_entity_id, $row->branch_id);

                return $next($request);
            },
            commitWhen: fn (Response $response): bool => $response->getStatusCode() < 400
                && ($response->exception ?? null) === null,
        );
    }

    private function unauthenticated(): JsonResponse
    {
        // A sync-api.yaml Error: every device response carries the server epoch and time.
        return new JsonResponse(ServerMeta::toArray() + ['error' => 'unauthenticated', 'message' => 'Unauthenticated.'], 401);
    }
}
