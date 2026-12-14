<?php

namespace Tests\Feature\Devices;

use Illuminate\Testing\TestResponse;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\ProfileFixtures;
use Tests\TestCase;

/**
 * Slice 10: a user changes their own display name and photo from the POS (PRM-1, own name and
 * photo only; Q-131, Q-149, Q-150; sync-api.yaml `POST /users/profile`, ProfileRequest,
 * ProfileResponse, CashierItem; core-tables.md users `name` and `photo`).
 *
 * - Online only, with the device token; the user is `user_id`, checked with their PIN against
 *   `users.pin_hash`. The user must belong to the device's branch, have a PIN and not be disabled
 *   (as for `cashiers`); any other user, and a wrong PIN, get 403 `wrong_pin`, and nothing changes.
 * - Only `users.name` and `users.photo` change. Role and PIN stay back-office only; a request with
 *   any other field is malformed (400, `additionalProperties: false`).
 * - 422 and nothing changes: `photo_too_large` (more than 204800 bytes decoded),
 *   `photo_not_square`, `photo_not_image` (not a JPEG or PNG), `name_invalid` (empty or more than
 *   80 characters). A photo is stored exactly as sent; null removes it.
 * - 200 answers `{cashier: CashierItem}` plus server meta; `cashiers` in /sync/state then sends
 *   `name` (users.name, or the email while it is null) and `photo` (base64url of the stored
 *   bytes, or null), re-sent in the next incremental pull.
 * - Rate-limited per user and per device after repeated wrong PINs: 429 (SYN-7). The contract
 *   gives no numbers; these tests expect a 429 by the 10th wrong PIN for one user and by the
 *   30th from one device (the registration limits of Q-053 are 5 per code and 10 per address).
 */
class ProfileTest extends TestCase
{
    use DeviceFixtures, HardeningFixtures, ProfileFixtures;

    private array $acme;

    private array $device;

