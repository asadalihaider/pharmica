<?php

namespace Tests\Feature\Users;

use App\Filament\Pages\Auth\ChangePassword;
use App\Filament\Pages\Auth\ForgotPassword;
use App\Filament\Pages\Auth\NewPassword;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Mail\PasswordLink;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\StoreProvisioning;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\StorePasswords;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/** Store users' passwords: how short one may be, changing it, and an owner locked out (TEN-4, PRM-1; Q-261, Q-262). */
class PasswordsTest extends TestCase
{
    use AuditFixtures, CostingFixtures, HardeningFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private int $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $this->cashier = $this->makeUser($this->acme, 'cashier', 'sana@acme.example');
    }

    private function passwordIs(int $userId, string $password): bool
    {
        return password_verify($password, (string) $this->fixture()->selectOne('select password_hash from users where id = ?', [$userId])->password_hash);
    }

    private function askLink(string $email): void
    {
        $this->inStore(fn () => app(StorePasswords::class)->sendLink($email));
    }

    /** Runs as a request with nobody signed in would, in the store's tenant transaction. */
    private function inStore(\Closure $do, ?array $tenant = null): mixed
    {
        Auth::forgetGuards();

        return app(TenantTransaction::class)->run(new TenantContext(tenantId: ($tenant ?? $this->acme)['tenant_id'], role: ''), $do);
    }

    /** The token of the last link sent to the address. */
    private function sentToken(string $email): string
    {
        $url = null;
        Mail::assertQueued(PasswordLink::class, function (PasswordLink $mail) use ($email, &$url): bool {
            if (! $mail->hasTo($email)) {
                return false;
            }
            $url = $mail->url;

            return true;
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    public function test_TEN_4_store_password_has_at_least_8_characters(): void
    {
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(CreateUser::class)
            ->fillForm(['email' => 'new@acme.example', 'role' => 'cashier', 'password' => 'short-7'])
            ->call('create')
            ->assertHasFormErrors(['password']));
        $this->assertSame(0, $this->fixture()->table('users')->where('email', 'new@acme.example')->count());

        try {
            app(StoreProvisioning::class)->createTenant('bravo', 'B1', 'owner@bravo.example', 'short-7');
            $this->fail('a store was created with a 7 character password');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('at least 8 characters', $e->getMessage());
        }
        $this->assertNull($this->tenantBySlug('bravo'));
    }

    public function test_PRM_1_user_changes_own_password_with_the_current_one(): void
    {
        $change = fn (string $current, string $new, ?string $again = null) => $this->onPanel($this->acme, $this->cashier, fn () => Livewire::test(ChangePassword::class)
            ->fillForm(['current' => $current, 'password' => $new, 'again' => $again ?? $new])
            ->call('save'));

        $change('wrong-horse', 'New-pass-2026')->assertHasFormErrors(['current']);
        $change('correct-horse', 'short-7')->assertHasFormErrors(['password']);
        $change('correct-horse', 'New-pass-2026', 'New-pass-2027')->assertHasFormErrors(['password']);
        $this->assertTrue($this->passwordIs($this->cashier, 'correct-horse'));

        $change('correct-horse', 'New-pass-2026')->assertHasNoFormErrors();
        $this->assertTrue($this->passwordIs($this->cashier, 'New-pass-2026'));

        // Logged without the password, the wrong attempt too.
        $events = $this->auditEvents($this->acme, 'user.password');
        $this->assertSame(['refused', 'done'], array_map(fn ($e) => $e->outcome, $events));
        $this->assertSame((string) $this->cashier, $events[1]->subject_id);
        $this->assertStringNotContainsString('New-pass-2026', json_encode($events));

        // Every role reaches the page; Netrex support does not.
        $this->assertSame(200, $this->statusFor($this->acme, $this->cashier, '/admin/change-password'));
    }

    public function test_TEN_4_changed_password_ends_the_other_sessions(): void
    {
        $hash = $this->fixture()->selectOne('select password_hash from users where id = ?', [$this->cashier])->password_hash;
        $session = [
            Auth::guard('web')->getName() => $this->cashier,
            'password_hash_web' => Auth::guard('web')->hashPasswordForCookie($hash),
        ];
        $open = function () use ($session): int {
            session()->invalidate();
            Auth::forgetGuards();

            return $this->withSession($session)->get($this->tenantUrl('acme', '/admin/change-password'))->getStatusCode();
        };
        $this->assertSame(200, $open());

        $this->asUser($this->acme, $this->cashier, fn (User $by) => app(StorePasswords::class)->changeOwn($by, 'correct-horse', 'New-pass-2026'));

        $this->assertSame(302, $open());
    }

    public function test_PRM_1_owner_resets_another_users_password(): void
    {
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');
        $this->onPanel($this->acme, $manager, fn () => Livewire::test(ListUsers::class)->assertTableActionHidden('setPassword', $this->cashier));
        try {
            $this->asUser($this->acme, $manager, fn (User $by) => app(StorePasswords::class)->reset($this->cashier, 'New-pass-2026', $by));
            $this->fail('a manager reset a password');
        } catch (AuthorizationException) {
        }

        $this->onPanel($this->acme, $this->owner, function () {
            Livewire::test(ListUsers::class)
                ->assertTableActionHidden('setPassword', $this->owner)
                ->callTableAction('setPassword', $this->cashier, ['password' => 'short-7'])
                ->assertHasTableActionErrors(['password']);
            Livewire::test(ListUsers::class)
                ->callTableAction('setPassword', $this->cashier, ['password' => 'New-pass-2026'])
                ->assertHasNoTableActionErrors();
        });
        $this->assertTrue($this->passwordIs($this->cashier, 'New-pass-2026'));

        $done = array_values(array_filter($this->auditEvents($this->acme, 'user.password'), fn ($e) => $e->outcome === 'done'));
        $this->assertCount(1, $done);
        $this->assertSame([$this->owner, (string) $this->cashier], [(int) $done[0]->actor_user_id, $done[0]->subject_id]);

        // Another store's user is not found.
        $bravo = $this->makeTenant('bravo');
        $other = $this->makeUser($bravo, 'cashier', 'x@bravo.example');
        $this->expectException(UserRefused::class);
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(StorePasswords::class)->reset($other, 'New-pass-2026', $by));
    }

    public function test_PRM_1_only_an_enabled_owner_of_this_store_gets_a_link(): void
    {
        $bravo = $this->makeTenant('bravo');
        $this->makeUser($bravo, 'owner', 'owner@bravo.example');
        $gone = $this->makeUser($this->acme, 'owner', 'gone@acme.example');
        $this->fixture()->update('update users set disabled_at = now() where id = ?', [$gone]);

        // The page answers the same whatever the email is.
        $this->inStore(function () {
            Filament::setCurrentPanel('admin');
            foreach (['nobody@acme.example', 'sana@acme.example', 'gone@acme.example', 'owner@bravo.example', 'owner@acme.example'] as $email) {
                RateLimiter::clear('livewire-rate-limiter:'.sha1(ForgotPassword::class.'|request|127.0.0.1'));
                Livewire::test(ForgotPassword::class)->fillForm(['email' => $email])->call('request')
                    ->assertHasNoFormErrors()
                    ->assertNotified('If that is an owner of this store, a link is on its way.');
            }
        });

        Mail::assertQueuedCount(1);
        Mail::assertQueued(PasswordLink::class, fn (PasswordLink $mail) => $mail->hasTo('owner@acme.example'));
    }

    public function test_PRM_1_link_sets_a_new_password_once_within_60_minutes(): void
    {
        $use = fn (string $token, string $password) => $this->inStore(fn () => app(StorePasswords::class)->useLink($token, $password));
        $refused = function (string $token, string $password, string $reason) use ($use): void {
            try {
                $use($token, $password);
                $this->fail("{$reason}: the link was accepted");
            } catch (UserRefused $e) {
                $this->assertSame($reason, $e->reason);
            }
        };

        $this->askLink('owner@acme.example');
        $token = $this->sentToken('owner@acme.example');
        $refused('nonsense', 'New-pass-2026', 'bad_link');
        $refused($token, 'short-7', 'short_password');

        // It opens nothing in another store.
        $bravo = $this->makeTenant('bravo');
        try {
            $this->inStore(fn () => app(StorePasswords::class)->useLink($token, 'New-pass-2026'), $bravo);
            $this->fail('the link worked in another store');
        } catch (UserRefused $e) {
            $this->assertSame('bad_link', $e->reason);
        }

        $use($token, 'New-pass-2026');
        $this->assertTrue($this->passwordIs($this->owner, 'New-pass-2026'));
        $refused($token, 'Again-pass-2026', 'bad_link');

        $this->askLink('owner@acme.example');
        $late = $this->sentToken('owner@acme.example');
        $this->travel(61)->minutes();
        $refused($late, 'Late-pass-2026', 'bad_link');
        $this->travelBack();

        // A password changed another way, or an account disabled, ends the link too.
        $this->askLink('owner@acme.example');
        $stale = $this->sentToken('owner@acme.example');
        $this->asUser($this->acme, $this->owner, fn (User $by) => app(StorePasswords::class)->changeOwn($by, 'New-pass-2026', 'Newer-pass-2026'));
        $refused($stale, 'Stale-pass-2026', 'bad_link');

        $events = $this->auditEvents($this->acme, 'user.password');
        $this->assertStringNotContainsString('New-pass-2026', json_encode($events));
        $this->assertStringNotContainsString($token, json_encode($events));
    }

    public function test_PRM_1_link_page_opens_from_the_email(): void
    {
        $this->get($this->tenantUrl('acme', '/admin/login'))->assertOk()->assertSee('/admin/password-reset/request');

        $this->askLink('owner@acme.example');
        $url = null;
        Mail::assertQueued(PasswordLink::class, function (PasswordLink $mail) use (&$url) {
            $url = $mail->url;

            return true;
        });
        Auth::forgetGuards();
        $this->assertStringStartsWith($this->tenantUrl('acme', '/admin/password-reset/reset?'), $url);
        $this->get($url)->assertOk()->assertSee('New password');
        $this->get($url.'x')->assertForbidden();

        $token = $this->sentToken('owner@acme.example');
        $this->inStore(function () use ($token) {
            Filament::setCurrentPanel('admin');
            Livewire::test(NewPassword::class, ['token' => $token])
                ->fillForm(['password' => 'New-pass-2026', 'passwordConfirmation' => 'New-pass-2026'])
                ->call('resetPassword')->assertHasNoFormErrors()->assertRedirect();
        });
        $this->assertTrue($this->passwordIs($this->owner, 'New-pass-2026'));
    }

    public function test_PRM_4_support_changes_no_password(): void
    {
        $staff = $this->staffUser();
        $grant = $this->grantSupport($this->acme, $this->owner, allowChanges: true);

        $this->expectException(AuthorizationException::class);
        $this->asStaff($this->acme, $grant, $staff, fn (User $support) => app(StorePasswords::class)->changeOwn($support, 'x', 'New-pass-2026'));
    }

    public function test_PRM_1_owner_names_a_user(): void
    {
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(CreateUser::class)
            ->fillForm(['name' => ' Bilal Khan ', 'email' => 'bilal@acme.example', 'role' => 'cashier', 'password' => 'Bilal-pass-2026'])
            ->call('create')->assertHasNoFormErrors());
        $bilal = $this->fixture()->selectOne("select id, name from users where email = 'bilal@acme.example'");
        $this->assertSame('Bilal Khan', $bilal->name);

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditUser::class, ['record' => $bilal->id])
            ->assertFormSet(['name' => 'Bilal Khan'])
            ->fillForm(['name' => 'Bilal Ahmed'])
            ->call('save')->assertHasNoFormErrors());
        $this->assertSame('Bilal Ahmed', $this->fixture()->selectOne('select name from users where id = ?', [$bilal->id])->name);

        // The owner names themselves too; only their own role stays as it is.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditUser::class, ['record' => $this->owner])
            ->fillForm(['name' => 'Asma'])
            ->call('save')->assertHasNoFormErrors());
        $this->assertSame('Asma', $this->fixture()->selectOne('select name from users where id = ?', [$this->owner])->name);
    }
}
