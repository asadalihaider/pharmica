<?php

namespace App\Modules\Tenancy\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** An authenticated user does not belong to the tenant of this subdomain (TEN-4). */
final class TenantMismatch extends HttpException
{
    public function __construct()
    {
        parent::__construct(403, 'This account does not belong to this store.');
    }
}
