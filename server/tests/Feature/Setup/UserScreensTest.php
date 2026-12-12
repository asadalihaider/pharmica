<?php

namespace Tests\Feature\Setup;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\UserAdmin;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * The users screens in the Filament admin panel: the owner creates users and changes roles; the
 * owner and managers set or clear PINs for cashiers and QPs (TEN-2, SYN-7; core-tables.md users as
 * amended for slice 8; Q-079, Q-111). Resource, page, field and action names: StoreSetupFixtures.
 */
class UserScreensTest extends TestCase
{
    use CostingFixtures;
    use HardeningFixtures;
    use SalesFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private int $manager;

    private int $cashier;

    private int $qp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->cashier = $this->makeUser($this->acme, 'cashier');
        $this->qp = $this->makeUser($this->acme, 'qp');
    }

    /** @return array<int, object> every user row by id */
    private function usersSnapshot(): array
    {
        return collect($this->fixture()->select('select * from users order by id'))->keyBy('id')->all();
    }

    /** Calls a UserAdmin method as the user; returns true if it was refused as unauthorised. */
    private function unauthorized(int $userId, \Closure $call): bool
    {
        try {
            $this->asUser($this->acme, $userId, fn (User $by) => $call(app(UserAdmin::class), $by));
        } catch (AuthorizationException) {
            return true;
        }

        return false;
    }

    public function test_TEN_2_owner_creates_user_and_changes_role(): void
    {
        // The same email in another store does not clash (unique per tenant, TEN-3).
        $bravo = $this->makeTenant('bravo');
        $this->makeUser($bravo, 'cashier', 'shared@example.test');

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(CreateUser::class)
            ->fillForm(['email' => 'sana@acme.example', 'role' => 'cashier', 'password' => 'Sana-pass-2026'])
            ->call('create')
            ->assertHasNoFormErrors());

        $sana = $this->fixture()->selectOne("select * from users where email = 'sana@acme.example'");
        $this->assertNotNull($sana, 'the user was created');
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 'cashier', null, null],
            [$sana->tenant_id, $sana->legal_entity_id, $sana->branch_id, $sana->role, $sana->pin_hash, $sana->disabled_at],
        );
        $this->assertTrue(password_verify('Sana-pass-2026', $sana->password_hash), 'the password is stored hashed');

        // The new user logs in on the store's subdomain.
        $this->assertLoggedIn($this->submitLogin('acme', 'sana@acme.example', 'Sana-pass-2026'), $sana->id);

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(CreateUser::class)
            ->fillForm(['email' => 'shared@example.test', 'role' => 'qp', 'password' => 'Shared-pass-2026'])
            ->call('create')
            ->assertHasNoFormErrors());
        $this->assertSame(1, $this->fixture()->table('users')->where('email', 'shared@example.test')->where('tenant_id', $this->acme['tenant_id'])->count());

        // Refused: an email already used in this store, and a role that does not exist.
        $before = $this->usersSnapshot();
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(CreateUser::class)
            ->fillForm(['email' => 'sana@acme.example', 'role' => 'manager', 'password' => 'Other-pass-2026'])
            ->call('create')
            ->assertHasFormErrors(['email']));
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(CreateUser::class)
            ->fillForm(['email' => 'admin@acme.example', 'role' => 'admin', 'password' => 'Admin-pass-2026'])
            ->call('create')
            ->assertHasFormErrors(['role']));
        $this->assertEquals($before, $this->usersSnapshot());

        // The owner changes Sana's role.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditUser::class, ['record' => $sana->id])
            ->fillForm(['role' => 'manager'])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertSame('manager', $this->userRow($sana->id)->role);

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditUser::class, ['record' => $sana->id])
            ->fillForm(['role' => 'superuser'])
            ->call('save')
            ->assertHasFormErrors(['role']));
        $this->assertSame('manager', $this->userRow($sana->id)->role);
        $this->assertSame('cashier', $this->fixture()->selectOne("select role from users where tenant_id = ? and email = 'shared@example.test'", [$bravo['tenant_id']])->role);
    }

    public function test_TEN_2_manager_cannot_create_users_or_change_roles(): void
    {
        $before = $this->usersSnapshot();

        // The manager sees the users list (for PINs) but not the create or edit pages.
        $this->assertSame(200, $this->statusFor($this->acme, $this->manager, '/admin/users'));
        $this->assertSame(403, $this->statusFor($this->acme, $this->manager, '/admin/users/create'));
        $this->assertSame(403, $this->statusFor($this->acme, $this->manager, "/admin/users/{$this->cashier}/edit"));
        $this->assertSame(200, $this->statusFor($this->acme, $this->owner, '/admin/users/create'));
        $this->assertSame(200, $this->statusFor($this->acme, $this->owner, "/admin/users/{$this->cashier}/edit"));

        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(CreateUser::class)->assertForbidden());
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(EditUser::class, ['record' => $this->cashier])->assertForbidden());
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListUsers::class)
            ->assertTableActionHidden('disable', $this->cashier));
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ListUsers::class)
            ->assertTableActionVisible('disable', $this->cashier));

        // The services behind the screens refuse the manager too (Q-111).
        $this->assertTrue($this->unauthorized($this->manager, fn (UserAdmin $a, User $by) => $a->create('new@acme.example', 'cashier', 'New-pass-2026', $by)), 'create');
        $this->assertTrue($this->unauthorized($this->manager, fn (UserAdmin $a, User $by) => $a->changeRole($this->cashier, 'manager', $by)), 'changeRole');
        $this->assertTrue($this->unauthorized($this->manager, fn (UserAdmin $a, User $by) => $a->changeRole($this->manager, 'owner', $by)), 'own role');
        $this->assertTrue($this->unauthorized($this->manager, fn (UserAdmin $a, User $by) => $a->disable($this->cashier, $by)), 'disable');
        // Cashiers and QPs manage nothing.
        $this->assertTrue($this->unauthorized($this->cashier, fn (UserAdmin $a, User $by) => $a->changeRole($this->cashier, 'owner', $by)), 'cashier');
        $this->assertTrue($this->unauthorized($this->qp, fn (UserAdmin $a, User $by) => $a->create('qp2@acme.example', 'qp', 'Qp2-pass-2026', $by)), 'qp');

        $this->assertEquals($before, $this->usersSnapshot());
    }

    public function test_SYN_7_owner_and_manager_set_pins_for_cashiers_and_qps(): void
    {
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ListUsers::class)
            ->assertTableActionVisible('setPin', $this->cashier)
            ->callTableAction('setPin', $this->cashier, data: ['pin' => '2468'])
            ->assertHasNoTableActionErrors());
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListUsers::class)
            ->assertTableActionVisible('setPin', $this->qp)
            ->callTableAction('setPin', $this->qp, data: ['pin' => '013579'])
            ->assertHasNoTableActionErrors());

        // Stored as Argon2id only (Q-079), and a leading zero is kept.
        $cashierHash = $this->pinHashOf($this->cashier);
        $this->assertNotNull($cashierHash);
        $this->assertStringStartsWith('$argon2id$', $cashierHash);
        $this->assertTrue(password_verify('2468', $cashierHash));
        $qpHash = $this->pinHashOf($this->qp);
        $this->assertStringStartsWith('$argon2id$', $qpHash);
        $this->assertTrue(password_verify('013579', $qpHash));
        $this->assertFalse(password_verify('13579', $qpHash));

        // A PIN that is not 4 to 6 digits is refused and changes nothing.
        foreach (['123', '1234567', '12a4', ''] as $pin) {
            $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListUsers::class)
                ->callTableAction('setPin', $this->cashier, data: ['pin' => $pin])
                ->assertHasTableActionErrors(['pin']));
            $this->assertSame($cashierHash, $this->pinHashOf($this->cashier), "PIN '{$pin}'");
        }

        // The manager clears the cashier's PIN; the QP's stays.
        $this->onPanel($this->acme, $this->manager, fn () => Livewire::test(ListUsers::class)
            ->callTableAction('clearPin', $this->cashier)
            ->assertHasNoTableActionErrors());
        $this->assertNull($this->pinHashOf($this->cashier));
        $this->assertSame($qpHash, $this->pinHashOf($this->qp));

        // The owner sets it again: a new PIN replaces the old one.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ListUsers::class)
            ->callTableAction('setPin', $this->cashier, data: ['pin' => '8642'])
            ->assertHasNoTableActionErrors());
        $this->assertTrue(password_verify('8642', $this->pinHashOf($this->cashier)));
        $this->assertFalse(password_verify('2468', $this->pinHashOf($this->cashier)));
    }

    public function test_SYN_7_manager_cannot_set_owner_or_manager_pin(): void
    {
        $otherManager = $this->makeUser($this->acme, 'manager', 'manager2@acme.example');
        $hashes = [];
        foreach ([$this->owner, $this->manager, $otherManager] as $userId) {
            $hashes[$userId] = self::cheapPinHash('1111');
            $this->fixture()->update('update users set pin_hash = ? where id = ?', [$hashes[$userId], $userId]);
        }

        // On the screen the manager has no PIN actions for an owner or manager, their own row included.
        $this->onPanel($this->acme, $this->manager, function () use ($otherManager) {
            $page = Livewire::test(ListUsers::class)->assertTableActionVisible('setPin', $this->cashier);
            foreach ([$this->owner, $this->manager, $otherManager] as $userId) {
                $page->assertTableActionHidden('setPin', $userId)->assertTableActionHidden('clearPin', $userId);
            }
        });

        // Nor through the service behind it.
        foreach ([$this->owner, $this->manager, $otherManager] as $userId) {
            $this->assertTrue($this->unauthorized($this->manager, fn (UserAdmin $a, User $by) => $a->setPin($userId, '2468', $by)), "setPin {$userId}");
            $this->assertTrue($this->unauthorized($this->manager, fn (UserAdmin $a, User $by) => $a->clearPin($userId, $by)), "clearPin {$userId}");
        }
        // A cashier sets nobody's PIN, not even their own.
        $this->assertTrue($this->unauthorized($this->cashier, fn (UserAdmin $a, User $by) => $a->setPin($this->cashier, '2468', $by)), 'cashier');

        foreach ($hashes as $userId => $hash) {
            $this->assertSame($hash, $this->pinHashOf($userId), "user {$userId}");
        }
        $this->assertNull($this->pinHashOf($this->cashier));
    }
}