    private int $sana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->sana = $this->userWithPin($this->acme, 'sana@acme.example', '2468');
    }

    private function request(int $userId, string $pin, string $name, ?string $photo): array
    {
        return ['user_id' => $userId, 'pin' => $pin, 'name' => $name, 'photo' => $photo === null ? null : self::b64url($photo)];
    }

    private function assertRefused(TestResponse $response, int $status, string $error, string $why): void
    {
        $this->assertSame($status, $response->getStatusCode(), "{$why}: ".$response->getContent());
        $this->assertError($response, $status);
        $this->assertSame($error, $response->json('error'), $why);
    }

    /** @return array<int, array<string, mixed>> the state's CashierItems by user ID; each has exactly the contract keys */
    private function cashiersIn(TestResponse $response): array
    {
        $cashiers = [];
        foreach ($response->json('changes.cashiers') as $item) {
            $keys = array_keys($item);
            sort($keys);
            $this->assertSame(['name', 'photo', 'pin_hash', 'role', 'user_id'], $keys, 'CashierItem keys');
            $cashiers[$item['user_id']] = $item;
        }
        ksort($cashiers);

        return $cashiers;
    }

    public function test_PRM_1_profile_endpoint_changes_own_name_and_photo_with_pin(): void
    {
        $imran = $this->userWithPin($this->acme, 'imran@acme.example', '1357');
        $imranBefore = $this->profileRow($imran);
        $photo = self::png(96, 96);

        $response = $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $photo));

        $response->assertOk();
        $this->assertServerMeta($response);
        $row = $this->profileRow($this->sana);
        $this->assertSame('Sana Khan', $row->name);
        $this->assertSame($photo, $row->photo, 'stored exactly as sent');
        $cashier = $response->json('cashier');
        $this->assertSame($this->sana, $cashier['user_id']);
        $this->assertSame('Sana Khan', $cashier['name']);
        $this->assertSame('cashier', $cashier['role']);
        $this->assertSame($row->pin_hash, $cashier['pin_hash']);
        $this->assertSame($photo, $this->fromB64url($cashier['photo'], 'cashier.photo'));

        // Another user is untouched.
        $this->assertEquals($imranBefore, $this->profileRow($imran));

        // A later change: a new name, and a JPEG (when GD is here) or another PNG.
        $jpeg = self::jpeg(120) ?? self::png(120, 120);
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana K.', $jpeg))->assertOk();
        $row = $this->profileRow($this->sana);
        $this->assertSame(['Sana K.', $jpeg], [$row->name, $row->photo]);

        // Urdu names are names too.
        $this->profile($this->device, $this->request($this->sana, '2468', 'ثنا خان', $jpeg))->assertOk();
        $this->assertSame('ثنا خان', $this->profileRow($this->sana)->name);

        // A manager with a PIN may change their own too.
        $bilal = $this->userWithPin($this->acme, 'bilal@acme.example', '9753', 'manager');
        $this->profile($this->device, $this->request($bilal, '9753', 'Bilal', null))->assertOk();
        $this->assertSame('Bilal', $this->profileRow($bilal)->name);
    }

    public function test_PRM_1_profile_endpoint_wrong_pin_refused_and_nothing_changes(): void
    {
        $photo = self::png(64, 64);
        $before = $this->profileRow($this->sana);

        $this->assertRefused($this->profile($this->device, $this->request($this->sana, '1111', 'Sana Khan', $photo)), 403, 'wrong_pin', 'wrong PIN');
        $this->assertEquals($before, $this->profileRow($this->sana));

        // A user of another branch, with the right PIN, from this branch's device: the same 403.
        $b2 = $this->makeBranch($this->acme, 'B2');
        $farah = $this->userWithPin($b2, 'farah@acme.example', '4321');
        $this->assertRefused($this->profile($this->device, $this->request($farah, '4321', 'Farah', $photo)), 403, 'wrong_pin', 'another branch');
        $this->assertNull($this->profileRow($farah)->name);

        // A disabled user, even with a PIN hash left behind: the same 403.
        $zain = $this->userWithPin($this->acme, 'zain@acme.example', '8642');
        $this->fixture()->update('update users set disabled_at = now() where id = ?', [$zain]);
        $this->assertRefused($this->profile($this->device, $this->request($zain, '8642', 'Zain', $photo)), 403, 'wrong_pin', 'disabled user');
        $this->assertNull($this->profileRow($zain)->name);

        // A user with no PIN, an unknown user and another store's user: the same 403.
        $noPin = $this->makeUser($this->acme, 'cashier', 'nopin@acme.example');
        $this->assertRefused($this->profile($this->device, $this->request($noPin, '2468', 'No Pin', null)), 403, 'wrong_pin', 'no PIN');
        $this->assertRefused($this->profile($this->device, $this->request(999_999, '2468', 'Nobody', null)), 403, 'wrong_pin', 'unknown user');
        $bravo = $this->makeTenant('bravo');
        $other = $this->userWithPin($bravo, 'sana@bravo.example', '2468');
        $this->assertRefused($this->profile($this->device, $this->request($other, '2468', 'Other Sana', null)), 403, 'wrong_pin', 'another store');
        $this->assertNull($this->profileRow($other)->name);
        $this->assertNull($this->profileRow($noPin)->name);

        // No device token: 401.
        $this->withoutToken()->postJson('/api/v1/users/profile', $this->request($this->sana, '2468', 'Sana Khan', null))->assertStatus(401);

        $this->assertEquals($before, $this->profileRow($this->sana));

        // The right PIN still works afterwards.
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $photo))->assertOk();
        $this->assertSame('Sana Khan', $this->profileRow($this->sana)->name);
    }

    public function test_PRM_1_profile_endpoint_rate_limited_after_wrong_pins(): void
    {
        $photo = self::png(32, 32);

        // One user: wrong PINs until the server says 429, by the 10th at the latest.
        $statuses = [];
        for ($i = 1; $i <= 10 && ! in_array(429, $statuses, true); $i++) {
            $statuses[] = $this->profile($this->device, $this->request($this->sana, '0000', 'Guess', null))->getStatusCode();
        }
        $this->assertContains(429, $statuses, 'repeated wrong PINs for one user are limited');
        $this->assertSame([403], array_values(array_unique(array_slice($statuses, 0, -1))), 'wrong PINs are 403 until the limit');

        // Limited: even the right PIN is refused and nothing changes, from this device or another.
        $limited = $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $photo));
        $this->assertSame(429, $limited->getStatusCode(), 'right PIN while limited');
        $this->assertError($limited, 429);
        $w2 = $this->makeDevice($this->acme, 'W2');
        $this->assertSame(429, $this->profile($w2, $this->request($this->sana, '2468', 'Sana Khan', $photo))->getStatusCode(), 'limited per user, on every device');
        $this->assertNull($this->profileRow($this->sana)->name);
        $this->assertNull($this->profileRow($this->sana)->photo);

        // Another user on another device is not limited by it.
        $imran = $this->userWithPin($this->acme, 'imran@acme.example', '1357');
        $this->profile($w2, $this->request($imran, '1357', 'Imran', null))->assertOk();

        // One device: one wrong PIN each for many users until 429, by the 30th at the latest.
        $w3 = $this->makeDevice($this->acme, 'W3');
        $statuses = [];
        for ($i = 1; $i <= 30 && ! in_array(429, $statuses, true); $i++) {
            $guessed = $this->userWithPin($this->acme, "user{$i}@acme.example", '5555');
            $statuses[] = $this->profile($w3, $this->request($guessed, '0000', "User {$i}", null))->getStatusCode();
        }
        $this->assertContains(429, $statuses, 'repeated wrong PINs from one device are limited');

        // Limited: a user with the right PIN on that device is refused; on another device they are not.
        $hina = $this->userWithPin($this->acme, 'hina@acme.example', '7531');
        $this->assertSame(429, $this->profile($w3, $this->request($hina, '7531', 'Hina', null))->getStatusCode(), 'limited per device');
        $this->assertNull($this->profileRow($hina)->name);
        $w4 = $this->makeDevice($this->acme, 'W4');
        $this->profile($w4, $this->request($hina, '7531', 'Hina', null))->assertOk();
        $this->assertSame('Hina', $this->profileRow($hina)->name);
    }

    public function test_PRM_1_profile_photo_too_large_not_square_or_not_image_refused(): void
    {
        $before = $this->profileRow($this->sana);
        $cases = [
            'photo_too_large' => [self::png(300, 300, 204_801), 'one byte over 200 KB'],
            'photo_not_square' => [self::png(120, 90), 'wider than tall'],
            'photo_not_image' => ["GIF89a\x0a\x00\x0a\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x0a\x00\x0a\x00\x00\x02\x08\x84\x8f\xa9\xcb\xed\x0f\x63\x2b\x00;", 'a GIF'],
        ];
        foreach ($cases as $error => [$bytes, $why]) {
            $this->assertRefused($this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $bytes)), 422, $error, $why);
        }
        $this->assertRefused($this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', self::png(90, 120))), 422, 'photo_not_square', 'taller than wide');
        $this->assertRefused($this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', random_bytes(2048))), 422, 'photo_not_image', 'random bytes');
        $this->assertRefused($this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', 'just some text')), 422, 'photo_not_image', 'text');
        $this->assertEquals($before, $this->profileRow($this->sana), 'nothing changes, not even the name');

        // A square PNG of exactly 204800 bytes is the most accepted.
        $largest = self::png(300, 300, 204_800);
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $largest))->assertOk();
        $this->assertSame($largest, $this->profileRow($this->sana)->photo);
    }

    public function test_PRM_1_profile_name_invalid_refused(): void
    {
        $photo = self::png(48, 48);
        $before = $this->profileRow($this->sana);

        foreach (['empty' => '', '81 characters' => str_repeat('a', 81), '81 Urdu letters' => str_repeat('ث', 81)] as $why => $name) {
            $this->assertRefused($this->profile($this->device, $this->request($this->sana, '2468', $name, $photo)), 422, 'name_invalid', $why);
        }
        $this->assertEquals($before, $this->profileRow($this->sana), 'nothing changes, not even the photo');

        // 80 characters, counted as characters and not bytes, is the most.
        $longest = str_repeat('ث', 80);
        $this->profile($this->device, $this->request($this->sana, '2468', $longest, $photo))->assertOk();
        $this->assertSame($longest, $this->profileRow($this->sana)->name);
    }

    public function test_PRM_1_profile_endpoint_cannot_change_role_or_pin(): void
    {
        $before = $this->profileRow($this->sana);

        // Any field beyond user_id, pin, name and photo makes the request malformed.
        foreach ([
            'role' => ['role' => 'owner'],
            'new PIN' => ['new_pin' => '1111'],
            'pin_hash' => ['pin_hash' => self::cheapPinHash('1111')],
            'email' => ['email' => 'boss@acme.example'],
        ] as $why => $extra) {
            $response = $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', null) + $extra);
            $this->assertSame(400, $response->getStatusCode(), "{$why}: ".$response->getContent());
            $this->assertError($response, 400);
        }
        $this->assertEquals($before, $this->profileRow($this->sana));

        // A valid change leaves role, PIN and email as they were; the old PIN still works.
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', null))->assertOk();
        $after = $this->profileRow($this->sana);
        $this->assertSame([$before->role, $before->pin_hash, $before->email], [$after->role, $after->pin_hash, $after->email]);
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana', null))->assertOk();
        $this->assertTrue(password_verify('2468', $this->profileRow($this->sana)->pin_hash));
    }

    public function test_PRM_1_profile_null_photo_removes_photo(): void
    {
        $photo = self::png(80, 80);
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $photo))->assertOk();
        $this->assertSame($photo, $this->profileRow($this->sana)->photo);

        $response = $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', null));

        $response->assertOk();
        $this->assertNull($this->profileRow($this->sana)->photo);
        $this->assertSame('Sana Khan', $this->profileRow($this->sana)->name);
        $this->assertArrayHasKey('photo', $response->json('cashier'));
        $this->assertNull($response->json('cashier.photo'));

        // The photo field is required: leaving it out is malformed, not a removal.
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', $photo))->assertOk();
        $missing = $this->profile($this->device, ['user_id' => $this->sana, 'pin' => '2468', 'name' => 'Sana Khan']);
        $this->assertSame(400, $missing->getStatusCode());
        $this->assertSame($photo, $this->profileRow($this->sana)->photo);
    }

    public function test_PRM_1_sync_state_cashiers_send_name_and_photo(): void
    {
        $imran = $this->userWithPin($this->acme, 'imran@acme.example', '1357');

        // No name yet: the email, and no photo.
        $full = $this->state($this->device)->assertOk();
        $cashiers = $this->cashiersIn($full);
        $this->assertSame(['sana@acme.example', null], [$cashiers[$this->sana]['name'], $cashiers[$this->sana]['photo']]);
        $this->assertSame(['imran@acme.example', null], [$cashiers[$imran]['name'], $cashiers[$imran]['photo']]);

        // Nothing changed: not re-sent.
        $quiet = $this->state($this->device, $full->json('cursor'))->assertOk();
        $this->assertSame([], $this->cashiersIn($quiet));

        // Sana sets her name and photo on another counter: this counter gets them at its next pull.
        $photo = self::png(128, 128);
        $this->profile($this->makeDevice($this->acme, 'W2'), $this->request($this->sana, '2468', 'Sana Khan', $photo))->assertOk();
        $changed = $this->state($this->device, $quiet->json('cursor'))->assertOk();
        $cashiers = $this->cashiersIn($changed);
        $this->assertSame([$this->sana], array_keys($cashiers), 'only the changed user is re-sent');
        $this->assertSame('Sana Khan', $cashiers[$this->sana]['name']);
        $this->assertSame($photo, $this->fromB64url($cashiers[$this->sana]['photo'], 'cashiers.photo'));
        $this->assertSame('cashier', $cashiers[$this->sana]['role']);
        $this->assertTrue(password_verify('2468', $cashiers[$this->sana]['pin_hash']));

        // A full pull carries the same.
        $again = $this->cashiersIn($this->state($this->device)->assertOk());
        $this->assertSame('Sana Khan', $again[$this->sana]['name']);
        $this->assertSame($photo, $this->fromB64url($again[$this->sana]['photo'], 'cashiers.photo'));
        $this->assertSame(['imran@acme.example', null], [$again[$imran]['name'], $again[$imran]['photo']]);

        // Removing the photo is re-sent as null.
        $this->profile($this->device, $this->request($this->sana, '2468', 'Sana Khan', null))->assertOk();
        $removed = $this->cashiersIn($this->state($this->device, $changed->json('cursor'))->assertOk());
        $this->assertArrayHasKey($this->sana, $removed);
        $this->assertNull($removed[$this->sana]['photo']);
    }
}
