<?php

namespace Tests;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Every test runs against real PostgreSQL. The code under test connects as the
 * non-owner application role (pharmica_app) with row-level security on (TEN-1).
 *
 * Fixtures are written through a separate superuser connection (pgsql_fixture),
 * which exists only in tests: tenants, users and devices have no create flow
 * in this slice, and the application role has no INSERT grant on them.
 */
abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.pgsql_fixture', [
            'driver' => 'pgsql',
            'url' => env('DB_FIXTURE_URL', 'pgsql://'.env('USER').'@127.0.0.1:5432/pharmica_test'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
        ]);

        $user = DB::selectOne('select current_user as u')->u;

        if ($user !== 'pharmica_app') {
            throw new RuntimeException("Tests must connect as pharmica_app, not {$user}.");
        }
    }

    protected function tearDown(): void
    {
        // The global catalog keeps the suspense product and the rule versions its migrations seeded.
        $tables = $this->fixture()->table('pg_tables')
            ->where('schemaname', 'public')
            ->whereNotIn('tablename', ['migrations', 'products', 'concepts', 'rule_versions'])
            ->pluck('tablename')
            ->map(fn (string $t) => '"'.$t.'"')
            ->implode(', ');

        if ($tables !== '') {
            $this->fixture()->statement("TRUNCATE {$tables} RESTART IDENTITY CASCADE");
        }

        $this->fixture()->delete('delete from products where not is_suspense');
        $this->fixture()->delete('delete from concepts');
        $this->fixture()->delete("delete from rule_versions where code not in ('PB_DR_2007', 'PB_DRAFT_2026')");
        $this->fixture()->update("update rule_versions set in_force_from = '2026-12-11' where code = 'PB_DR_2007' and in_force_from is null");

        DB::disconnect('pgsql_fixture');

        parent::tearDown();
    }

    protected function fixture(): Connection
    {
        return DB::connection('pgsql_fixture');
    }

    /**
     * The email of an enabled Netrex super admin for operator commands' `--staff` (Q-193, Q-197),
     * created on first use.
     */
    protected function operatorStaff(): string
    {
        $email = 'operator@netrex.example';

        if ($this->fixture()->selectOne('select 1 as x from staff_users where email = ?', [$email]) === null) {
            $this->fixture()->insert(
                "insert into staff_users (email, name, password_hash, role, created_at) values (?, 'Operator (Netrex)', ?, 'super_admin', now())",
                [$email, bcrypt('operator-pass-1')],
            );
        }

        return $email;
    }

    /**
     * @return array{tenant_id: int, legal_entity_id: int, branch_id: int, slug: string}
     */
    protected function makeTenant(string $slug): array
    {
        $db = $this->fixture();
        // tenants.name (Q-146) once the column exists: "Acme Pharmacy" for slug "acme".
        $tenantId = $this->tenantsHaveName()
            ? $db->selectOne('insert into tenants (slug, name) values (?, ?) returning id', [$slug, self::storeNameFor($slug)])->id
            : $db->selectOne('insert into tenants (slug) values (?) returning id', [$slug])->id;
        $legalEntityId = $db->selectOne('insert into legal_entities (tenant_id) values (?) returning id', [$tenantId])->id;
        $branchId = $db->selectOne(
            'insert into branches (tenant_id, legal_entity_id, code) values (?, ?, ?) returning id',
            [$tenantId, $legalEntityId, 'B1'],
        )->id;

        return ['tenant_id' => $tenantId, 'legal_entity_id' => $legalEntityId, 'branch_id' => $branchId, 'slug' => $slug];
    }

    /** The store name makeTenant gives a tenant (Q-146). */
    protected static function storeNameFor(string $slug): string
    {
        return ucwords(str_replace('-', ' ', $slug)).' Pharmacy';
    }

    private function tenantsHaveName(): bool
    {
        return $this->fixture()->selectOne(
            "select exists (select 1 from information_schema.columns
             where table_schema = 'public' and table_name = 'tenants' and column_name = 'name') as present",
        )->present;
    }

    protected function makeUser(array $tenant, string $role = 'manager', ?string $email = null, string $password = 'correct-horse'): int
    {
        return $this->fixture()->selectOne(
            'insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role)
             values (?, ?, ?, ?, ?, ?) returning id',
            [
                $tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'],
                $email ?? "{$role}@{$tenant['slug']}.example", bcrypt($password), $role,
            ],
        )->id;
    }

    /**
     * Creates a device with epoch 1 and a device token in the agreed format
     * {tenant_id}.{32 random bytes, base64url} (Q-030).
     *
     * The epoch's public key is a real Ed25519 key; its secret key is returned for signing.
     *
     * @return array{device_id: int, token: string, secret_key: string, install_epoch: int}
     */
    protected function makeDevice(array $tenant, string $code = 'W1', bool $revoked = false): array
    {
        $keypair = sodium_crypto_sign_keypair();

        $db = $this->fixture();
        $deviceId = $db->selectOne(
            'insert into devices (tenant_id, legal_entity_id, branch_id, code, current_install_epoch)
             values (?, ?, ?, ?, 1) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $code],
        )->id;

        $db->insert(
            "insert into device_epochs (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, public_key, registered_at)
             values (?, ?, ?, ?, 1, decode(?, 'hex'), now())",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $deviceId, bin2hex(sodium_crypto_sign_publickey($keypair))],
        );

        $token = $tenant['tenant_id'].'.'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $db->insert(
            "insert into device_tokens (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, token_hash, revoked_at)
             values (?, ?, ?, ?, 1, decode(?, 'hex'), ?)",
            [
                $tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $deviceId,
                hash('sha256', $token), $revoked ? now() : null,
            ],
        );

        return [
            'device_id' => $deviceId,
            'token' => $token,
            'secret_key' => sodium_crypto_sign_secretkey($keypair),
            'install_epoch' => 1,
        ];
    }

    protected function tenantUrl(string $slug, string $path = '/'): string
    {
        return 'http://'.$slug.'.'.config('tenancy.product_domain').$path;
    }

    /**
     * Tables that carry tenant_id, from the live catalog.
     *
     * @return list<string>
     */
    protected function tenantOwnedTables(): array
    {
        return $this->fixture()->table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('column_name', 'tenant_id')
            ->orderBy('table_name')
            ->pluck('table_name')
            ->all();
    }
}
