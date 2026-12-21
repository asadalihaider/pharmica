<?php

namespace App\Modules\Support\Console;

use App\Modules\Support\StaffAccounts;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Disables a Netrex staff account (PRM-4, Q-187); its open support sessions end at their next
 * request. An operator command run as the owner role.
 */
final class DisableStaff extends Command
{
    use RunsAsStaff;

    protected $signature = 'staff:disable
        {--email= : The staff member\'s email}
        {--staff= : Email of the super admin running this (Q-197)}';

    protected $description = 'Disable a Netrex staff account as the owner role';

    public function handle(StaffAccounts $staff): int
    {
        return $this->asStaff('staff_disable', null, fn (): int => $this->disable($staff), superAdmin: true);
    }

    private function disable(StaffAccounts $staff): int
    {
        try {
            $staff->disable((string) $this->option('email'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Staff account disabled.');

        return self::SUCCESS;
    }
}
