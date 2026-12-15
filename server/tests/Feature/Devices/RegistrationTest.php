<?php

namespace Tests\Feature\Devices;

use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DeviceFixtures;
use Tests\TestCase;

/**
 * POST /devices/register with one-time enrolment codes (SYN-3, SYN-7; sync-api.yaml;
 * core-tables.md devices, device_epochs, enrolment_codes, find_enrolment; Q-023, Q-024,
 * Q-049, Q-050, Q-051, Q-053, Q-056).
 */
class RegistrationTest extends TestCase
{
    use DeviceFixtures;

    private array $acme;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    private function devicesOf(array $tenant): array
    {
        return $this->fixture()->select(
            'select id, tenant_id, legal_entity_id, branch_id, code, current_install_epoch from devices where tenant_id = ? order by id',
            [$tenant['tenant_id']],
        );
    }

    /** A signed sale for the device, sent with its token: proves the token and the epoch's key. */
    private function sendASale(array $device, int $sequence = 1): string
    {
        $product = $this->makeProduct('Brufen '.uniqid());
        $sale = $this->sale($device, $sequence, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]);
        $this->sendSale($device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');

        return $sale['doc_id'];
    }

    public function test_SYN_3_unbound_code_creates_device_with_epoch_1_and_code_w1(): void
    {
        Queue::fake();
        $keypair = sodium_crypto_sign_keypair();
        $code = $this->enrolmentCode($this->acme, $this->manager);

        $response = $this->register($code, $keypair);

        $response->assertOk()
            ->assertJsonPath('device_code', 'W1')
            ->assertJsonPath('install_epoch', 1);

        $devices = $this->devicesOf($this->acme);
        $this->assertCount(1, $devices);
        $this->assertSame($response->json('device_id'), $devices[0]->id);
        $this->assertSame(['W1', 1, $this->acme['branch_id'], $this->acme['legal_entity_id']], [
            $devices[0]->code, $devices[0]->current_install_epoch, $devices[0]->branch_id, $devices[0]->legal_entity_id,
        ]);

        $epochs = $this->fixture()->select(
            "select install_epoch, encode(public_key, 'hex') as public_key, registered_at from device_epochs where tenant_id = ? and device_id = ?",
            [$this->acme['tenant_id'], $devices[0]->id],
        );
        $this->assertCount(1, $epochs);
        $this->assertSame(1, $epochs[0]->install_epoch);
        $this->assertSame(bin2hex(sodium_crypto_sign_publickey($keypair)), $epochs[0]->public_key);
        $this->assertNotNull($epochs[0]->registered_at);

        // The returned token authenticates the device, and the registered key verifies its documents.
        $this->sendASale($this->registered($response, $keypair));
    }

    public function test_SYN_3_new_device_code_is_one_above_highest_ever_issued_in_branch(): void
    {
        $this->makeDevice($this->acme, 'W1');
        $this->makeDevice($this->acme, 'W3');

        // Other branches and other tenants do not count.
        $this->makeDevice($this->makeBranch($this->acme, 'B2'), 'W7');
        $this->makeDevice($this->makeTenant('globex'), 'W9');

        $response = $this->register($this->enrolmentCode($this->acme, $this->manager), sodium_crypto_sign_keypair());

        $response->assertOk()->assertJsonPath('device_code', 'W4')->assertJsonPath('install_epoch', 1);

        $codes = array_map(fn ($d) => $d->code, array_filter(
            $this->devicesOf($this->acme),
            fn ($d) => $d->branch_id === $this->acme['branch_id'],
        ));
        $this->assertSame(['W1', 'W3', 'W4'], array_values($codes));

        // The next one continues from there.
        $this->register($this->enrolmentCode($this->acme, $this->manager), sodium_crypto_sign_keypair())
            ->assertOk()->assertJsonPath('device_code', 'W5');
    }

