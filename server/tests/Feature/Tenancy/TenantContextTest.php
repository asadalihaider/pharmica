<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\DeviceEpoch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Support\ProbeJob;
use Tests\TestCase;

class TenantContextTest extends TestCase
{
    private array $acme;

    private array $bravo;

    private int $acmeDevice;

    protected function setUp(): void
    {
        parent::setUp();

        ProbeJob::$seen = [];

        $this->acme = $this->makeTenant('acme');
        $this->bravo = $this->makeTenant('bravo');
        $this->makeUser($this->acme, 'manager');
        $this->acmeDevice = $this->makeDevice($this->acme)['device_id'];
        $this->makeDevice($this->bravo);

        // Test-only routes: this slice ships no endpoints of its own.
        Route::middleware(['web', 'tenant.web'])->group(function () {
            Route::get('/_probe/context', fn () => [
                'tenant' => DB::selectOne("select current_setting('app.tenant_id', true) as v")->v,
                'role' => DB::selectOne("select current_setting('app.user_role', true) as v")->v,
                'level' => DB::transactionLevel(),
                'xact_1' => DB::selectOne('select pg_current_xact_id()::text as v')->v,
                'xact_2' => DB::selectOne('select pg_current_xact_id()::text as v')->v,
            ]);

            Route::post('/_probe/epoch/{epoch}', function (int $epoch) {
                DB::table('devices')->value('id'); // a read before the write, same transaction
                DeviceEpoch::create(['device_id' => $this->acmeDevice, 'install_epoch' => $epoch, 'public_key' => str_repeat('k', 32)]);

                if ($epoch === 13) {
                    throw new RuntimeException('fails after writing');
                }

                return ['ok' => true];
            });
        });
    }

    private function acmeManager(): User
    {
        return app(TenantTransaction::class)->run(
            new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'),
            fn () => User::query()->firstOrFail(),
        );
    }

    private function epochExists(int $epoch): bool
    {
        return $this->fixture()->table('device_epochs')->where('install_epoch', $epoch)->exists();
    }

    public function test_TEN_2_request_runs_in_one_transaction_with_tenant_and_role_set(): void
    {
        $response = $this->actingAs($this->acmeManager())->get($this->tenantUrl('acme', '/_probe/context'));

        $response->assertOk();
        $this->assertSame((string) $this->acme['tenant_id'], $response->json('tenant'));
        $this->assertSame('manager', $response->json('role'));
        $this->assertSame(1, $response->json('level'));
        $this->assertSame($response->json('xact_1'), $response->json('xact_2'));
    }

    public function test_TEN_2_failed_request_rolls_back_all_writes(): void
    {
        $this->actingAs($this->acmeManager())->post($this->tenantUrl('acme', '/_probe/epoch/12'))->assertOk();
        $this->assertTrue($this->epochExists(12), 'A successful request commits its writes.');

        $this->actingAs($this->acmeManager())->post($this->tenantUrl('acme', '/_probe/epoch/13'))->assertStatus(500);
        $this->assertFalse($this->epochExists(13), 'A failed request left a write behind.');
    }

    public function test_TEN_2_context_does_not_outlive_the_request_transaction(): void
    {
        $this->actingAs($this->acmeManager())->get($this->tenantUrl('acme', '/_probe/context'))->assertOk();

        $this->assertSame(0, DB::transactionLevel());
        $this->assertNull(app(TenantTransaction::class)->current());
        $this->assertContains(DB::selectOne("select current_setting('app.tenant_id', true) as v")->v, ['', null]);
        $this->assertContains(DB::selectOne("select current_setting('app.user_role', true) as v")->v, ['', null]);
        $this->assertSame([], DB::select('select id from devices'));
    }

    public function test_TEN_2_job_runs_in_tenant_transaction(): void
    {
        app(TenantTransaction::class)->run(
            new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'),
            fn () => ProbeJob::dispatch('a')->afterCommit(),
        );

        $this->assertArrayHasKey('a', ProbeJob::$seen);
        $this->assertSame((string) $this->acme['tenant_id'], ProbeJob::$seen['a']['tenant']);
        $this->assertSame('manager', ProbeJob::$seen['a']['role']);
        $this->assertSame(1, ProbeJob::$seen['a']['level']);
        $this->assertSame([$this->acme['tenant_id']], ProbeJob::$seen['a']['device_tenants']);
    }

    public function test_TEN_2_job_context_never_leaks_between_jobs(): void
    {
        $tx = app(TenantTransaction::class);

        $tx->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'), fn () => ProbeJob::dispatch('a')->afterCommit());
        $tx->run(new TenantContext(tenantId: $this->bravo['tenant_id'], role: 'device'), fn () => ProbeJob::dispatch('b')->afterCommit());
        $tx->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: 'cashier'), fn () => ProbeJob::dispatch('c')->afterCommit());

        $this->assertSame([$this->acme['tenant_id']], ProbeJob::$seen['a']['device_tenants']);
        $this->assertSame([$this->bravo['tenant_id']], ProbeJob::$seen['b']['device_tenants']);
        $this->assertSame('device', ProbeJob::$seen['b']['role']);
        $this->assertSame([$this->acme['tenant_id']], ProbeJob::$seen['c']['device_tenants']);
        $this->assertSame('cashier', ProbeJob::$seen['c']['role']);

        $this->assertNull($tx->current());
        $this->assertContains(DB::selectOne("select current_setting('app.tenant_id', true) as v")->v, ['', null]);
        $this->assertSame([], DB::select('select id from devices'));
    }

    public function test_TEN_2_job_without_tenant_context_fails_closed(): void
    {
        try {
            ProbeJob::dispatch('orphan');
            $this->fail('A job dispatched without tenant context ran.');
        } catch (MissingTenantContext) {
            // expected
        }

        $this->assertArrayNotHasKey('orphan', ProbeJob::$seen);
    }
}
