<?php

namespace App\Modules\Devices\Console;

use App\Modules\Devices\EnrolmentCodes;
use App\Modules\Devices\Exceptions\EnrolmentRefused;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;

/**
 * Prints a new one-time enrolment code for a branch (SYN-7; Q-050, Q-052). The back-office
 * screen comes later. --user must be a manager or owner of the tenant; --device binds the code
 * to an existing device of the branch, which re-enrols it with a new install epoch (Q-023).
 */
final class CreateEnrolmentCode extends Command
{
    use RunsAsStaff;

    protected $signature = 'devices:enrolment-code
        {tenant : Tenant ID}
        {branch : Branch ID the device enrols into}
        {--user= : ID of the manager or owner creating the code (required)}
        {--device= : ID of an existing device in the branch to re-enrol}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Create a one-time device enrolment code, valid for 15 minutes';

    public function handle(EnrolmentCodes $codes): int
    {
        $tenantId = self::id($this->argument('tenant'));
        $branchId = self::id($this->argument('branch'));
        $userId = self::id($this->option('user'));
        $device = $this->option('device');
        $deviceId = $device === null ? null : self::id($device);

        if ($tenantId === null || $branchId === null || $userId === null || ($device !== null && $deviceId === null)) {
            $this->error('Tenant, branch, --user and --device must be positive IDs; --user is required.');

            return self::FAILURE;
        }

        return $this->asStaff('enrolment_code', $tenantId, function () use ($codes, $tenantId, $branchId, $userId, $deviceId): int {
            try {
                $code = $codes->create($tenantId, $branchId, $userId, $deviceId);
            } catch (EnrolmentRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->line($code);
            $this->line('Single use, valid for 15 minutes.');

            return self::SUCCESS;
        });
    }

    private static function id(mixed $value): ?int
    {
        $id = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        return $id === false ? null : $id;
    }
}
