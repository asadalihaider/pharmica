<?php

namespace App\Modules\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** The application wall (TEN-1): every query is limited to the current tenant, and to nothing without one. */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantTransaction::class)->current();

        if ($context === null) {
            $builder->whereRaw('false');

            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $context->tenantId);
    }
}
