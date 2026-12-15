<?php

namespace App\Modules\Devices;

use App\Modules\Audit\Audit;
use App\Modules\Devices\Exceptions\EnrolmentRefused;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * One-time enrolment codes (SYN-7; core-tables.md enrolment_codes; Q-023, Q-024, Q-026, Q-052).
 * A code is 8 characters, single use, valid for 15 minutes and bound to a tenant and branch,
 * optionally to an existing device of that branch. Only its peppered SHA-256 is stored.
 */
final class EnrolmentCodes
{
    /** Upper-case letters and digits without look-alikes (I, L, O, U, 0, 1). */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';

    public const LENGTH = 8;

    private const ATTEMPTS = 5;

    public function __construct(private readonly TenantTransaction $transaction) {}

    /** SHA-256 of the code plus the server-side pepper, 32 raw bytes (Q-024). */
    public static function hash(string $code): string
    {
        $pepper = (string) config('sync.enrolment_code_pepper');

        if ($pepper === '') {
            throw new RuntimeException('ENROLMENT_CODE_PEPPER is not set.');
        }

        return hash('sha256', strtoupper($code).$pepper, true);
    }

    /**
     * Creates a code for the branch, as the given manager or owner, and returns it in clear.
     * The clear code is shown once and never stored.
     *
     * @throws EnrolmentRefused
     */
    public function create(int $tenantId, int $branchId, int $userId, ?int $deviceId = null): string
    {
        return $this->transaction->run(
            new TenantContext(tenantId: $tenantId, role: ''),
            function () use ($branchId, $userId, $deviceId): string {
                // Row-level security hides other tenants' users, branches and devices.
                $user = User::query()->find($userId);

                if ($user === null) {
                    throw new EnrolmentRefused('Only a user of this tenant with the devices permission can create an enrolment code.');
                }

                $this->transaction->bindUser($user);

                if (! app(RolePermissions::class)->allows($user, Permissions::DEVICES)) {
                    app(Audit::class)->refused('device.enrolment_code', 'no devices permission', 'branch', $branchId);

                    throw new EnrolmentRefused('Only a user of this tenant with the devices permission can create an enrolment code.');
                }

                $branch = DB::selectOne('select legal_entity_id from branches where id = ?', [$branchId]);

                if ($branch === null) {
                    throw new EnrolmentRefused("Branch {$branchId} does not exist in this tenant.");
                }

                // A bound code re-enrols a device of the same branch (Q-023).
                if ($deviceId !== null
                    && DB::selectOne('select 1 from devices where id = ? and branch_id = ?', [$deviceId, $branchId]) === null) {
                    throw new EnrolmentRefused("Device {$deviceId} is not in branch {$branchId}.");
                }

                $tenantId = $this->transaction->current()->tenantId;

                // A clash with any existing code gets a new code, up to 5 times (Q-026).
                for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
                    $code = self::generate();

                    $inserted = DB::selectOne(
                        "insert into enrolment_codes (tenant_id, legal_entity_id, branch_id, code_hash, device_id, created_by_user_id, expires_at)
                         values (?, ?, ?, decode(?, 'hex'), ?, ?, now() + interval '15 minutes')
                         on conflict (code_hash) do nothing
                         returning id",
                        [$tenantId, $branch->legal_entity_id, $branchId, bin2hex(self::hash($code)), $deviceId, $userId],
                    );

                    if ($inserted !== null) {
                        app(Audit::class)->record('device.enrolment_code', 'branch', $branchId, after: ['device_id' => $deviceId]);

                        return $code;
                    }
                }

                throw new RuntimeException('Could not create a unique enrolment code.');
            },
        );
    }

    private static function generate(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
