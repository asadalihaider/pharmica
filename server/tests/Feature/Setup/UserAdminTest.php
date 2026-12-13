<?php

namespace Tests\Feature\Setup;

use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TaxProfiles;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\UserAdmin;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Managing users and the store's settings as the application role: disabling a user (SYN-7, Q-111)
 * and the tenant walls around the new INSERT and column UPDATE grants on users and tenants (TEN-1,
 * TEN-2; core-tables.md users as amended for slice 8; Q-110, Q-111). Service API: StoreSetupFixtures.
 */
class UserAdminTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use HardeningFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
    }

    /** @return list<int> user IDs in the response's cashiers */
    private function cashierIds(TestResponse $response): array
    {
        $ids = array_map(fn (array $c) => (int) $c['user_id'], $response->json('changes.cashiers'));
        sort($ids);

        return $ids;
    }

    /** Runs SQL as the app role in the user's tenant transaction; returns affected rows or the QueryException message. */
    private function sqlAs(array $tenant, int $userId, string $sql, array $bindings = []): int|string
    {
        try {
            return $this->asUser($tenant, $userId, fn () => DB::affectingStatement($sql, $bindings));
        } catch (QueryException $e) {
            return $e->getMessage();
        }
    }

    public function test_SYN_7_disabled_user_cannot_log_in_and_leaves_cashier_list(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $sana = $this->makeUser($this->acme, 'cashier', 'sana@acme.example', 'sana-password');
        $ali = $this->makeUser($this->acme, 'cashier', 'ali@acme.example', 'ali-password');
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');
        foreach ([$sana, $ali] as $userId) {
            $this->fixture()->update('update users set pin_hash = ? where id = ?', [self::cheapPinHash('2468'), $userId]);
        }
        $full = $this->state($device)->assertOk();
        $this->assertSame([$sana, $ali], $this->cashierIds($full));

        // Only the owner disables a user (Q-111).
        try {
            $this->asUser($this->acme, $manager, fn (User $by) => app(UserAdmin::class)->disable($sana, $by));
            $this->fail('a manager disabled a user');
        } catch (AuthorizationException) {
        }
        $this->assertNull($this->userRow($sana)->disabled_at);

        $this->asUser($this->acme, $this->owner, fn (User $by) => app(UserAdmin::class)->disable($sana, $by));

        $row = $this->userRow($sana);
        $this->assertNotNull($row->disabled_at, 'disabled_at is set');
        $this->assertNull($row->pin_hash, 'the PIN is cleared');
        $this->assertNotNull($this->userRow($ali)->pin_hash, 'only that user');

        // A disabled user cannot log in; another user still can.
        $this->assertLoginRefused($this->submitLogin('acme', 'sana@acme.example', 'sana-password'), 'disabled user');
        $this->assertLoggedIn($this->submitLogin('acme', 'ali@acme.example', 'ali-password'), $ali, 'active user');

        // Left out of the device's cashiers, in a full pull and in the next incremental pull.
        $this->assertSame([$ali], $this->cashierIds($this->state($device)->assertOk()));
        $this->assertNotContains($sana, $this->cashierIds($this->state($device, $full->json('cursor'))->assertOk()));

        // Even with a PIN hash put back by hand, a disabled user is never listed (core-tables.md users).
        $this->fixture()->update('update users set pin_hash = ? where id = ?', [self::cheapPinHash('1357'), $sana]);
        $this->assertSame([$ali], $this->cashierIds($this->state($device)->assertOk()));
        $this->assertNotContains($sana, $this->cashierIds($this->state($device, $full->json('cursor'))->assertOk()));
    }

    /** @return list<int> user IDs of the response's `cashier` deletions; each item has exactly entity and id */
    private function cashierDeletionIds(TestResponse $response): array
    {
        $ids = [];
        foreach ($response->json('changes.deletions') as $item) {
            $keys = array_keys($item);
            sort($keys);
            $this->assertSame(['entity', 'id'], $keys, 'sync-api.yaml DeletionItem');
            if ($item['entity'] === 'cashier') {
                $ids[] = (int) $item['id'];
            }
        }
        sort($ids);

        return $ids;
    }

    public function test_SYN_7_disabled_user_or_cleared_pin_sent_as_cashier_deletion(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');
        $sana = $this->makeUser($this->acme, 'cashier', 'sana@acme.example');
        $ali = $this->makeUser($this->acme, 'cashier', 'ali@acme.example');
        $imran = $this->makeUser($this->acme, 'qp', 'imran@acme.example');
        $b2 = $this->makeBranch($this->acme, 'B2');
        $b2Device = $this->makeDevice($b2, 'W1');
        $zara = $this->makeUser($b2, 'cashier', 'zara@acme.example');
        foreach ([$sana, $ali, $imran, $zara] as $userId) {
            $this->fixture()->update('update users set pin_hash = ? where id = ?', [self::cheapPinHash('2468'), $userId]);
        }
        $full = $this->state($device)->assertOk();
        $b2Full = $this->state($b2Device)->assertOk();
        $this->assertSame([$sana, $ali, $imran], $this->cashierIds($full));
        $this->assertSame([], $full->json('changes.deletions'));

        // The owner disables Sana; a manager clears Ali's PIN; the owner disables Zara of branch B2.
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(UserAdmin::class)->disable($sana, $by));
        $this->asUser($this->acme, $manager, fn (User $by) => app(UserAdmin::class)->clearPin($ali, $by));
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(UserAdmin::class)->disable($zara, $by));

        // The next incremental pull removes both from W1, and lists neither as a cashier (Q-116).
        $incremental = $this->state($device, $full->json('cursor'))->assertOk();
        $incremental->assertJsonPath('full', false);
        $this->assertSame([$sana, $ali], $this->cashierDeletionIds($incremental), "Zara is another branch's; Imran did not change");
        $this->assertSame([], array_values(array_intersect([$sana, $ali], $this->cashierIds($incremental))));

        // B2's counter is told about Zara only.
        $this->assertSame([$zara], $this->cashierDeletionIds($this->state($b2Device, $b2Full->json('cursor'))->assertOk()));

        // A full pull sends no deletions: it replaces the list, which leaves them out.
        $again = $this->state($device)->assertOk();
        $again->assertJsonPath('full', true);
        $this->assertSame([], $again->json('changes.deletions'));
        $this->assertSame([$imran], $this->cashierIds($again));
    }

    public function test_TEN_2_disabled_user_session_ends(): void
    {
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example', 'manager-password');
        $sessionKey = Auth::guard('web')->getName();

        $this->assertLoggedIn($this->submitLogin('acme', 'manager@acme.example', 'manager-password'), $manager);
        Auth::forgetGuards();
        $this->get($this->tenantUrl('acme', '/admin'))->assertOk();
        $this->assertTrue(session()->has($sessionKey), 'the session is logged in');

        // The owner disables the manager while their session is open.
        Auth::forgetGuards();
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(UserAdmin::class)->disable($manager, $by));

        // The next request from that session is refused and the session ended (Q-119).
        Auth::forgetGuards();
        $response = $this->get($this->tenantUrl('acme', '/admin'));
        $this->assertContains($response->getStatusCode(), [302, 403], 'the disabled user is refused');
        if ($response->getStatusCode() === 302) {
            $response->assertRedirect($this->tenantUrl('acme', '/admin/login'));
        }
        $this->assertFalse(Auth::check());
        $this->assertFalse(session()->has($sessionKey), 'the session no longer holds the user');

        Auth::forgetGuards();
        $this->get($this->tenantUrl('acme', '/admin/users'))->assertRedirect($this->tenantUrl('acme', '/admin/login'));
    }

    /** Runs a UserAdmin call as the user; returns the refusal ('unauthorized' or the UserRefused reason), or null if accepted. */
    private function refusalOf(int $userId, \Closure $call): ?string
    {
        try {
            $this->asUser($this->acme, $userId, fn (User $by) => $call(app(UserAdmin::class), $by));
        } catch (UserRefused $e) {
            return $e->reason;
        } catch (AuthorizationException) {
            return 'unauthorized';
        }

        return null;
    }

    /** @return array{0: string, 1: bool} role and whether disabled */
    private function stateOf(int $userId): array
    {
        $row = $this->userRow($userId);

        return [$row->role, $row->disabled_at !== null];
    }

    public function test_TEN_2_owner_account_protected(): void
    {
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');

        // The only owner cannot disable themselves or change their own role (Q-122).
        $this->assertContains($this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->disable($this->owner, $by)), ['own_account', 'last_owner']);
        $this->assertContains($this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->changeRole($this->owner, 'manager', $by)), ['own_account', 'last_owner']);
        $this->assertSame(['owner', false], $this->stateOf($this->owner));

        // A second owner: one owner can change the other.
        $second = $this->makeUser($this->acme, 'owner', 'owner2@acme.example');
        $this->assertSame('own_account', $this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->disable($this->owner, $by)), 'still not themselves');
        $this->assertSame('own_account', $this->refusalOf($second, fn (UserAdmin $a, User $by) => $a->changeRole($second, 'manager', $by)));
        $this->assertNull($this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->changeRole($second, 'manager', $by)));
        $this->assertSame(['manager', false], $this->stateOf($second));
        $this->assertNull($this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->changeRole($second, 'owner', $by)));
        $this->assertNull($this->refusalOf($second, fn (UserAdmin $a, User $by) => $a->disable($this->owner, $by)));
        $this->assertSame(['owner', true], $this->stateOf($this->owner));

        // Now the second owner is the last enabled owner. Nobody can disable or demote them: not
        // themselves, and not the disabled owner (whatever the refusal).
        $this->assertContains($this->refusalOf($second, fn (UserAdmin $a, User $by) => $a->disable($second, $by)), ['own_account', 'last_owner']);
        $this->assertContains($this->refusalOf($second, fn (UserAdmin $a, User $by) => $a->changeRole($second, 'cashier', $by)), ['own_account', 'last_owner']);
        $this->assertNotNull($this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->disable($second, $by)));
        $this->assertNotNull($this->refusalOf($this->owner, fn (UserAdmin $a, User $by) => $a->changeRole($second, 'manager', $by)));
        $this->assertSame(['owner', false], $this->stateOf($second));

        // A disabled owner does not count: with a third owner, the second may demote the third.
        $third = $this->makeUser($this->acme, 'owner', 'owner3@acme.example');
        $this->assertNull($this->refusalOf($second, fn (UserAdmin $a, User $by) => $a->changeRole($third, 'manager', $by)));
        $this->assertSame(['manager', false], $this->stateOf($third));
        $this->assertSame(['owner', false], $this->stateOf($second));

        // The protection is on the account, not the role: a manager is changed as before.
        $this->assertNull($this->refusalOf($second, fn (UserAdmin $a, User $by) => $a->changeRole($manager, 'cashier', $by)));
        $this->assertSame(['cashier', false], $this->stateOf($manager));
    }

    public function test_TEN_1_user_and_tenant_updates_isolated_per_tenant(): void
    {
        $acmeCashier = $this->makeUser($this->acme, 'cashier', 'cashier@acme.example');
        $bravo = $this->makeTenant('bravo');
        $bravoOwner = $this->makeUser($bravo, 'owner', 'owner@bravo.example');
        $bravoCashier = $this->makeUser($bravo, 'cashier', 'cashier@bravo.example');
        $bravoBefore = $this->fixture()->select('select * from users where tenant_id = ? order by id', [$bravo['tenant_id']]);

        // The grants slice 8 adds, and no more (core-tables.md users, Q-110, Q-111).
        $grants = DB::selectOne(
            "select has_table_privilege('users', 'INSERT') as insert_users, has_table_privilege('users', 'DELETE') as delete_users,
                    has_column_privilege('users', 'role', 'UPDATE') as role, has_column_privilege('users', 'password_hash', 'UPDATE') as password,
                    has_column_privilege('users', 'pin_hash', 'UPDATE') as pin, has_column_privilege('users', 'disabled_at', 'UPDATE') as disabled,
                    has_column_privilege('users', 'email', 'UPDATE') as email, has_column_privilege('users', 'tenant_id', 'UPDATE') as user_tenant,
                    has_column_privilege('users', 'branch_id', 'UPDATE') as user_branch,
                    has_column_privilege('tenants', 'tax_profile', 'UPDATE') as tax, has_column_privilege('tenants', 'slug', 'UPDATE') as slug,
                    has_column_privilege('tenants', 'paid_through_date', 'UPDATE') as paid, has_table_privilege('tenants', 'INSERT') as insert_tenants"
        );
        $this->assertSame(
            ['insert_users' => true, 'delete_users' => false, 'role' => true, 'password' => true, 'pin' => true, 'disabled' => true,
                'email' => false, 'user_tenant' => false, 'user_branch' => false,
                'tax' => true, 'slug' => false, 'paid' => false, 'insert_tenants' => false],
            (array) $grants,
        );

        // Raw SQL as the app role in acme's transaction reaches only acme's rows.
        $this->assertSame(0, $this->sqlAs($this->acme, $this->owner, "update users set role = 'manager' where id = ?", [$bravoCashier]));
        $this->assertSame(1, $this->sqlAs($this->acme, $this->owner, 'update users set disabled_at = now() where id in (?, ?)', [$acmeCashier, $bravoCashier]));
        $this->assertSame(1, $this->sqlAs($this->acme, $this->owner, "update tenants set tax_profile = 'registered'"));
        $this->assertSame(2, $this->sqlAs($this->acme, $this->owner, 'update users set password_hash = ?', [bcrypt('x')]), "only acme's two users");
        $insertOwn = $this->sqlAs($this->acme, $this->owner,
            "insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role) values (?, ?, ?, 'new@acme.example', 'x', 'cashier')",
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id']],
        );
        $this->assertSame(1, $insertOwn, 'a user of its own tenant can be inserted');
        $insertOther = $this->sqlAs($this->acme, $this->owner,
            "insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role) values (?, ?, ?, 'intruder@bravo.example', 'x', 'owner')",
            [$bravo['tenant_id'], $bravo['legal_entity_id'], $bravo['branch_id']],
        );
        $this->assertIsString($insertOther, 'a user of another tenant was inserted');
        $this->assertStringContainsString('row-level security', $insertOther);
        foreach ([
            "update users set email = 'x@acme.example' where id = {$acmeCashier}",
            "update users set tenant_id = {$bravo['tenant_id']} where id = {$acmeCashier}",
            "update tenants set paid_through_date = '2099-12-31'",
            "update tenants set slug = 'acme-two'",
            "delete from users where id = {$acmeCashier}",
        ] as $sql) {
            $result = $this->sqlAs($this->acme, $this->owner, $sql);
            $this->assertIsString($result, "{$sql} was allowed");
            $this->assertStringContainsString('42501', $result, $sql);
        }

        // The services refuse another tenant's user as unknown, and change nothing there.
        $admin = app(UserAdmin::class);
        foreach ([
            'changeRole' => fn (User $by) => $admin->changeRole($bravoCashier, 'manager', $by),
            'disable' => fn (User $by) => $admin->disable($bravoOwner, $by),
            'setPin' => fn (User $by) => $admin->setPin($bravoCashier, '2468', $by),
            'clearPin' => fn (User $by) => $admin->clearPin($bravoCashier, $by),
        ] as $what => $call) {
            try {
                $this->asUser($this->acme, $this->owner, $call);
                $this->fail("{$what} reached another tenant's user");
            } catch (UserRefused $e) {
                $this->assertSame('unknown_user', $e->reason, $what);
            }
        }
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(TaxProfiles::class)->set('unregistered', $by));

        $this->assertEquals($bravoBefore, $this->fixture()->select('select * from users where tenant_id = ? order by id', [$bravo['tenant_id']]));
        $this->assertSame('unregistered', $this->fixture()->selectOne('select tax_profile from tenants where id = ?', [$bravo['tenant_id']])->tax_profile);
        $this->assertSame(['unregistered', 'acme', null], array_values((array) $this->fixture()->selectOne(
            'select tax_profile, slug, paid_through_date from tenants where id = ?',
            [$this->acme['tenant_id']],
        )));
        $this->assertSame(['cashier', $this->acme['tenant_id']], [$this->userRow($acmeCashier)->role, $this->userRow($acmeCashier)->tenant_id]);
        $this->assertSame(1, $this->fixture()->table('users')->where('email', 'new@acme.example')->where('tenant_id', $this->acme['tenant_id'])->count());
        $this->assertSame(0, $this->fixture()->table('users')->where('email', 'intruder@bravo.example')->count());
    }
}
