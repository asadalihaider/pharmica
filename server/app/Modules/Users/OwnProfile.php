<?php

namespace App\Modules\Users;

use App\Modules\Audit\Audit;
use App\Modules\Sync\Base64Url;
use App\Modules\Sync\StateFeed;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Users\Exceptions\ProfileRefused;
use Illuminate\Support\Facades\DB;

/**
 * A user changes their own display name and photo from the POS (PRM-1, own name and photo only;
 * Q-131, Q-149, Q-150; sync-api.yaml POST /users/profile; core-tables.md users name and photo).
 *
 * Online only, from a registered device. The user is checked with their PIN against
 * users.pin_hash and must be a cashier of the device's branch as /sync/state `cashiers` lists
 * them (a PIN, not disabled); anyone else gets the same 403 wrong_pin. Only users.name and
 * users.photo change, so the user is re-sent in `cashiers` (users.change_xid); role and PIN stay
 * back-office only. The photo is stored exactly as sent: a square JPEG or PNG of at most 204800
 * bytes; null removes it. The PIN is never stored or logged.
 */
final class OwnProfile
{
    public const MAX_PHOTO_BYTES = 204_800;

    public const MAX_NAME_CHARACTERS = 80;

    private const FIELDS = ['name', 'photo', 'pin', 'user_id'];

    public function __construct(private readonly ProfileLimits $limits) {}

    /**
     * The request body as sync-api.yaml ProfileRequest, or null when it does not match it
     * (exactly user_id, pin, name and photo; photo null or base64url).
     *
     * @return array{user_id: int, pin: string, name: string, photo: ?string}|null photo as bytes
     */
    public static function parse(string $body): ?array
    {
        try {
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($data) || array_is_list($data)) {
            return null;
        }

        $keys = array_keys($data);
        sort($keys);
        if ($keys !== self::FIELDS) {
            return null;
        }

        ['user_id' => $userId, 'pin' => $pin, 'name' => $name, 'photo' => $photo] = $data;

        if (! is_int($userId) || $userId < 1 || ! is_string($pin) || preg_match('/\A[0-9]{4,6}\z/', $pin) !== 1 || ! is_string($name)) {
            return null;
        }

        if ($photo !== null) {
            $photo = is_string($photo) ? Base64Url::decode($photo) : null;
            if ($photo === null) {
                return null;
            }
        }

        return ['user_id' => $userId, 'pin' => $pin, 'name' => $name, 'photo' => $photo];
    }

    /**
     * Must run inside the device's tenant transaction.
     *
     * @param  array{user_id: int, pin: string, name: string, photo: ?string}  $profile  from parse()
     * @return array{user_id: int, name: string, role: string, pin_hash: string, photo: ?string} the user as a CashierItem
     *
     * @throws ProfileRefused
     */
    public function update(TenantContext $device, array $profile): array
    {
        $userId = $profile['user_id'];

        if (! $this->limits->allows($device->tenantId, $userId, (int) $device->deviceId)) {
            app(Audit::class)->refused('user.profile', 'too_many_attempts', 'user', $userId);

            throw new ProfileRefused(429, 'too_many_attempts', 'Too many wrong PINs. Wait a few minutes and try again.');
        }

        // Row-level security limits this to the device's tenant.
        $user = DB::selectOne(
            'select pin_hash from users where id = ? and branch_id = ? and pin_hash is not null and disabled_at is null',
            [$userId, $device->branchId],
        );

        if ($user === null || ! password_verify($profile['pin'], (string) $user->pin_hash)) {
            $this->limits->wrongPin($device->tenantId, $userId, (int) $device->deviceId);
            app(Audit::class)->refused('user.profile', 'wrong_pin', 'user', $userId);

            throw new ProfileRefused(403, 'wrong_pin', 'The PIN does not match.');
        }

        $this->limits->rightPin($device->tenantId, $userId);

        $name = $profile['name'];
        if (trim($name) === '' || mb_strlen($name) > self::MAX_NAME_CHARACTERS) {
            throw new ProfileRefused(422, 'name_invalid', 'A display name is 1 to 80 characters.');
        }

        if ($profile['photo'] !== null) {
            self::checkPhoto($profile['photo']);
        }

        DB::update(
            "update users set name = ?, photo = decode(?, 'hex') where id = ?",
            [$name, $profile['photo'] === null ? null : bin2hex($profile['photo']), $userId],
        );
        app(Audit::class)->record('user.profile', 'user', $userId, after: ['name' => $name, 'photo' => $profile['photo'] !== null], actorUserId: $userId);

        return StateFeed::cashierItem(DB::selectOne(
            "select id, email, name, role, pin_hash, encode(photo, 'base64') as photo from users where id = ?",
            [$userId],
        ));
    }

    /** @throws ProfileRefused photo_too_large, photo_not_image or photo_not_square */
    private static function checkPhoto(string $bytes): void
    {
        if (strlen($bytes) > self::MAX_PHOTO_BYTES) {
            throw new ProfileRefused(422, 'photo_too_large', 'The photo is more than 200 KB.');
        }

        $size = @getimagesizefromstring($bytes);
        if ($size === false || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new ProfileRefused(422, 'photo_not_image', 'The photo must be a JPEG or PNG image.');
        }

        if ($size[0] < 1 || $size[0] !== $size[1]) {
            throw new ProfileRefused(422, 'photo_not_square', 'The photo must be square.');
        }
    }
}
