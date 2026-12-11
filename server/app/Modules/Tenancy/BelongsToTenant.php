<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * For models of tenant-owned tables. Queries are scoped to the current tenant, and new
 * rows take tenant, legal entity and branch from the context, overwriting anything
 * set from request data (TEN-1, TEN-3). Models list their $fillable columns without
 * the tenancy columns.
 */
trait BelongsToTenant
{
    public const TENANCY_COLUMNS = ['tenant_id', 'legal_entity_id', 'branch_id'];

    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $context = app(TenantTransaction::class)->current();

            if ($context === null || $context->legalEntityId === null || $context->branchId === null) {
                throw new MissingTenantContext('Cannot create '.$model::class.' without a tenant, legal entity and branch in context.');
            }

            $model->setAttribute('tenant_id', $context->tenantId);
            $model->setAttribute('legal_entity_id', $context->legalEntityId);
            $model->setAttribute('branch_id', $context->branchId);
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty(self::TENANCY_COLUMNS)) {
                throw new LogicException('Tenancy columns cannot change on '.$model::class.'.');
            }
        });
    }
}