    public function test_SYN_3_concurrent_unbound_registrations_get_distinct_codes(): void
    {
        $this->makeDevice($this->acme, 'W1');
        $first = $this->enrolmentCode($this->acme, $this->manager);
        $second = $this->enrolmentCode($this->acme, $this->manager);

        // Each registration holds its transaction open after inserting the device, so the two overlap.
        $this->slowInserts('devices');

        try {
            [$childStatus, $parentStatus] = $this->concurrently(
                fn () => $this->register($first, sodium_crypto_sign_keypair(), '10.0.0.1')->getStatusCode(),
                fn () => $this->register($second, sodium_crypto_sign_keypair(), '10.0.0.2')->getStatusCode(),
            );
        } finally {
            $this->dropSlowInserts('devices');
        }

        $this->assertSame([200, 200], [$childStatus, $parentStatus]);
        $codes = array_map(fn ($d) => $d->code, $this->devicesOf($this->acme));
        sort($codes);
        $this->assertSame(['W1', 'W2', 'W3'], $codes);
    }

    public function test_SYN_3_bound_code_gives_same_device_next_epoch_and_revokes_old_token(): void
    {
        Queue::fake();
        $old = $this->makeDevice($this->acme, 'W3');
        $this->sendASale($old);

        $keypair = sodium_crypto_sign_keypair();
        $response = $this->register($this->enrolmentCode($this->acme, $this->manager, $old['device_id']), $keypair);

        $response->assertOk()
            ->assertJsonPath('device_id', $old['device_id'])
            ->assertJsonPath('device_code', 'W3')
            ->assertJsonPath('install_epoch', 2);

        $devices = $this->devicesOf($this->acme);
        $this->assertCount(1, $devices);
        $this->assertSame(2, $devices[0]->current_install_epoch);

        $epochs = $this->fixture()->select(
            "select install_epoch, encode(public_key, 'hex') as public_key from device_epochs where device_id = ? order by install_epoch",
            [$old['device_id']],
        );
        $this->assertSame([1, 2], array_map(fn ($e) => $e->install_epoch, $epochs));
        $this->assertSame(bin2hex(sodium_crypto_sign_publickey($keypair)), $epochs[1]->public_key);

        // The previous epoch's token no longer works; the new one does.
        $this->send($old, [$this->item($old, $this->sale($old, 2, [$this->saleLine(1, 1, 1)]))])
            ->assertStatus(401);
        $new = $this->registered($response, $keypair);
        $this->assertNotSame($old['token'], $new['token']);
        $this->sendASale($new);

        $this->assertNotNull($this->fixture()->selectOne(
            'select revoked_at from device_tokens where device_id = ? and install_epoch = 1',
            [$old['device_id']],
        )->revoked_at);

        // A third install gets epoch 3.
        $this->register($this->enrolmentCode($this->acme, $this->manager, $old['device_id']), sodium_crypto_sign_keypair())
            ->assertOk()->assertJsonPath('install_epoch', 3)->assertJsonPath('device_code', 'W3');
    }

    public function test_SYN_3_register_response_carries_branch_code_device_code_and_epoch(): void
    {
        $b2 = $this->makeBranch($this->acme, 'B2');
        $this->makeDevice($b2, 'W2');

        $response = $this->register($this->enrolmentCode($this->acme, $this->manager, branchId: $b2['branch_id']), sodium_crypto_sign_keypair());

        $response->assertOk()
            ->assertJsonPath('branch_code', 'B2')
            ->assertJsonPath('device_code', 'W3')
            ->assertJsonPath('install_epoch', 1)
            ->assertJsonPath('server_epoch', 1);
        $this->assertServerMeta($response);
        $this->assertIsInt($response->json('device_id'));
        $this->assertGreaterThanOrEqual(1, $response->json('device_id'));
        $this->assertIsString($response->json('device_token'));
        // Q-030 token format: {tenant_id}.{32 random bytes, base64url}.
        $this->assertMatchesRegularExpression('/^'.$this->acme['tenant_id'].'\.[A-Za-z0-9_-]{43}$/', $response->json('device_token'));
    }

