<?php

namespace App\Modules\Support\Console;

use App\Modules\Support\Exceptions\OperatorRefused;
use App\Modules\Support\OperatorStaff;

/**
 * For operator commands with a `--staff=<email>` option (Q-193, Q-197): runs the command's work
 * as that Netrex staff member, so every audit event it writes names them and the server login.
 */
trait RunsAsStaff
{
    /**
     * @param  string  $command  the audit name, as in `netrex.<command>`
     * @param  int|null  $tenantId  the store changed, when known: a refusal is logged in its trail
     * @param  callable(): int  $work
     */
    protected function asStaff(string $command, ?int $tenantId, callable $work, bool $superAdmin = false): int
    {
        $operator = app(OperatorStaff::class);

        try {
            $operator->begin($this->option('staff'), $command, $tenantId, $superAdmin);
        } catch (OperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        try {
            return $work();
        } finally {
            $operator->end();
        }
    }
}
