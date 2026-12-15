<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Sync\ServerMeta;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\DeviceEpoch;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenancyKeysTest extends TestCase
{
    /**
     * The single stated exception to tenant_id-first keys (TEN-3, Q-026).
     * enrolment_codes is not built in this slice; the exception is listed so the
     * check stays correct when it is.
     */
    private const KEY_EXCEPTIONS = ['enrolment_codes' => ['code_hash']];

    /**
     * Supporting tables that are themselves the tenancy (core-tables.md section 2). tenant_keys
     * (slice 7, Q-047) is keyed by tenant_id alone.
     */
    private const SUPPORTING_TABLES = [
        'legal_entities', 'branches', 'tenant_keys',
        'audit_windows', 'role_permissions', 'support_grants', // tenant-level (core-tables.md section 19f, Q-185 to Q-187)
    ];

    private array $acme;

    private array $bravo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->bravo = $this->makeTenant('bravo');

        $echoAndWrite = function (Request $request) {
            $epoch = DeviceEpoch::create(array_merge($request->all(), [
                'device_id' => app(TenantTransaction::class)->current()->deviceId ?? $request->integer('device_id'),
            ]));

            return [
                'context' => (array) app(TenantTransaction::class)->current(),
                'device_tenants' => DB::table('devices')->distinct()->pluck('tenant_id')->all(),
                'written' => DB::table('device_epochs')
                    ->where('install_epoch', $epoch->install_epoch)
                    ->first(['tenant_id', 'legal_entity_id', 'branch_id', 'device_id']),
            ];
        };

        // Test-only routes: this slice ships no endpoints of its own.
        Route::middleware(['web', 'tenant.web'])->post('/_probe/user-write', $echoAndWrite);
        Route::middleware('tenant.device')->post('/_probe/device-write', $echoAndWrite);
    }

    private function hostileIds(): array
    {
        return [
            'tenant_id' => $this->bravo['tenant_id'],
            'legal_entity_id' => $this->bravo['legal_entity_id'],
            'branch_id' => $this->bravo['branch_id'],
            'install_epoch' => 7,
            'public_key' => str_repeat('k', 32),
        ];
    }

    public function test_TEN_3_tenant_id_first_in_every_unique_and_foreign_key(): void
    {
        $tenantOwned = $this->tenantOwnedTables();

        // Unique and primary keys, including unique indexes without a constraint.
        $uniques = $this->fixture()->select(
            "select c.relname as table_name, i.relname as index_name,
                    (select array_to_json(array_agg(a.attname order by k.ord))
                     from unnest(x.indkey) with ordinality as k(attnum, ord)
                     join pg_attribute a on a.attrelid = x.indrelid and a.attnum = k.attnum) as cols
             from pg_index x
             join pg_class c on c.oid = x.indrelid
             join pg_class i on i.oid = x.indexrelid
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and x.indisunique"
        );

        $this->assertNotEmpty($uniques);

        foreach ($uniques as $u) {
            if (! in_array($u->table_name, $tenantOwned, true)) {
                continue;
            }
            $cols = json_decode($u->cols, true);
            if (($cols === (self::KEY_EXCEPTIONS[$u->table_name] ?? null))) {
                continue;
            }
            $this->assertSame('tenant_id', $cols[0], "{$u->table_name}.{$u->index_name} does not start with tenant_id.");
        }

        // Foreign keys from tenant-owned tables to tenant-owned tables (or tenants).
        $fks = $this->fixture()->select(
            "select c.relname as table_name, con.conname, r.relname as referenced,
                    (select array_to_json(array_agg(a.attname order by k.ord))
                     from unnest(con.conkey) with ordinality as k(attnum, ord)
                     join pg_attribute a on a.attrelid = con.conrelid and a.attnum = k.attnum) as cols
             from pg_constraint con
             join pg_class c on c.oid = con.conrelid
             join pg_class r on r.oid = con.confrelid
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and con.contype = 'f'"
        );

        $this->assertNotEmpty($fks);

        foreach ($fks as $fk) {
            if (! in_array($fk->table_name, $tenantOwned, true)) {
                continue;
            }
            if ($fk->referenced !== 'tenants' && ! in_array($fk->referenced, $tenantOwned, true)) {
                continue; // a reference to a global table (catalog) carries no tenant
            }
            $cols = json_decode($fk->cols, true);
            $this->assertSame('tenant_id', $cols[0], "{$fk->table_name}.{$fk->conname} does not start with tenant_id.");
        }
    }

    public function test_TEN_3_every_tenant_owned_table_has_tenancy_columns(): void
    {
        $tables = array_diff($this->tenantOwnedTables(), self::SUPPORTING_TABLES);

        $this->assertContains('users', $tables);
        $this->assertContains('device_tokens', $tables);

        foreach ($tables as $table) {
            foreach (['tenant_id', 'legal_entity_id', 'branch_id'] as $column) {
                $col = $this->fixture()->table('information_schema.columns')
                    ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
                    ->first(['data_type', 'is_nullable']);

                $this->assertNotNull($col, "{$table}.{$column} is missing.");
                $this->assertSame('bigint', $col->data_type, "{$table}.{$column} is not bigint.");
                $this->assertSame('NO', $col->is_nullable, "{$table}.{$column} is nullable.");
            }
        }
    }

    public function test_TEN_3_request_supplied_tenant_and_branch_ids_ignored_for_user(): void
    {
        $this->makeUser($this->acme, 'manager');
        $acmeDevice = $this->makeDevice($this->acme)['device_id'];
        $this->makeDevice($this->bravo);

        $manager = app(TenantTransaction::class)->run(
            new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'),
            fn () => User::query()->firstOrFail(),
        );

        $response = $this->actingAs($manager)
            ->post($this->tenantUrl('acme', '/_probe/user-write'), $this->hostileIds() + ['device_id' => $acmeDevice]);

        $response->assertOk();
        $this->assertSame($this->acme['tenant_id'], $response->json('context.tenantId'));
        $this->assertSame($this->acme['branch_id'], $response->json('context.branchId'));
        $this->assertSame([$this->acme['tenant_id']], $response->json('device_tenants'));
        $this->assertSame([
            'tenant_id' => $this->acme['tenant_id'],
            'legal_entity_id' => $this->acme['legal_entity_id'],
            'branch_id' => $this->acme['branch_id'],
            'device_id' => $acmeDevice,
        ], $response->json('written'));
    }

    public function test_TEN_3_request_supplied_tenant_and_branch_ids_ignored_for_device(): void
    {
        $device = $this->makeDevice($this->acme);
        $this->makeDevice($this->bravo);

        $response = $this->withToken($device['token'])
            ->postJson('/_probe/device-write', $this->hostileIds() + ['device_id' => 999999]);

        $response->assertOk();
        $this->assertSame($this->acme['tenant_id'], $response->json('context.tenantId'));
        $this->assertSame($this->acme['legal_entity_id'], $response->json('context.legalEntityId'));
        $this->assertSame($this->acme['branch_id'], $response->json('context.branchId'));
        $this->assertSame($device['device_id'], $response->json('context.deviceId'));
        $this->assertSame('device', $response->json('context.role'));
        $this->assertSame([$this->acme['tenant_id']], $response->json('device_tenants'));
        $this->assertSame([
            'tenant_id' => $this->acme['tenant_id'],
            'legal_entity_id' => $this->acme['legal_entity_id'],
            'branch_id' => $this->acme['branch_id'],
            'device_id' => $device['device_id'],
        ], $response->json('written'));
    }

    /** The device 401 is a sync-api.yaml Error: server meta, error code and message. Time is frozen, so every 401 is identical. */
    private function unauthenticated(): array
    {
        return ServerMeta::toArray() + ['error' => 'unauthenticated', 'message' => 'Unauthenticated.'];
    }

    public function test_TEN_3_device_token_for_other_tenant_refused(): void
    {
        $this->freezeTime();
        $acmeDevice = $this->makeDevice($this->acme);
        $bravoDevice = $this->makeDevice($this->bravo);

        [, $acmeSecret] = explode('.', $acmeDevice['token']);
        [, $bravoSecret] = explode('.', $bravoDevice['token']);

        $forged = [
            $this->bravo['tenant_id'].'.'.$acmeSecret, // acme's secret presented under bravo's prefix
            $this->acme['tenant_id'].'.'.$bravoSecret, // bravo's secret presented under acme's prefix
        ];

        foreach ($forged as $token) {
            $this->withToken($token)->postJson('/_probe/device-write', $this->hostileIds())
                ->assertStatus(401)
                ->assertExactJson($this->unauthenticated());
        }

        $this->assertSame(0, $this->fixture()->table('device_epochs')->where('install_epoch', 7)->count());
    }

    public function test_TEN_3_malformed_unknown_and_revoked_tokens_get_the_same_401(): void
    {
        $this->freezeTime();
        $revoked = $this->makeDevice($this->acme, 'W2', revoked: true);
        $valid = $this->makeDevice($this->acme, 'W3');

        $tokens = [
            null,
            '',
            'not-a-token',
            $this->acme['tenant_id'].'.short',
            'abc.'.explode('.', $valid['token'])[1],
            $this->acme['tenant_id'].'.'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            $revoked['token'],
        ];

        foreach ($tokens as $token) {
            $request = $token === null ? $this : $this->withToken($token);
            $request->postJson('/_probe/device-write', $this->hostileIds())
                ->assertStatus(401)
                ->assertExactJson($this->unauthenticated());
            $this->flushHeaders();
        }

        $this->withToken($valid['token'])->postJson('/_probe/device-write', $this->hostileIds())->assertOk();
    }

    public function test_TEN_3_model_create_takes_tenancy_from_context(): void
    {
        $acmeDevice = $this->makeDevice($this->acme)['device_id'];

        try {
            DeviceEpoch::create(['device_id' => $acmeDevice, 'install_epoch' => 5, 'public_key' => str_repeat('k', 32)]);
            $this->fail('A tenant-owned row was created without context.');
        } catch (MissingTenantContext) {
            // expected
        }

        $context = new TenantContext(
            tenantId: $this->acme['tenant_id'],
            role: 'manager',
            legalEntityId: $this->acme['legal_entity_id'],
            branchId: $this->acme['branch_id'],
        );

        $epoch = app(TenantTransaction::class)->run($context, function () use ($acmeDevice) {
            $epoch = new DeviceEpoch(['device_id' => $acmeDevice, 'install_epoch' => 6, 'public_key' => str_repeat('k', 32)] + $this->hostileIds());
            $epoch->tenant_id = $this->bravo['tenant_id']; // even direct assignment is overwritten
            $epoch->save();

            return $epoch;
        });

        $this->assertSame($this->acme['tenant_id'], $epoch->tenant_id);
        $this->assertSame(
            ['tenant_id' => $this->acme['tenant_id'], 'legal_entity_id' => $this->acme['legal_entity_id'], 'branch_id' => $this->acme['branch_id']],
            (array) $this->fixture()->table('device_epochs')->where('install_epoch', 6)->first(['tenant_id', 'legal_entity_id', 'branch_id']),
        );
    }
}
