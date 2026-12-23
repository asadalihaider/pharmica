<?php

namespace App\Modules\Support\Console;

use App\Modules\Support\StaffAccounts;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Clears a Netrex staff member's authenticator-app secret after a lost phone (PRM-4, Q-254): they
 * set up a new one at their next sign-in to the panel. A super admin who lost their own runs it
 * for themself.
 */
final class ResetStaffCode extends Command
{
    use RunsAsStaff;

    protected $signature = 'staff:reset-code
        {--email= : The staff member\'s email}
        {--staff= : Email of the super admin running this (Q-254)}';

    protected $description = "Clear a Netrex staff member's authenticator app code as the owner role";

    public function handle(StaffAccounts $staff): int
    {
        return $this->asStaff('staff_reset_code', null, function () use ($staff): int {
            try {
                $staff->resetAppCode((string) $this->option('email'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info('App code reset. They set up a new one at their next sign-in.');

            return self::SUCCESS;
        }, superAdmin: true);
    }
}
