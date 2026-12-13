<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\StoreProvisioning;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sets a store's paid-through date, which ends its licence leases (SYN-4; Q-078, Q-110). An
 * operator command run as the owner role: a store cannot extend its own lease.
 */
final class SetPaidThrough extends Command
{
    protected $signature = 'tenants:paid-through
        {slug : The store\'s slug}
        {date : Paid through this date, YYYY-MM-DD (Asia/Karachi)}';

    protected $description = "Set a store's paid-through date (licence lease end) as the owner role";

    public function handle(StoreProvisioning $stores): int
    {
        $slug = (string) $this->argument('slug');
        $date = (string) $this->argument('date');

        try {
            $stores->setPaidThrough($slug, $date);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Store {$slug} is paid through {$date}.");

        return self::SUCCESS;
    }
}