    public function test_SYN_3_tenant_and_branch_come_from_code_not_request(): void
    {
        Queue::fake();
        $b2 = $this->makeBranch($this->acme, 'B2');
        $globex = $this->makeTenant('globex');
        $keypair = sodium_crypto_sign_keypair();
        $code = $this->enrolmentCode($this->acme, $this->manager, branchId: $b2['branch_id']);

        // Another tenant's host, header and query parameters name globex; only the code counts.
        $query = http_build_query(['tenant_id' => $globex['tenant_id'], 'branch_id' => $globex['branch_id'], 'tenant' => 'globex']);
        $response = $this->withHeaders(['X-Tenant' => 'globex', 'X-Tenant-Id' => (string) $globex['tenant_id']])
            ->postJson($this->tenantUrl('globex', '/api/v1/devices/register?'.$query), [
                'enrolment_code' => $code,
                'public_key' => self::b64url(sodium_crypto_sign_publickey($keypair)),
            ]);

        $response->assertOk()->assertJsonPath('branch_code', 'B2');

        $device = $this->fixture()->selectOne('select tenant_id, legal_entity_id, branch_id from devices where id = ?', [$response->json('device_id')]);
        $this->assertSame([$this->acme['tenant_id'], $this->acme['legal_entity_id'], $b2['branch_id']], [
            $device->tenant_id, $device->legal_entity_id, $device->branch_id,
        ]);
        $this->assertSame([], $this->devicesOf($globex));

        $token = $this->fixture()->selectOne('select tenant_id, branch_id from device_tokens where device_id = ?', [$response->json('device_id')]);
        $this->assertSame([$this->acme['tenant_id'], $b2['branch_id']], [$token->tenant_id, $token->branch_id]);
    }

