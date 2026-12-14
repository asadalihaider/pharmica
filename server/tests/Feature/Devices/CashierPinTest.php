<?php

namespace Tests\Feature\Devices;

use Illuminate\Testing\TestResponse;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\TestCase;

/**
 * Cashier PINs for unlocking the POS offline (SYN-7; core-tables.md users.pin_hash and
 * change_xid; sync-api.yaml StateChanges.cashiers and CashierItem; Q-079). `users:set-pin
 * {tenant} {email}` stores an Argon2id PHC string from PHP's password_hash for a 4 to 6 digit
 * PIN. /sync/state lists the users of the device's branch with a PIN as
 * {user_id, name (the email), role (users.role, Q-088), pin_hash}, re-sent when the user row
 * changes.
 */
class CashierPinTest extends TestCase
{
    use DeviceFixtures, HardeningFixtures;

    private array $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
    }

    /** @return array<int, array{name: string, pin_hash: string}> cashiers in the response by user ID; each item has exactly the contract keys */
    private function cashiersOf(TestResponse $response): array
    {
        $this->assertArrayHasKey('cashiers', $response->json('changes'), 'StateChanges carries cashiers');
        $cashiers = [];
        foreach ($response->json('changes.cashiers') as $item) {
            $keys = array_keys($item);
            sort($keys);
            $this->assertSame(['name', 'photo', 'pin_hash', 'role', 'user_id'], $keys);
            $cashiers[$item['user_id']] = ['name' => $item['name'], 'pin_hash' => $item['pin_hash']];
        }
        ksort($cashiers);

        return $cashiers;
    }

    /** @return array<int, string> the role of each cashier in the response, by user ID */
    private function rolesOf(TestResponse $response): array
    {
        $this->cashiersOf($response);
        $roles = array_column($response->json('changes.cashiers'), 'role', 'user_id');
        ksort($roles);

        return $roles;
    }

    private function storePinHash(int $userId, string $pin): string
    {
        $hash = self::cheapPinHash($pin);
        $this->fixture()->update('update users set pin_hash = ? where id = ?', [$hash, $userId]);

        return $hash;
    }

    public function test_SYN_7_set_pin_stores_argon2id_hash(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier', 'sana@acme.example');
        $before = $this->fixture()->selectOne('select password_hash from users where id = ?', [$cashier])->password_hash;
        // The same email in another tenant is a different user.
        $globex = $this->makeTenant('globex');
        $theirs = $this->makeUser($globex, 'cashier', 'sana@acme.example');
        $this->assertNull($this->pinHashOf($cashier));

        [$exit, $output] = $this->setPin($this->acme, 'sana@acme.example', '4821');

        $this->assertSame(0, $exit, "users:set-pin failed: {$output}");
        $this->assertStringNotContainsString('4821', $output, 'the PIN is not echoed');
        $hash = $this->pinHashOf($cashier);
        $this->assertNotNull($hash);
        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertSame('argon2id', password_get_info($hash)['algoName']);
        $this->assertTrue(password_verify('4821', $hash));
        $this->assertFalse(password_verify('4822', $hash));

        // Only that user changed: not the other tenant's, not the password.
        $this->assertNull($this->pinHashOf($theirs));
        $this->assertSame($before, $this->fixture()->selectOne('select password_hash from users where id = ?', [$cashier])->password_hash);

        // 6 digits, and a leading zero, are kept as typed; a new PIN replaces the old one.
        [$exit] = $this->setPin($this->acme, 'sana@acme.example', '009137');
        $this->assertSame(0, $exit);
        $hash = $this->pinHashOf($cashier);
        $this->assertTrue(password_verify('009137', $hash));
        $this->assertFalse(password_verify('9137', $hash));
        $this->assertFalse(password_verify('4821', $hash));
    }

    public function test_SYN_7_set_pin_rejects_bad_pin(): void
    {
        $cashier = $this->makeUser($this->acme, 'cashier', 'imran@acme.example');
        $globex = $this->makeTenant('globex');
        $this->makeUser($globex, 'cashier', 'only@globex.example');

        foreach (['123', '1234567', '12a4', '', ' 1234', '1234 ', '12.4', '-123', '١٢٣٤'] as $pin) {
            [$exit] = $this->setPin($this->acme, 'imran@acme.example', $pin);
            $this->assertNotSame(0, $exit, "PIN '{$pin}' was accepted");
            $this->assertNull($this->pinHashOf($cashier), "PIN '{$pin}' stored a hash");
        }

        // An unknown email, or a user of another tenant, is refused.
        [$exit] = $this->setPin($this->acme, 'nobody@acme.example', '1234');
        $this->assertNotSame(0, $exit);
        [$exit] = $this->setPin($this->acme, 'only@globex.example', '1234');
        $this->assertNotSame(0, $exit);
        $this->assertSame(0, $this->fixture()->table('users')->whereNotNull('pin_hash')->count());

        // A good PIN then works.
        [$exit, $output] = $this->setPin($this->acme, 'imran@acme.example', '2468');
        $this->assertSame(0, $exit, $output);
        $this->assertTrue(password_verify('2468', $this->pinHashOf($cashier)));
    }

    public function test_SYN_7_state_lists_branch_cashiers_with_pin(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $sana = $this->makeUser($this->acme, 'cashier', 'sana@acme.example');
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');
        $noPin = $this->makeUser($this->acme, 'cashier', 'nopin@acme.example');
        $sanaHash = $this->storePinHash($sana, '2468');
        $managerHash = $this->storePinHash($manager, '0421');

        // A user of another branch, and of another tenant, are not listed.
        $b2 = $this->makeBranch($this->acme, 'B2');
        $this->storePinHash($this->makeUser($b2, 'cashier', 'b2@acme.example'), '1357');
        $globex = $this->makeTenant('globex');
        $this->storePinHash($this->makeUser($globex, 'cashier', 'g@globex.example'), '1357');

        $response = $this->state($device);

        $response->assertOk()->assertJsonPath('full', true);
        $this->assertSame([
            $sana => ['name' => 'sana@acme.example', 'pin_hash' => $sanaHash],
            $manager => ['name' => 'manager@acme.example', 'pin_hash' => $managerHash],
        ], $this->cashiersOf($response));
        $this->assertArrayNotHasKey($noPin, $this->cashiersOf($response));
        $this->assertTrue(password_verify('2468', $this->cashiersOf($response)[$sana]['pin_hash']));
    }

    public function test_SYN_7_cashier_resent_after_pin_change(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $sana = $this->makeUser($this->acme, 'cashier', 'sana@acme.example');
        $imran = $this->makeUser($this->acme, 'cashier', 'imran@acme.example');
        $this->storePinHash($sana, '2468');
        $imranHash = $this->storePinHash($imran, '1357');

        $full = $this->state($device);
        $full->assertOk();
        $this->assertSame([$sana, $imran], array_keys($this->cashiersOf($full)));

        // Nothing changed: an incremental pull lists no cashier.
        $quiet = $this->state($device, $full->json('cursor'));
        $quiet->assertOk()->assertJsonPath('full', false);
        $this->assertSame([], $this->cashiersOf($quiet));

        // Sana's PIN changes: only she is re-sent, with the new hash.
        [$exit, $output] = $this->setPin($this->acme, 'sana@acme.example', '8642');
        $this->assertSame(0, $exit, $output);
        $changed = $this->state($device, $quiet->json('cursor'));
        $changed->assertOk();
        $cashiers = $this->cashiersOf($changed);
        $this->assertSame([$sana], array_keys($cashiers));
        $this->assertSame($this->pinHashOf($sana), $cashiers[$sana]['pin_hash']);
        $this->assertTrue(password_verify('8642', $cashiers[$sana]['pin_hash']));

        // A user who gets a first PIN appears in the next pull.
        $new = $this->makeUser($this->acme, 'cashier', 'new@acme.example');
        $this->assertSame([], $this->cashiersOf($this->state($device, $changed->json('cursor'))->assertOk()));
        [$exit] = $this->setPin($this->acme, 'new@acme.example', '1111');
        $this->assertSame(0, $exit);
        $afterNew = $this->state($device, $changed->json('cursor'));
        $this->assertSame([$new], array_keys($this->cashiersOf($afterNew->assertOk())));
        $this->assertSame($imranHash, $this->pinHashOf($imran));

        // users.change_xid: xid8, not null, indexed with tenant_id first, and set by a trigger.
        $db = $this->fixture();
        $column = $db->selectOne(
            "select format_type(a.atttypid, a.atttypmod) as type, a.attnotnull as not_null
             from pg_attribute a where a.attrelid = 'users'::regclass and a.attname = 'change_xid' and not a.attisdropped",
        );
        $this->assertNotNull($column, 'users.change_xid');
        $this->assertSame(['xid8', true], [$column->type, $column->not_null]);
        $index = $db->selectOne("select indexdef from pg_indexes where schemaname = 'public' and tablename = 'users' and indexdef like '%change_xid%'");
        $this->assertNotNull($index, 'index on users.change_xid');
        $this->assertMatchesRegularExpression('/\(tenant_id, change_xid\)/', $index->indexdef);

        $db->beginTransaction();
        $db->update("update users set pin_hash = ?, change_xid = '1'::xid8 where id = ?", [self::cheapPinHash('9999'), $imran]);
        $xid = $db->selectOne('select pg_current_xact_id()::text as x')->x;
        $db->commit();
        $this->assertSame($xid, $db->selectOne('select change_xid::text as x from users where id = ?', [$imran])->x);
    }

    public function test_SYN_7_cashiers_carry_role(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $manager = $this->makeUser($this->acme, 'manager', 'manager@acme.example');
        $qp = $this->makeUser($this->acme, 'qp', 'qp@acme.example');
        $cashier = $this->makeUser($this->acme, 'cashier', 'cashier@acme.example');
        foreach ([$owner, $manager, $qp, $cashier] as $userId) {
            $this->storePinHash($userId, '2468');
        }

        $full = $this->state($device);

        $full->assertOk()->assertJsonPath('full', true);
        $this->assertSame(
            [$owner => 'owner', $manager => 'manager', $qp => 'qp', $cashier => 'cashier'],
            $this->rolesOf($full),
        );

        // A role change re-sends the user with the new role.
        $this->fixture()->update("update users set role = 'manager' where id = ?", [$cashier]);
        $changed = $this->state($device, $full->json('cursor'));
        $changed->assertOk()->assertJsonPath('full', false);
        $this->assertSame([$cashier => 'manager'], $this->rolesOf($changed));
    }
}
