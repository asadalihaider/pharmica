<?php

namespace Tests\Feature\Users;

use App\Modules\Promotions\PromoCodes;
use App\Modules\Reports\Reports;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\SupportAccess;
use App\Modules\Support\SupportSessions;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\UserAdmin;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 15: support access (PRM-1, PRM-4, AUD-1; Q-187; core-tables.md section 19f `staff_users`
 * and `support_grants`).
 *
 * Netrex staff are global accounts made by operator commands. A staff member signs in on a store's
 * login page only while the owner's grant is active, and then acts as the store's one `support`
 * user, read-only unless the grant allows changes. Every sign-in, page view and change names the
 * staff member in the audit trail; the owner sees the grants on the Support access page (Q-188).
 */
class SupportAccessTest extends TestCase
{
    use AuditFixtures, CostingFixtures, DeviceFixtures, HardeningFixtures, ProfileFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private const APP_SECRET = 'JBSWY3DPEHPK3PXP';

    private int $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->staff = $this->staffUser();
    }

    /** The status of a GET as the staff member under the grant, in a fresh session. */
    private function staffStatus(int $grantId, string $path): int
    {
        return $this->staffGet($grantId, $path)->getStatusCode();
    }

    private function staffGet(int $grantId, string $path): TestResponse
    {
        session()->invalidate();
        Auth::forgetGuards();

        return $this->withSession([
            Auth::guard('web')->getName() => (int) $this->supportUserOf($this->acme)->id,
            SupportSessions::SESSION_STAFF => $this->staff,
            SupportSessions::SESSION_GRANT => $grantId,
        ])->get($this->tenantUrl('acme', $path));
    }

    public function test_PRM_4_staff_account_created_by_operator_command(): void
    {
        [$exit] = $this->runCommand('staff:create', ['--email' => 'sara@netrex.example', '--name' => 'Sara', '--role' => 'super_admin', '--password' => 'Sara-pass-123']);
        $this->assertSame(0, $exit);
        $row = $this->fixture()->selectOne("select * from staff_users where email = 'sara@netrex.example'");
        $this->assertSame(['Sara', 'super_admin', null], [$row->name, $row->role, $row->disabled_at]);
        $this->assertTrue(password_verify('Sara-pass-123', $row->password_hash));

        foreach ([
            ['--email' => 'sara@netrex.example', '--name' => 'Again', '--role' => 'support', '--password' => 'Sara-pass-123'],
            ['--email' => 'omar@netrex.example', '--name' => 'Omar', '--role' => 'owner', '--password' => 'Omar-pass-123'],
        ] as $arguments) {
            [$exit] = $this->runCommand('staff:create', $arguments);
            $this->assertSame(1, $exit, json_encode($arguments));
        }

        [$exit] = $this->runCommand('staff:disable', ['--email' => 'sara@netrex.example']);
        $this->assertSame(0, $exit);
        $this->assertNotNull($this->fixture()->selectOne("select disabled_at from staff_users where email = 'sara@netrex.example'")->disabled_at);

        // The application role cannot make or change staff accounts.
        foreach (["insert into staff_users (email, name, password_hash, role, created_at) values ('x@y', 'x', 'x', 'support', now())", 'update staff_users set disabled_at = null'] as $sql) {
            try {
                app(TenantTransaction::class)->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: 'owner'), fn () => DB::statement($sql));
                $this->fail("The application role ran: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    public function test_PRM_4_staff_cannot_sign_in_without_grant(): void
    {
        $this->assertLoginRefused($this->submitLogin('acme', 'ali@netrex.example', 'staff-pass-1'));

        // A grant in another store does not open this one.
        $bravo = $this->makeTenant('bravo');
        $this->grantSupport($bravo, $this->makeUser($bravo, 'owner'));
        $this->assertLoginRefused($this->submitLogin('acme', 'ali@netrex.example', 'staff-pass-1'));

        [$refusal] = $this->auditEvents($this->acme, 'sign_in');
        $this->assertSame(['refused', $this->staff], [$refusal->outcome, (int) $refusal->staff_user_id]);
        $this->assertNotEmpty($refusal->reason);
    }

    public function test_PRM_4_owner_grants_time_limited_access(): void
    {
        foreach ([0, 169] as $hours) {
            try {
                $this->grantSupport($this->acme, $this->owner, $hours);
                $this->fail("{$hours} hours was accepted");
            } catch (\InvalidArgumentException) {
            }
        }

        $grantId = $this->grantSupport($this->acme, $this->owner, 4);
        $grant = $this->fixture()->selectOne('select *, extract(epoch from ends_at - granted_at) as seconds from support_grants where id = ?', [$grantId]);
        $this->assertSame([14400, false, 'printer setup', null], [(int) $grant->seconds, (bool) $grant->allow_changes, $grant->reason, $grant->ended_at]);
        $this->assertSame($this->owner, (int) $grant->granted_by_user_id);

        $support = $this->supportUserOf($this->acme);
        $this->assertNotNull($support, 'the first grant creates the support user');
        $this->assertNull($support->pin_hash);
        $this->grantSupport($this->acme, $this->owner, 1);
        $this->assertSame(1, (int) $this->fixture()->selectOne("select count(*) as n from users where role = 'support'")->n, 'one support user per store');

        $this->giveAppCode($this->staff);
        $this->assertLoggedIn($this->submitLogin('acme', 'ali@netrex.example', 'staff-pass-1', $this->appCode()), (int) $support->id);
        $this->assertSame($this->staff, session(SupportSessions::SESSION_STAFF));

        $grantEvents = $this->auditEvents($this->acme, 'support.grant');
        $this->assertCount(2, $grantEvents);
        $this->assertSame(['hours' => 4, 'allow_changes' => false], array_intersect_key($this->decoded($grantEvents[0]->after), ['hours' => 0, 'allow_changes' => 0]));
        [$signIn] = $this->auditEvents($this->acme, 'sign_in');
        $this->assertSame(['done', $this->staff, (int) $support->id], [$signIn->outcome, (int) $signIn->staff_user_id, (int) $signIn->actor_user_id]);

        // A disabled staff member cannot use the grant.
        $this->fixture()->update('update staff_users set disabled_at = now() where id = ?', [$this->staff]);
        $this->assertLoginRefused($this->submitLogin('acme', 'ali@netrex.example', 'staff-pass-1'));
    }

    private function giveAppCode(int $staffId): void
    {
        $this->fixture()->update('update staff_users set app_code_secret = ? where id = ?', [Crypt::encryptString(self::APP_SECRET), $staffId]);
    }

    private function appCode(): string
    {
        return app(AppAuthentication::class)->getCurrentCode(Staff::query()->findOrFail($this->staff), self::APP_SECRET);
    }

    /** Signing in to a store asks for the authenticator code too, as the Netrex panel does (Q-263). */
    public function test_PRM_4_staff_sign_in_to_a_store_needs_the_app_code(): void
    {
        $this->grantSupport($this->acme, $this->owner);
        $support = $this->supportUserOf($this->acme);
        $signIn = fn (?string $code = null) => $this->submitLogin('acme', 'ali@netrex.example', 'staff-pass-1', $code);

        // No authenticator set up yet: told to do so on the Netrex panel.
        $this->assertLoginRefused($response = $signIn());
        $this->assertStringContainsString('Netrex panel', $response->getContent());

        $this->giveAppCode($this->staff);
        $this->assertLoginRefused($response = $signIn());
        $this->assertStringContainsString('Authenticator code', $response->getContent(), 'the password alone asks for the code');
        $this->assertLoginRefused($signIn('000000'));

        $code = $this->appCode();
        $this->assertLoggedIn($signIn($code), (int) $support->id);
        $this->assertLoginRefused($signIn($code), 'a code works once');

        // The wrong code is in the trail like a wrong password; being asked for one is not.
        $events = $this->auditEvents($this->acme, 'sign_in');
        $this->assertSame(
            ['no authenticator code set up', 'wrong authenticator code', null, 'wrong authenticator code'],
            array_map(fn ($e) => $e->reason, $events),
        );
        $this->assertSame([$this->staff], array_values(array_unique(array_map(fn ($e) => (int) $e->staff_user_id, $events))));
    }

    public function test_PRM_4_read_only_grant_refuses_changes(): void
    {
        $grantId = $this->grantSupport($this->acme, $this->owner, allowChanges: false);

        $this->assertIsArray($this->asStaff($this->acme, $grantId, $this->staff, fn (User $support) => app(Reports::class)->dues($support)), 'support may read');

        try {
            $this->asStaff($this->acme, $grantId, $this->staff, fn (User $support) => app(PromoCodes::class)->create($support, 'EID10', 10, 5000, '2026-12-01', '2026-12-31', true));
            $this->fail('A read-only grant made a change.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('read-only transaction', $e->getMessage());
            $refused = $e;
        }

        // The screen says so, and it is not logged as an error: nothing is wrong with the server.
        Log::spy();
        $handler = app(ExceptionHandler::class);
        $handler->report($refused);
        Log::shouldNotHaveReceived('error');
        $request = Request::create('/livewire/update', 'POST');
        $request->headers->set('X-Livewire', '1');
        $this->assertSame(423, $handler->render($request, $refused)->getStatusCode());
        $this->assertStringContainsString('read-only', Filament::getPanel('admin')->getErrorNotifications()[423]['title']);

        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from promo_codes')->n);
    }

    /** The same over HTTP, as the browser sends it: the page gets the status its message is for. */
    public function test_PRM_4_read_only_save_on_a_screen_answers_423(): void
    {
        $grantId = $this->grantSupport($this->acme, $this->owner, allowChanges: false);
        $html = (string) $this->staffGet($grantId, '/admin/suppliers/create')->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found);
        $snapshot = collect($found[1])->map(fn (string $s) => html_entity_decode($s))->first(fn (string $s) => str_contains($s, 'create-supplier') || str_contains($s, 'CreateSupplier'));

        $answer = $this->withHeaders(['X-Livewire' => '1'])->postJson($this->tenantUrl('acme', Livewire::getUpdateUri()), [
            'components' => [['snapshot' => $snapshot, 'updates' => ['data.name' => 'Premier Agency'], 'calls' => [['path' => '', 'method' => 'create', 'params' => []]]]],
        ]);

        $answer->assertStatus(423);
        $this->assertSame(0, (int) $this->fixture()->selectOne("select count(*) as n from suppliers where name = 'Premier Agency'")->n);
    }

    public function test_PRM_4_allow_changes_grant_permits_changes(): void
    {
        $grantId = $this->grantSupport($this->acme, $this->owner, allowChanges: true);

        $this->asStaff($this->acme, $grantId, $this->staff, fn (User $support) => app(PromoCodes::class)->create($support, 'EID10', 10, 5000, '2026-12-01', '2026-12-31', true));
        $this->assertSame(1, (int) $this->fixture()->selectOne('select count(*) as n from promo_codes')->n);

        [$event] = $this->auditEvents($this->acme, 'promo_code.create');
        $this->assertSame(
            ['done', (int) $this->supportUserOf($this->acme)->id, $this->staff],
            [$event->outcome, (int) $event->actor_user_id, (int) $event->staff_user_id],
        );
    }

    public function test_PRM_4_ended_or_expired_grant_ends_session(): void
    {
        $grantId = $this->grantSupport($this->acme, $this->owner);
        $this->assertSame(200, $this->staffStatus($grantId, '/admin/daily-report'));

        $this->asUser($this->acme, $this->owner, fn (User $owner) => app(SupportAccess::class)->end($grantId, $owner));
        $response = $this->staffGet($grantId, '/admin/daily-report');
        $response->assertRedirect();
        $this->assertStringContainsString('/admin/login', (string) $response->headers->get('Location'));
        $this->assertFalse(Auth::check());
        [$ended] = $this->auditEvents($this->acme, 'support.end');
        $this->assertSame($this->owner, (int) $ended->actor_user_id);

        // Ending twice is refused; the end time is set once.
        try {
            $this->asUser($this->acme, $this->owner, fn (User $owner) => app(SupportAccess::class)->end($grantId, $owner));
            $this->fail('A grant was ended twice.');
        } catch (\InvalidArgumentException) {
        }

        // An expired grant: the same.
        $expired = $this->grantSupport($this->acme, $this->owner, 1);
        $this->fixture()->update("update support_grants set granted_at = now() - interval '2 hours', ends_at = now() - interval '1 hour' where id = ?", [$expired]);
        $this->staffGet($expired, '/admin/daily-report')->assertRedirect();
        $this->assertFalse(Auth::check());

        try {
            $this->asStaff($this->acme, $expired, $this->staff, fn () => null);
            $this->fail('An expired grant was entered.');
        } catch (AuthorizationException) {
        }
    }

    public function test_PRM_4_support_activity_audited_owner_sees_grants_only(): void
    {
        $grantId = $this->grantSupport($this->acme, $this->owner);
        $this->staffGet($grantId, '/admin/daily-report')->assertOk();

        [$view] = $this->auditEvents($this->acme, 'support.page_view');
        $this->assertSame([$this->staff, 'done'], [(int) $view->staff_user_id, $view->outcome]);
        $this->assertSame('/admin/daily-report', $this->decoded($view->after)['path'] ?? null);

        // The owner sees the grant, not the pages or changes (Q-188).
        $text = $this->pageText($this->acme, $this->owner, '/admin/support-access');
        $this->assertStringContainsString('printer setup', $text);
        $this->assertStringContainsString('Read-only', $text);
        $this->assertStringNotContainsString('/admin/daily-report', $text);
        $this->assertStringNotContainsString('Ali (Netrex)', $text);
    }

    public function test_PRM_4_support_cannot_open_owner_only_screens(): void
    {
        $grantId = $this->grantSupport($this->acme, $this->owner, allowChanges: true);

        foreach (['/admin/store-settings', '/admin/permissions', '/admin/support-access', '/admin/users/create'] as $path) { // the audit trail has no screen (Q-188)
            $this->assertSame(403, $this->staffStatus($grantId, $path), $path);
        }
        foreach (['/admin/daily-report', '/admin/stock', '/admin/customers'] as $path) {
            $this->assertSame(200, $this->staffStatus($grantId, $path), $path);
        }
    }

    public function test_PRM_4_support_user_hidden_from_users_and_counters(): void
    {
        $this->grantSupport($this->acme, $this->owner);
        $support = $this->supportUserOf($this->acme);

        $this->assertStringNotContainsString($support->email, $this->pageText($this->acme, $this->owner, '/admin/users'));

        // Even with a PIN forced in, it is never sent to a counter.
        $this->fixture()->update('update users set pin_hash = ? where id = ?', [self::cheapPinHash('1234'), $support->id]);
        $device = $this->makeDevice($this->acme);
        $cashiers = $this->state($device)->assertOk()->json('changes.cashiers');
        $this->assertNotContains((int) $support->id, array_map(fn ($c) => (int) $c['user_id'], $cashiers));

        // It cannot sign in itself, and its role cannot be changed.
        $this->assertLoginRefused($this->submitLogin('acme', $support->email, 'anything'));
        try {
            $this->asUser($this->acme, $this->owner, fn (User $owner) => app(UserAdmin::class)->changeRole((int) $support->id, 'owner', $owner));
            $this->fail('The support user was given a role.');
        } catch (UserRefused $e) {
            $this->assertSame('unknown_user', $e->reason, 'the support user is not one of the store\'s users');
        }
        $this->assertSame('support', $this->supportUserOf($this->acme)->role);
    }

    public function test_PRM_4_only_owner_grants_support_access(): void
    {
        $manager = $this->makeUser($this->acme, 'manager');
        $this->assertSame(403, $this->statusFor($this->acme, $manager, '/admin/support-access'));

        try {
            $this->grantSupport($this->acme, $manager);
            $this->fail('A manager granted support access.');
        } catch (AuthorizationException) {
        }
        $this->assertSame('refused', $this->auditEvents($this->acme, 'support.grant')[0]->outcome);

        $grantId = $this->grantSupport($this->acme, $this->owner);
        try {
            $this->asUser($this->acme, $manager, fn (User $m) => app(SupportAccess::class)->end($grantId, $m));
            $this->fail('A manager ended support access.');
        } catch (AuthorizationException) {
        }
        $this->assertNull($this->fixture()->selectOne('select ended_at from support_grants where id = ?', [$grantId])->ended_at);
    }
}
