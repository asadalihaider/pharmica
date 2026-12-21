<?php

namespace App\Modules\Users\Console;

use App\Modules\Users\CashierPins;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sets a user's PIN for unlocking the POS (SYN-7, Q-079) until the back office has a screen. The
 * PIN comes from --pin or, without it, is asked for without echo. It is never printed.
 */
final class SetCashierPin extends Command
{
    use RunsAsStaff;

    protected $signature = 'users:set-pin
        {tenant : Tenant ID}
        {email : Email of the user in that tenant}
        {--pin= : The PIN, 4 to 6 digits (asked for when not given)}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = "Set a user's POS unlock PIN (4 to 6 digits, stored as Argon2id)";

    public function handle(CashierPins $pins): int
    {
        $tenant = $this->argument('tenant');
        $tenantId = is_string($tenant) ? filter_var($tenant, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        if ($tenantId === false) {
            $this->error('The tenant must be a positive ID.');

            return self::FAILURE;
        }

        return $this->asStaff('set_pin', $tenantId, function () use ($pins, $tenantId): int {
            $pin = $this->option('pin') ?? $this->secret('PIN (4 to 6 digits)');

            try {
                $pins->set($tenantId, (string) $this->argument('email'), (string) $pin);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info('PIN set.');

            return self::SUCCESS;
        });
    }
}
