<?php

namespace Tests\Feature\Users;

use App\Filament\Pages\PermissionsPage;
use App\Modules\Reports\Reports;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\RolePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 15: permissions per role, edited by the owner (PRM-1, PRM-2; Q-186; core-tables.md section
 * 19f `role_permissions`). A missing row means the default, which is the behaviour before this
 * slice. The owner always has every permission. Store settings, users and roles, permissions,
 * support access and the audit log are owner-only and not in the list.
 */
class PermissionsTest extends TestCase
{
    use AuditFixtures, CostingFixtures, DeviceFixtures, HardeningFixtures, LedgerFixtures, ProfileFixtures, ReturnFixtures, StoreSetupFixtures;

    private const PERMISSIONS = [
        'approve_return_without_bill', 'void_bill', 'release_quarantine', 'stock_and_purchases', 'supplier_returns',
        'supplier_payments', 'customers', 'promo_codes', 'reports', 'run_reconciliation', 'set_pins', 'devices',
    ];

    private array $acme;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
    }

    private function allows(int $userId, string $permission): bool
    {
        return $this->asUser($this->acme, $userId, fn (User $user) => app(RolePermissions::class)->allows($user, $permission));
    }

    public function test_PRM_1_default_permissions_match_previous_roles(): void
    {
        $users = [
            'owner' => $this->owner,
            'manager' => $this->makeUser($this->acme, 'manager'),
            'qp' => $this->makeUser($this->acme, 'qp'),
            'cashier' => $this->makeUser($this->acme, 'cashier'),
        ];

        foreach (self::PERMISSIONS as $permission) {
            $this->assertTrue($this->allows($users['owner'], $permission), "owner {$permission}");
            $this->assertSame($permission !== 'run_reconciliation', $this->allows($users['manager'], $permission), "manager {$permission}");
            $this->assertFalse($this->allows($users['qp'], $permission), "qp {$permission}");
            $this->assertFalse($this->allows($users['cashier'], $permission), "cashier {$permission}");
        }

        // The screens as before: managers see reports and stock, cashiers neither.
        $this->assertSame(200, $this->statusFor($this->acme, $users['manager'], '/admin/daily-report'));
        $this->assertSame(200, $this->statusFor($this->acme, $users['manager'], '/admin/stock'));
        $this->assertSame(403, $this->statusFor($this->acme, $users['cashier'], '/admin/daily-report'));
    }

    public function test_PRM_1_owner_grants_and_removes_a_permission(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $bravo = $this->makeTenant('bravo');
        $bravoCashier = $this->makeUser($bravo, 'cashier');

        $this->setPermission($this->acme, $this->owner, 'cashier', 'reports', true);
        $this->assertTrue($this->allows($cashier, 'reports'));
        $this->assertFalse($this->asUser($bravo, $bravoCashier, fn (User $u) => app(RolePermissions::class)->allows($u, 'reports')), 'another store keeps its defaults');

        [$event] = $this->auditEvents($this->acme, 'permission');
        $this->assertSame(['done', $this->owner, 'role', 'cashier'], [$event->outcome, (int) $event->actor_user_id, $event->subject_type, $event->subject_id]);
        $this->assertSame(['reports' => false], $this->decoded($event->before));
        $this->assertSame(['reports' => true], $this->decoded($event->after));

        $this->setPermission($this->acme, $this->owner, 'cashier', 'reports', false);
        $this->assertFalse($this->allows($cashier, 'reports'));

        // On the Permissions page, through its form.
        $manager = $this->makeUser($this->acme, 'manager');
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(PermissionsPage::class)
            ->fillForm(['manager' => array_values(array_diff(self::PERMISSIONS, ['void_bill', 'run_reconciliation']))])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertFalse($this->allows($manager, 'void_bill'));
        $this->assertTrue($this->allows($manager, 'reports'));

        // Not a permission, or a role that cannot be edited: refused.
        foreach ([['cashier', 'drive_the_van'], ['owner', 'reports'], ['support', 'reports']] as [$role, $permission]) {
            try {
                $this->setPermission($this->acme, $this->owner, $role, $permission, true);
                $this->fail("{$role} {$permission} was accepted");
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function test_PRM_1_owner_permissions_cannot_be_edited(): void
    {
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(PermissionsPage::class)
            ->assertFormFieldExists('manager')
            ->assertFormFieldExists('qp')
            ->assertFormFieldExists('cashier')
            ->assertFormFieldDoesNotExist('owner'));
        $this->assertSame(0, (int) $this->fixture()->selectOne("select count(*) as n from role_permissions where role = 'owner'")->n);
    }

    public function test_PRM_1_only_owner_edits_permissions(): void
    {
        $manager = $this->makeUser($this->acme, 'manager');
        $this->assertSame(403, $this->statusFor($this->acme, $manager, '/admin/permissions'));
        $this->assertSame(200, $this->statusFor($this->acme, $this->owner, '/admin/permissions'));

        try {
            $this->setPermission($this->acme, $manager, 'cashier', 'reports', true);
            $this->fail('A manager may not edit permissions.');
        } catch (AuthorizationException) {
        }
        $this->assertSame('refused', $this->auditEvents($this->acme, 'permission')[0]->outcome);
        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from role_permissions')->n);
    }

    public function test_PRM_1_granted_permission_opens_screen_and_service(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier');
        $manager = $this->makeUser($this->acme, 'manager');

        try {
            $this->asUser($this->acme, $cashier, fn (User $u) => app(Reports::class)->dues($u));
            $this->fail('A cashier sees no reports by default.');
        } catch (AuthorizationException) {
        }

        $this->setPermission($this->acme, $this->owner, 'cashier', 'reports', true);
        $this->assertSame(200, $this->statusFor($this->acme, $cashier, '/admin/daily-report'));
        $this->assertIsArray($this->asUser($this->acme, $cashier, fn (User $u) => app(Reports::class)->dues($u)));
        $this->assertSame(403, $this->statusFor($this->acme, $cashier, '/admin/stock'), 'only the permission granted');

        // Taking stock_and_purchases from managers closes the stock screen for them.
        $this->setPermission($this->acme, $this->owner, 'manager', 'stock_and_purchases', false);
        $this->assertSame(403, $this->statusFor($this->acme, $manager, '/admin/stock'));
        $this->assertSame(200, $this->statusFor($this->acme, $this->owner, '/admin/stock'));

        // Giving run_reconciliation to managers shows Run now.
        $this->setPermission($this->acme, $this->owner, 'manager', 'run_reconciliation', true);
        $this->assertTrue($this->allows($manager, 'run_reconciliation'));
    }

    public function test_PRM_1_removed_permission_refuses_approval(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $manager = $this->userWithPin($this->acme, 'pinned@acme.example', '4321', 'manager');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');

        $this->approve($device, 'void_bill', $manager, '4321', $cashier)->assertCreated();

        $this->setPermission($this->acme, $this->owner, 'manager', 'void_bill', false);
        $refused = $this->approve($device, 'void_bill', $manager, '4321', $cashier);
        $this->assertError($refused, 403);
        $this->assertSame('not_permitted', $refused->json('error'));
        $this->approve($device, 'return_without_bill', $manager, '4321', $cashier)->assertCreated();

        // And the other way: a cashier given void_bill may approve it.
        $this->setPermission($this->acme, $this->owner, 'cashier', 'void_bill', true);
        $this->approve($device, 'void_bill', $cashier, '1111', $cashier)->assertCreated();
    }
}
