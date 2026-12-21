<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\StoreProvisioning;
use App\Modules\Audit\Audit;
use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Creates a store: the tenant, one legal entity, one branch and the first owner (TEN-3, TEN-4;
 * Q-028, Q-109). An operator command run as the owner role. The owner's password comes from
 * --password or, without it, is asked for without echo. It is never printed.
 */
final class CreateTenant extends Command
{
    use RunsAsStaff;

    protected $signature = 'tenants:create
        {slug : Subdomain of the back office, 3 to 30 of a-z, 0-9 and -}
        {branch-code : Code of the first branch, as on receipts (e.g. B1)}
        {owner-email : Email of the first owner}
        {--password= : The owner\'s password (asked for when not given)}
        {--name= : The store\'s name as the counters show it (the slug when not given)}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Create a store (tenant, legal entity, branch and first owner) as the owner role';

    public function handle(StoreProvisioning $stores, Audit $audit): int
    {
        $slug = (string) $this->argument('slug');

        if (! StoreProvisioning::validSlug($slug)) {
            $this->error('The slug must be 3 to 30 characters: lower-case letters, digits and hyphens.');

            return self::FAILURE;
        }

        return $this->asStaff('tenant_create', null, fn (): int => $this->create($stores, $audit, $slug));
    }

    private function create(StoreProvisioning $stores, Audit $audit, string $slug): int
    {
        $password = $this->option('password') ?? $this->secret("Password for the owner of {$slug}");

        try {
            $name = $this->option('name');
            $tenantId = $stores->createTenant($slug, (string) $this->argument('branch-code'), (string) $this->argument('owner-email'), (string) $password, is_string($name) ? $name : null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $audit->outside('netrex.tenant_create', 'tenant', $tenantId, after: ['slug' => $slug, 'branch_code' => (string) $this->argument('branch-code'), 'owner_email' => (string) $this->argument('owner-email')], context: new TenantContext(tenantId: $tenantId, role: ''));
        $this->info("Created store {$slug} (tenant {$tenantId}) with branch {$this->argument('branch-code')} and owner {$this->argument('owner-email')}.");
        $this->line('Back office: '.$slug.'.'.config('tenancy.product_domain').'/admin');

        return self::SUCCESS;
    }
}
