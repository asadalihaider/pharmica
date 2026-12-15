<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Drives the real Filament login form over HTTP: the page request, then the
 * Livewire update request that submits it, both on the tenant's subdomain.
 */
class SubdomainLoginTest extends TestCase
{
    private array $acme;

    private array $bravo;

    private int $acmeUserId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->bravo = $this->makeTenant('bravo');
        $this->acmeUserId = $this->makeUser($this->acme, 'owner', 'owner@acme.example', 'acme-password');
        $this->makeUser($this->bravo, 'owner', 'owner@bravo.example', 'bravo-password');
    }

    private function submitLogin(string $slug, string $email, string $password): TestResponse
    {
        $page = $this->get($this->tenantUrl($slug, '/admin/login'));
        $page->assertOk();
        $html = $page->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn (string $s) => in_array(json_decode($s, true)['memo']['name'] ?? '', ['Filament\\Auth\\Pages\\Login', 'App\\Filament\\Pages\\Auth\\Login'], true)); // the store's login page (PRM-4)
        $this->assertNotNull($snapshot, 'Login component not found on the page.');

        // The custom update route registered with the tenant middleware (AppServiceProvider).
        $updatePath = app('livewire')->getUpdateUri();

        return $this->withHeaders(['X-Livewire' => '1'])->postJson($this->tenantUrl($slug, $updatePath), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.email' => $email, 'data.password' => $password],
                'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
            ]],
        ]);
    }

    public function test_TEN_4_user_logs_in_on_own_tenant_subdomain(): void
    {
        $response = $this->submitLogin('acme', 'owner@acme.example', 'acme-password');

        $response->assertOk();
        $this->assertNotEmpty($response->json('components.0.effects.redirect'), 'Login did not redirect.');
        $this->assertTrue(Auth::check());
        $this->assertSame($this->acmeUserId, Auth::id());
    }

    public function test_TEN_4_user_refused_on_other_tenant_subdomain(): void
    {
        // acme's owner, correct password, on bravo's subdomain.
        $response = $this->submitLogin('bravo', 'owner@acme.example', 'acme-password');

        $response->assertOk(); // Livewire answers with the form and its validation error
        $this->assertNull($response->json('components.0.effects.redirect'));
        $this->assertFalse(Auth::check());

        $errors = json_decode($response->json('components.0.snapshot'), true)['memo']['errors'] ?? [];
        $this->assertArrayHasKey('data.email', $errors, 'Refused as bad credentials: the user does not exist on this subdomain.');

        // bravo's own owner still logs in on bravo.
        $this->submitLogin('bravo', 'owner@bravo.example', 'bravo-password');
        $this->assertTrue(Auth::check());
    }

    public function test_TEN_4_session_from_one_subdomain_refused_on_another(): void
    {
        $sessionKey = Auth::guard('web')->getName();

        // A session that holds acme's user id, replayed on bravo's subdomain:
        // the user is invisible under bravo's row-level security.
        $this->withSession([$sessionKey => $this->acmeUserId])
            ->get($this->tenantUrl('bravo', '/admin'))
            ->assertRedirect($this->tenantUrl('bravo', '/admin/login'));
        $this->assertFalse(Auth::check());

        // The same session on acme's own subdomain is accepted.
        Auth::forgetGuards();
        $this->withSession([$sessionKey => $this->acmeUserId])
            ->get($this->tenantUrl('acme', '/admin'))
            ->assertOk();
    }

    public function test_TEN_4_user_model_from_another_tenant_refused_by_app_check(): void
    {
        // The application wall: a user object from acme already on the guard
        // (no database lookup) is still refused on bravo's subdomain.
        $acmeUser = (new User)->forceFill([
            'id' => $this->acmeUserId,
            'tenant_id' => $this->acme['tenant_id'],
            'legal_entity_id' => $this->acme['legal_entity_id'],
            'branch_id' => $this->acme['branch_id'],
            'role' => 'owner',
        ]);
        $acmeUser->exists = true;

        $this->actingAs($acmeUser)->get($this->tenantUrl('bravo', '/admin'))->assertForbidden();
        $this->assertFalse(Auth::check());
    }

    public function test_TEN_4_unknown_subdomain_refused(): void
    {
        $this->get($this->tenantUrl('nobody', '/admin/login'))->assertNotFound();
        $this->get('http://'.config('tenancy.product_domain').'/admin/login')->assertNotFound();
        $this->get('http://acme.other-domain.test/admin/login')->assertNotFound();
        $this->get($this->tenantUrl('a.acme', '/admin/login'))->assertNotFound();
    }
}
