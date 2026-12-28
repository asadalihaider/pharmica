<?php

namespace Tests\Feature\Support;

use App\Filament\Netrex\Pages\Auth\Login;
use App\Modules\Support\Models\Staff;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\NetrexFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 23: where Netrex staff sign in to their own panel, and how (PRM-4, Q-254; core-tables.md
 * section 19f "The Netrex panel").
 */
class NetrexPanelTest extends TestCase
{
    use AuditFixtures, CostingFixtures, NetrexFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
    }

    public function test_PRM_4_panel_only_on_the_netrex_host(): void
    {
        $this->netrexGet(null, '/login')->assertOk();
        $this->netrexGet(null, '/stores')->assertRedirect($this->netrexUrl('/login'));
        $this->netrexGet($this->superAdmin(), '/stores')->assertOk();

        $this->get($this->tenantUrl('acme', '/stores'))->assertNotFound();
        $this->get('http://'.config('tenancy.product_domain').'/stores')->assertNotFound();
        $this->get($this->netrexUrl('/admin/login'))->assertNotFound();
    }

    public function test_PRM_4_slug_netrex_is_reserved(): void
    {
        [$exit, $output] = $this->createTenantCommand('netrex', 'B1', 'o@netrex.example');
        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('reserved', $output);
        $this->assertNull($this->tenantBySlug('netrex'));

        // Even a row with that slug would not open a store on the panel's address.
        $this->makeTenant('netrex');
        $this->get($this->netrexUrl('/admin/login'))->assertNotFound();
    }

    public function test_PRM_4_sign_in_needs_password_then_app_code(): void
    {
        $sana = $this->superAdmin();
        $code = fn (): string => app(AppAuthentication::class)->getCurrentCode($sana, self::APP_SECRET);
        Filament::setCurrentPanel('netrex');

        Livewire::test(Login::class)->fillForm(['email' => $sana->email, 'password' => 'wrong-pass-1'])
            ->call('authenticate')->assertHasFormErrors(['email']);
        $this->assertFalse(Auth::guard('staff')->check());

        $login = Livewire::test(Login::class)->fillForm(['email' => $sana->email, 'password' => 'staff-pass-1'])->call('authenticate');
        $this->assertFalse(Auth::guard('staff')->check(), 'the password alone does not sign in');

        $login->fillForm(['app' => ['code' => '000000']], 'multiFactorChallengeForm')->call('authenticate');
        $this->assertFalse(Auth::guard('staff')->check(), 'a wrong code does not sign in');

        $login->fillForm(['app' => ['code' => $code()]], 'multiFactorChallengeForm')->call('authenticate')->assertHasNoFormErrors();
        $this->assertSame($sana->id, Auth::guard('staff')->id());
    }

    /** A wrong app code is logged like a wrong password (Q-263). */
    public function test_PRM_4_wrong_app_code_is_logged(): void
    {
        $sana = $this->superAdmin();
        Filament::setCurrentPanel('netrex');
        Log::spy();

        $login = Livewire::test(Login::class)->fillForm(['email' => $sana->email, 'password' => 'staff-pass-1'])->call('authenticate');
        Log::shouldNotHaveReceived('warning');

        $login->fillForm(['app' => ['code' => '000000']], 'multiFactorChallengeForm')->call('authenticate');
        Log::shouldHaveReceived('warning')->once()->with('Netrex panel sign-in failed', ['staff_user_id' => $sana->id, 'email' => $sana->email, 'reason' => 'wrong authenticator code']);
        $this->assertFalse(Auth::guard('staff')->check());
    }

    /** The form post of a real browser reaches the panel: Livewire's route is not a store's. */
    public function test_PRM_4_sign_in_form_posts_on_the_netrex_host(): void
    {
        $ali = $this->staffUser();
        $html = $this->netrexGet(null, '/login')->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])->map(fn (string $s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn (string $s) => str_contains($s, 'Login') || str_contains($s, 'login'));
        $this->assertNotNull($snapshot);

        $response = $this->withHeaders(['X-Livewire' => '1'])->postJson($this->netrexUrl(app('livewire')->getUpdateUri()), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.email' => 'ali@netrex.example', 'data.password' => 'staff-pass-1'],
                'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
            ]],
        ])->assertOk();

        $this->assertNotEmpty($response->json('components.0.effects.redirect'));
        $this->assertSame($ali, Auth::guard('staff')->id());
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_PRM_4_staff_without_a_code_can_only_set_one_up(): void
    {
        $ali = Staff::query()->findOrFail($this->staffUser());

        // The home page only forwards to the first screen.
        foreach (['/stores', '/linking', '/audit-trail'] as $path) {
            $response = $this->netrexGet($ali, $path);
            $response->assertRedirect();
            $this->assertStringContainsString('/multi-factor-authentication/set-up', (string) $response->headers->get('Location'), $path);
        }
        $this->netrexGet($ali, '/multi-factor-authentication/set-up')->assertOk();
    }

    public function test_PRM_4_disabled_staff_session_ends(): void
    {
        $ali = $this->supportStaff();
        $this->netrexGet($ali, '/stores')->assertOk();

        $this->fixture()->update('update staff_users set disabled_at = now() where id = ?', [$ali->id]);
        $this->netrexGet($ali, '/stores')->assertRedirect($this->netrexUrl('/login'));
        $this->assertFalse(Auth::guard('staff')->check());

        Filament::setCurrentPanel('netrex');
        Livewire::test(Login::class)->fillForm(['email' => $ali->email, 'password' => 'staff-pass-1'])
            ->call('authenticate')->assertHasFormErrors(['email']);
    }

    public function test_PRM_4_store_user_cannot_enter_the_panel(): void
    {
        session()->invalidate();
        Auth::forgetGuards();
        $this->withSession([Auth::guard('web')->getName() => $this->owner])
            ->get($this->netrexUrl('/stores'))->assertRedirect($this->netrexUrl('/login'));

        Filament::setCurrentPanel('netrex');
        Livewire::test(Login::class)->fillForm(['email' => 'owner@acme.example', 'password' => 'correct-horse'])
            ->call('authenticate')->assertHasFormErrors(['email']);
    }

    public function test_PRM_4_staff_session_does_not_open_a_store(): void
    {
        $sana = $this->superAdmin();
        $this->grantSupport($this->acme, $this->owner);

        session()->invalidate();
        Auth::forgetGuards();
        $this->withSession([Auth::guard('staff')->getName() => $sana->id])
            ->get($this->tenantUrl('acme', '/admin'))->assertRedirect($this->tenantUrl('acme', '/admin/login'));
    }

    public function test_PRM_4_app_code_secret_is_stored_encrypted(): void
    {
        $id = $this->staffUser();
        Staff::query()->findOrFail($id)->saveAppAuthenticationSecret(self::APP_SECRET);

        $stored = $this->staffRow($id)->app_code_secret;
        $this->assertStringNotContainsString(self::APP_SECRET, $stored);
        $this->assertSame(self::APP_SECRET, Crypt::decryptString($stored));
        $this->assertSame(self::APP_SECRET, Staff::query()->findOrFail($id)->getAppAuthenticationSecret());
    }

    public function test_PRM_4_reset_code_needs_a_super_admin(): void
    {
        $sana = $this->superAdmin();
        $ali = $this->supportStaff();

        $this->artisan('staff:reset-code', ['--email' => $ali->email, '--staff' => $ali->email])->assertFailed();
        $this->artisan('staff:reset-code', ['--email' => $ali->email])->assertFailed();
        $this->assertNotNull($this->staffRow($ali->id)->app_code_secret);

        $this->artisan('staff:reset-code', ['--email' => 'nobody@netrex.example', '--staff' => $sana->email])->assertFailed();
        $this->artisan('staff:reset-code', ['--email' => $ali->email, '--staff' => $sana->email])->assertSuccessful();
        $this->assertNull($this->staffRow($ali->id)->app_code_secret);
    }
}
