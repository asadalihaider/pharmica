<?php

namespace App\Modules\Support\Console;

use App\Modules\Support\StaffAccounts;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Makes a Netrex staff account (PRM-4, Q-187). An operator command run as the owner role. The
 * password comes from --password or, without it, is asked for without echo; it is never printed.
 */
final class CreateStaff extends Command
{
    use RunsAsStaff;

    protected $signature = 'staff:create
        {--email= : The staff member\'s email}
        {--name= : Their name, shown to owners}
        {--role=support : support or super_admin}
        {--password= : Their password (asked for when not given)}
        {--staff= : Email of the super admin running this; not needed for the first staff account (Q-197)}';

    protected $description = 'Create a Netrex staff account (support or super admin) as the owner role';

    public function handle(StaffAccounts $staff): int
    {
        // The first staff account bootstraps; every later one is added by a super admin.
        if (! $staff->any()) {
            return $this->create($staff);
        }

        return $this->asStaff('staff_create', null, fn (): int => $this->create($staff), superAdmin: true);
    }

    private function create(StaffAccounts $staff): int
    {
        $password = $this->option('password') ?? $this->secret('Password');

        try {
            $id = $staff->create((string) $this->option('email'), (string) $this->option('name'), (string) $this->option('role'), (string) $password);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Staff account {$id} created.");

        return self::SUCCESS;
    }
}
