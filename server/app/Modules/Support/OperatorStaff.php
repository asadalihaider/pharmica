<?php

namespace App\Modules\Support;

use App\Modules\Audit\Audit;
use App\Modules\Support\Exceptions\OperatorRefused;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Netrex staff member running an operator command (PRM-4, AUD-1; Q-193, Q-197). Until the
 * super admin panel (slice 23), Netrex changes stores through artisan commands, which have no
 * signed-in user. Each command that changes a store takes `--staff=<email>`: the email is
 * self-declared, so it is checked against enabled `staff_users`, and the server login (the
 * operating-system user running the command) is recorded with it.
 *
 * begin() checks the staff member and, from then until the command ends, every audit event the
 * process writes carries `staff_user_id` and `server_login` (Audit reads them from here). A refusal
 * for a known store is itself an audit event, `netrex.<command>` with reason `unknown_staff`,
 * `disabled_staff` or `not_super_admin`, and keeps the email given. Commands that change no store
 * (catalog:import, staff:create, staff:disable) have no tenant trail: they are logged to the
 * application log instead.
 *
 * beginPanel() does the same for an action in the Netrex panel (slice 23), where the staff member
 * has signed in: the row is read again for each action, and there is no server login.
 */
final class OperatorStaff
{
    private ?int $staffUserId = null;

    private ?string $serverLogin = null;

    /** The operating-system user running this process. */
    public static function serverLogin(): string
    {
        $user = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;

        return is_array($user) ? (string) $user['name'] : get_current_user();
    }

    /**
     * Checks the staff member and starts recording them on audit events.
     *
     * @param  int|null  $tenantId  the store the command changes, when it is known; a refusal is logged in its trail
     * @return int the staff user's ID
     *
     * @throws OperatorRefused
     */
    public function begin(?string $email, string $command, ?int $tenantId = null, bool $superAdmin = false): int
    {
        $this->serverLogin = self::serverLogin();
        $this->staffUserId = null;
        $email = strtolower(trim((string) $email));

        $staff = $email === '' ? null : DB::selectOne('select id, role, disabled_at from staff_users where email = ?', [$email]);
        $reason = self::reasonToRefuse($staff, $superAdmin);

        if ($reason !== null) {
            $this->refuse($reason, $email, $command, $tenantId);
        }

        $this->staffUserId = (int) $staff->id;
        if ($tenantId === null) {
            Log::info("Operator command {$command}", ['staff_user_id' => $this->staffUserId, 'staff' => $email, 'server_login' => $this->serverLogin]);
        }

        return $this->staffUserId;
    }

    /**
     * Checks the signed-in staff member for one panel action and starts recording them.
     *
     * @throws OperatorRefused
     */
    public function beginPanel(int $staffUserId, string $command, ?int $tenantId = null, bool $superAdmin = false): void
    {
        $this->end();

        $staff = DB::selectOne('select email, role, disabled_at from staff_users where id = ?', [$staffUserId]);
        $reason = self::reasonToRefuse($staff, $superAdmin);
        if ($reason !== null) {
            $this->refuse($reason, (string) $staff?->email, $command, $tenantId, $staff === null ? null : $staffUserId);
        }

        $this->staffUserId = $staffUserId;
    }

    private static function reasonToRefuse(?object $staff, bool $superAdmin): ?string
    {
        return match (true) {
            $staff === null => 'unknown_staff',
            $staff->disabled_at !== null => 'disabled_staff',
            $superAdmin && $staff->role !== 'super_admin' => 'not_super_admin',
            default => null,
        };
    }

    /** Stops recording; begin() must be called again for the next command. */
    public function end(): void
    {
        $this->staffUserId = null;
        $this->serverLogin = null;
    }

    public function staffUserId(): ?int
    {
        return $this->staffUserId;
    }

    /** The server login while a command runs; null otherwise (a back-office or counter event). */
    public function currentServerLogin(): ?string
    {
        return $this->serverLogin;
    }

    /** @throws OperatorRefused */
    private function refuse(string $reason, string $email, string $command, ?int $tenantId, ?int $signedInId = null): never
    {
        if ($tenantId !== null) {
            try {
                app(Audit::class)->refused("netrex.{$command}", $reason, after: ['staff' => $email, 'command' => $command], context: new TenantContext(tenantId: $tenantId, role: '', staffUserId: $signedInId));
            } catch (Throwable $e) {
                report($e); // an unknown store has no trail to write to
            }
        } else {
            Log::warning(($signedInId === null ? 'Operator command' : 'Netrex panel')." {$command} refused: {$reason}", ['staff' => $email, 'server_login' => $this->serverLogin]);
        }

        $this->end();

        throw new OperatorRefused($reason, match ($reason) {
            'unknown_staff' => '--staff must be the email of a Netrex staff account.',
            'disabled_staff' => 'That staff account is disabled.',
            default => $signedInId === null ? 'This command needs a super admin.' : 'Only a super admin can do this.',
        });
    }
}
