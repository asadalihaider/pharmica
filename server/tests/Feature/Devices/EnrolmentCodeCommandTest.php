<?php

namespace Tests\Feature\Devices;

use Tests\Support\DeviceFixtures;
use Tests\TestCase;

/**
 * `devices:enrolment-code {tenant} {branch} {--device=} {--user=}` (SYN-7; Q-050, Q-052;
 * core-tables.md enrolment_codes). The user must be a manager or owner of that tenant;
 * a bound device must be in the code's branch (Q-023).
 */
class EnrolmentCodeCommandTest extends TestCase
{
    use DeviceFixtures;

    private array $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
    }

    /** Runs the command and returns whether it refused, treating an exception as a refusal. */
    private function refused(array $tenant, ?int $userId, ?int $deviceId = null, ?int $branchId = null): bool
    {
        try {
            [$exit] = $this->runEnrolmentCommand($tenant, $userId, $deviceId, $branchId);
        } catch (\Throwable) {
            return true;
        }

        return $exit !== 0;
    }

    public function test_SYN_7_enrolment_code_command_prints_code_for_manager_or_owner(): void
    {
        foreach (['manager', 'owner'] as $i => $role) {
            $userId = $this->makeUser($this->acme, $role);

            $code = $this->enrolmentCode($this->acme, $userId);
            $this->assertSame(8, strlen($code));

            $rows = $this->enrolmentRows();
            $this->assertCount($i + 1, $rows);
            $row = $rows[$i];
            $this->assertSame(
                [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $userId, null, null],
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $row->created_by_user_id, $row->device_id, $row->used_at],
            );

            // Expires 15 minutes after creation.
            $seconds = (float) $this->fixture()->selectOne(
                'select extract(epoch from expires_at - now()) as s from enrolment_codes where id = ?',
                [$row->id],
            )->s;
            $this->assertGreaterThan(14 * 60, $seconds);
            $this->assertLessThanOrEqual(15 * 60 + 5, $seconds);
        }

        // Bound to an existing device in the same branch.
        $device = $this->makeDevice($this->acme, 'W1');
        $this->enrolmentCode($this->acme, $userId, $device['device_id']);
        $this->assertSame($device['device_id'], $this->enrolmentRows()[2]->device_id);

        // Each code is new.
        $codes = $this->fixture()->select("select encode(code_hash, 'hex') as h from enrolment_codes");
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->h, $codes)));
    }

    public function test_SYN_7_enrolment_code_command_refuses_other_users(): void
    {
        $manager = $this->makeUser($this->acme, 'manager');
        $this->enrolmentCode($this->acme, $manager);
        $this->assertCount(1, $this->enrolmentRows());

        $globex = $this->makeTenant('globex');
        $others = [
            'qp' => $this->makeUser($this->acme, 'qp'),
            'cashier' => $this->makeUser($this->acme, 'cashier'),
            'manager of another tenant' => $this->makeUser($globex, 'manager'),
            'owner of another tenant' => $this->makeUser($globex, 'owner'),
            'unknown user' => 999999,
            'no user' => null,
        ];

        foreach ($others as $name => $userId) {
            $this->assertTrue($this->refused($this->acme, $userId), $name);
        }

        $this->assertCount(1, $this->enrolmentRows());
    }

    public function test_SYN_7_enrolment_code_command_refuses_device_from_another_branch(): void
    {
        $manager = $this->makeUser($this->acme, 'manager');
        $here = $this->makeDevice($this->acme, 'W1');
        $otherBranch = $this->makeDevice($this->makeBranch($this->acme, 'B2'), 'W1');
        $otherTenant = $this->makeDevice($this->makeTenant('globex'), 'W2');

        $this->enrolmentCode($this->acme, $manager, $here['device_id']);
        $this->assertCount(1, $this->enrolmentRows());

        $this->assertTrue($this->refused($this->acme, $manager, $otherBranch['device_id']), 'device in another branch');
        $this->assertTrue($this->refused($this->acme, $manager, $otherTenant['device_id']), 'device of another tenant');
        $this->assertTrue($this->refused($this->acme, $manager, 999999), 'unknown device');

        $this->assertCount(1, $this->enrolmentRows());
    }
}