    public function test_SYN_3_documents_signed_under_earlier_epoch_still_verify_after_reenrolment(): void
    {
        Queue::fake();
        $product = $this->makeProduct();
        $firstKeys = sodium_crypto_sign_keypair();
        $epoch1 = $this->registered($this->register($this->enrolmentCode($this->acme, $this->manager), $firstKeys), $firstKeys);

        // Signed under epoch 1 but not yet sent when the counter is reinstalled.
        $held = $this->sale($epoch1, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 2)]);

        $secondKeys = sodium_crypto_sign_keypair();
        $epoch2 = $this->registered(
            $this->register($this->enrolmentCode($this->acme, $this->manager, $epoch1['device_id']), $secondKeys),
            $secondKeys,
        );
        $this->assertSame([$epoch1['device_id'], 2], [$epoch2['device_id'], $epoch2['install_epoch']]);

        // The restore re-send arrives with the epoch-2 token and still verifies against epoch 1's key.
        $this->send($epoch2, [$this->item($epoch1, $held)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged');

        // Epoch 2's own documents restart at sequence 1 and verify against the new key.
        $this->send($epoch2, [$this->item($epoch2, $this->sale($epoch2, 1, [$this->saleLine($product['product_id'], $product['pack_id'], 1)]))])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged');

        $this->assertSame(
            [[1, 1], [2, 1]],
            array_map(fn ($r) => [$r->install_epoch, $r->device_sequence], $this->fixture()->select(
                'select install_epoch, device_sequence from inbox order by install_epoch',
            )),
        );
    }

    /** Calls lock_branch_for_device_code as the app role in acme's tenant transaction; returns the error, if any. */
    private function lockBranchAsAcme(int $branchId, ?callable $whileLocked = null): ?QueryException
    {
        try {
            app(TenantTransaction::class)->run(
                new TenantContext(tenantId: $this->acme['tenant_id'], role: 'manager'),
                function () use ($branchId, $whileLocked) {
                    DB::select('select lock_branch_for_device_code(?::bigint)', [$branchId]);
                    if ($whileLocked !== null) {
                        $whileLocked();
                    }
                },
            );
        } catch (QueryException $e) {
            return $e;
        }

        return null;
    }

    public function test_SYN_3_lock_function_refuses_other_tenants_branch(): void
    {
        $bravo = $this->makeTenant('bravo');

        // The function exists as contracted: SECURITY DEFINER, owned by the owner role,
        // fixed search_path, EXECUTE for the application role only (core-tables.md, Q-056).
        $fn = $this->fixture()->selectOne(
            "select p.prosecdef, pg_get_userbyid(p.proowner) as owner, p.proconfig::text as config, p.proacl::text as acl
             from pg_proc p join pg_namespace n on n.oid = p.pronamespace
             where n.nspname = 'public' and p.proname = 'lock_branch_for_device_code'",
        );
        $this->assertNotNull($fn, 'lock_branch_for_device_code does not exist.');
        $this->assertTrue($fn->prosecdef);
        $this->assertSame('pharmica_owner', $fn->owner);
        $this->assertStringContainsString('search_path=', (string) $fn->config);
        $this->assertNotNull($fn->acl, 'EXECUTE must not be left to PUBLIC');
        $this->assertDoesNotMatchRegularExpression('/(^|[{,])=X/', $fn->acl, 'PUBLIC must not have EXECUTE');
        $this->assertStringContainsString('pharmica_app=X', $fn->acl);

        // No UPDATE grant on branches (Q-056) but on its code, which the owner may rename (Q-164).
        $this->assertFalse(DB::selectOne("select has_table_privilege('branches', 'UPDATE') as u")->u);
        $this->assertTrue(DB::selectOne("select has_column_privilege('branches', 'code', 'UPDATE') as u")->u);
        foreach (['tenant_id', 'legal_entity_id', 'id'] as $column) {
            $this->assertFalse(DB::selectOne("select has_column_privilege('branches', ?, 'UPDATE') as u", [$column])->u, $column);
        }

        // Acme's own branch: the call succeeds and the row stays locked until the transaction ends.
        $lockedElsewhere = null;
        $error = $this->lockBranchAsAcme($this->acme['branch_id'], function () use (&$lockedElsewhere) {
            try {
                $this->fixture()->select('select 1 from branches where id = ? for update nowait', [$this->acme['branch_id']]);
                $lockedElsewhere = false;
            } catch (QueryException $e) {
                $lockedElsewhere = str_contains($e->getMessage(), '55P03'); // lock_not_available
            }
        });
        $this->assertNull($error, 'Locking the tenant\'s own branch failed: '.$error?->getMessage());
        $this->assertTrue($lockedElsewhere, 'The branch row was not locked FOR UPDATE.');

        // Another tenant's branch, and a branch id that does not exist, raise an error.
        $missing = $this->fixture()->selectOne('select coalesce(max(id), 0) + 1000 as id from branches')->id;
        foreach (['bravo\'s branch' => $bravo['branch_id'], 'nonexistent branch' => $missing] as $case => $branchId) {
            $error = $this->lockBranchAsAcme($branchId);
            $this->assertNotNull($error, "lock_branch_for_device_code accepted {$case}.");
            $this->assertStringNotContainsString('42883', $error->getMessage(), $case); // undefined_function
        }
    }

    public function test_SYN_7_enrolment_code_is_single_use(): void
    {
        $code = $this->enrolmentCode($this->acme, $this->manager);

        $this->register($code, sodium_crypto_sign_keypair())->assertOk();
        $this->assertError($this->register($code, sodium_crypto_sign_keypair()), 422);

        $this->assertCount(1, $this->devicesOf($this->acme));
        $this->assertSame(1, $this->fixture()->table('device_epochs')->count());
        $this->assertSame(1, $this->fixture()->table('device_tokens')->count());
        $this->assertNotNull($this->enrolmentRows()[0]->used_at);
    }

    public function test_SYN_7_expired_or_unknown_code_returns_422(): void
    {
        $this->assertError($this->register($this->unknownCode(), sodium_crypto_sign_keypair()), 422);

        $expired = $this->enrolmentCode($this->acme, $this->manager);
        $this->fixture()->update("update enrolment_codes set expires_at = now() - interval '1 second'");
        $this->assertError($this->register($expired, sodium_crypto_sign_keypair()), 422);

        // A code bound to a device that has expired does not re-enrol it either.
        $device = $this->makeDevice($this->acme, 'W1');
        $bound = $this->enrolmentCode($this->acme, $this->manager, $device['device_id']);
        $this->fixture()->update("update enrolment_codes set expires_at = now() - interval '1 second' where device_id is not null");
        $this->assertError($this->register($bound, sodium_crypto_sign_keypair()), 422);

        $this->assertCount(1, $this->devicesOf($this->acme));
        $this->assertSame(1, $this->fixture()->table('device_epochs')->count());
        $this->assertSame(1, $this->fixture()->selectOne('select current_install_epoch from devices')->current_install_epoch);
        $this->assertSame(0, $this->fixture()->table('enrolment_codes')->whereNotNull('used_at')->count());
    }

    public function test_SYN_7_concurrent_claims_of_one_code_register_once(): void
    {
        $code = $this->enrolmentCode($this->acme, $this->manager);

        // Each registration holds its transaction open after inserting the epoch, so the claims overlap.
        $this->slowInserts('device_epochs');

        try {
            $statuses = $this->concurrently(
                fn () => $this->register($code, sodium_crypto_sign_keypair(), '10.0.0.1')->getStatusCode(),
                fn () => $this->register($code, sodium_crypto_sign_keypair(), '10.0.0.2')->getStatusCode(),
            );
        } finally {
            $this->dropSlowInserts('device_epochs');
        }

        sort($statuses);
        $this->assertSame([200, 422], $statuses);
        $this->assertCount(1, $this->devicesOf($this->acme));
        $this->assertSame(1, $this->fixture()->table('device_epochs')->count());
        $this->assertSame(1, $this->fixture()->table('device_tokens')->count());
    }

    public function test_SYN_7_registration_rate_limited_per_ip(): void
    {
        // 10 attempts per IP address per minute (Q-053); each attempt uses a different code.
        for ($i = 1; $i <= 10; $i++) {
            $this->assertError($this->register($this->unknownCode(), sodium_crypto_sign_keypair(), '10.1.1.1'), 422);
        }

        $this->assertError($this->register($this->unknownCode(), sodium_crypto_sign_keypair(), '10.1.1.1'), 429);

        // Even a valid code is refused from that address, and it stays unused.
        $code = $this->enrolmentCode($this->acme, $this->manager);
        $this->assertError($this->register($code, sodium_crypto_sign_keypair(), '10.1.1.1'), 429);
        $this->assertNull($this->enrolmentRows()[0]->used_at);

        // Another address is not limited.
        $this->register($code, sodium_crypto_sign_keypair(), '10.1.1.2')->assertOk();
    }

    public function test_SYN_7_registration_rate_limited_per_code(): void
    {
        // 5 attempts per code per 15 minutes (Q-053), counted across addresses.
        $code = $this->unknownCode();
        for ($i = 1; $i <= 5; $i++) {
            $this->assertError($this->register($code, sodium_crypto_sign_keypair(), "10.2.0.{$i}"), 422);
        }

        $this->assertError($this->register($code, sodium_crypto_sign_keypair(), '10.2.0.6'), 429);

        // Another code is not limited by it.
        $this->register($this->enrolmentCode($this->acme, $this->manager), sodium_crypto_sign_keypair(), '10.2.0.7')->assertOk();
    }

    public function test_SYN_7_enrolment_code_stored_only_as_peppered_hash(): void
    {
        $code = $this->enrolmentCode($this->acme, $this->manager);
        $this->assertSame(8, strlen($code));

        $row = $this->fixture()->selectOne(
            "select encode(code_hash, 'hex') as hash, length(code_hash) as len, to_jsonb(e)::text as everything from enrolment_codes e",
        );
        $this->assertSame(32, $row->len);

        // Not a plain SHA-256 of the code in any letter case: a pepper is mixed in.
        foreach ([$code, strtoupper($code), strtolower($code)] as $variant) {
            $this->assertNotSame(hash('sha256', $variant), $row->hash);
        }

        // The code appears nowhere in the row.
        $this->assertStringNotContainsStringIgnoringCase($code, $row->everything);

        // Without the pepper the code cannot be looked up.
        $this->assertSame([], DB::select("select * from find_enrolment(decode(?, 'hex'))", [hash('sha256', $code)]));

        // With it, registration finds the code.
        $this->register($code, sodium_crypto_sign_keypair())->assertOk();
    }

    public function test_SYN_7_find_enrolment_returns_only_tenant_and_code_id(): void
    {
        $this->enrolmentCode($this->acme, $this->manager);
        $row = $this->fixture()->selectOne("select id, tenant_id, encode(code_hash, 'hex') as hash from enrolment_codes");

        // As the application role, with no tenant context: the table itself shows nothing (TEN-2).
        $this->assertSame(0, DB::selectOne('select count(*) as n from enrolment_codes')->n);

        $found = DB::select("select * from find_enrolment(decode(?, 'hex'))", [$row->hash]);
        $this->assertCount(1, $found);
        $this->assertSame(['tenant_id' => $row->tenant_id, 'enrolment_code_id' => $row->id], (array) $found[0]);

        // Nothing for an unknown hash, a used code or an expired code.
        $this->assertSame([], DB::select("select * from find_enrolment(decode(?, 'hex'))", [bin2hex(random_bytes(32))]));
        $this->fixture()->update('update enrolment_codes set used_at = now()');
        $this->assertSame([], DB::select("select * from find_enrolment(decode(?, 'hex'))", [$row->hash]));
        $this->fixture()->update("update enrolment_codes set used_at = null, expires_at = now() - interval '1 second'");
        $this->assertSame([], DB::select("select * from find_enrolment(decode(?, 'hex'))", [$row->hash]));

        // SECURITY DEFINER, owned by the owner role, fixed search_path, EXECUTE for the application role only.
        $fn = $this->fixture()->selectOne(
            "select p.prosecdef, pg_get_userbyid(p.proowner) as owner, p.proconfig::text as config, p.proacl::text as acl
             from pg_proc p join pg_namespace n on n.oid = p.pronamespace
             where n.nspname = 'public' and p.proname = 'find_enrolment'",
        );
        $this->assertNotNull($fn);
        $this->assertTrue($fn->prosecdef);
        $this->assertSame('pharmica_owner', $fn->owner);
        $this->assertStringContainsString('search_path=', (string) $fn->config);
        $this->assertNotNull($fn->acl, 'EXECUTE must not be left to PUBLIC');
        $this->assertDoesNotMatchRegularExpression('/(^|[{,])=X/', $fn->acl, 'PUBLIC must not have EXECUTE');
        $this->assertStringContainsString('pharmica_app=X', $fn->acl);
    }

    public function test_SYN_7_malformed_register_request_returns_400(): void
    {
        $code = $this->enrolmentCode($this->acme, $this->manager);
        $key = self::b64url(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $url = '/api/v1/devices/register';

        $malformed = [
            'empty object' => [],
            'missing public key' => ['enrolment_code' => $code],
            'code too short' => ['enrolment_code' => substr($code, 0, 7), 'public_key' => $key],
            'code not a string' => ['enrolment_code' => 12345678, 'public_key' => $key],
            'key not base64url' => ['enrolment_code' => $code, 'public_key' => strtr($key, '-_', '+/').'=='],
            'key not 32 bytes' => ['enrolment_code' => $code, 'public_key' => self::b64url(random_bytes(31))],
            'unknown field' => ['enrolment_code' => $code, 'public_key' => $key, 'tenant_id' => $this->acme['tenant_id']],
        ];

        foreach ($malformed as $name => $body) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson($url, $body);
            $this->assertSame(400, $response->getStatusCode(), $name);
            $this->assertError($response, 400);
        }

        $notJson = $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"enrolment_code":');
        $this->assertError($notJson, 400);

        // None of them used the code.
        $this->assertNull($this->enrolmentRows()[0]->used_at);
        $this->assertSame([], $this->devicesOf($this->acme));
        $this->register($code, sodium_crypto_sign_keypair())->assertOk();
    }
}
