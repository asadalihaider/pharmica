<?php

namespace App\Modules\Tenancy\Exceptions;

use RuntimeException;

/** Raised when work that needs a tenant has none: it fails closed (TEN-2). */
final class MissingTenantContext extends RuntimeException {}
