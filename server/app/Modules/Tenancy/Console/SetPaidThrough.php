<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Tenancy\StoreOperations;
use App\Modules\Tenancy\TenantHosts;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sets a store's paid-through date, which ends its licence leases (SYN-4; Q-078, Q-110). An
 * operator command run as the owner role: a store cannot extend its own lease.
 */
final class SetPaidThrough extends Command
{
    use RunsAsStaff;

    protected $signature = 'tenants:paid-through
        {slug : The store\'s slug}
        {date : Paid through this date, YYYY-MM-DD (Asia/Karachi)}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = "Set a store's paid-through date (licence lease end) as the owner role";

    public function handle(StoreOperations $stores, TenantHosts $hosts): int
    {
        $slug = (string) $this->argument('slug');
        $date = (string) $this->argument('date');
        $tenantId = $hosts->tenantIdForSlug($slug);

        return $this->asStaff('paid_through', $tenantId, function () use ($stores, $slug, $date): int {
            try {
                $stores->setPaidThrough($slug, $date);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Store {$slug} is paid through {$date}.");

            return self::SUCCESS;
        });
    }
}
