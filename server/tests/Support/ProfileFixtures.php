<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * Slice 10 helpers for `POST /users/profile` (PRM-1; Q-131, Q-149, Q-150; sync-api.yaml
 * ProfileRequest, ProfileResponse and CashierItem; core-tables.md users `name` and `photo`).
 * Use with DeviceFixtures and HardeningFixtures.
 *
 * Images are built here byte by byte (no image extension needed): a real PNG of the given size,
 * optionally padded with a text chunk to an exact length, and, when GD is available, a JPEG.
 */
trait ProfileFixtures
{
    /** POST /api/v1/users/profile from the device, with these fields as the JSON body. */
    protected function profile(array $device, array $body): TestResponse
    {
        return $this->withToken($device['token'])->postJson('/api/v1/users/profile', $body);
    }

    /** A user of the tenant's branch (or the given branch) with an Argon2id PIN; returns users.id. */
    protected function userWithPin(array $tenant, string $email, string $pin, string $role = 'cashier'): int
    {
        $userId = $this->makeUser($tenant, $role, $email);
        $this->fixture()->update('update users set pin_hash = ? where id = ?', [self::cheapPinHash($pin), $userId]);

        return $userId;
    }

    /** users.name, users.photo (bytes or null), role and pin_hash of a user. */
    protected function profileRow(int $userId): object
    {
        $row = $this->fixture()->selectOne('select name, photo, role, pin_hash, email from users where id = ?', [$userId]);
        if (is_resource($row->photo)) {
            $row->photo = stream_get_contents($row->photo);
        }

        return $row;
    }

    /**
     * A valid PNG image (8-bit RGB) of $width x $height. With $bytes, a text chunk pads the file
     * to exactly that many bytes; with $noise, the pixels are random and stored uncompressed.
     */
    protected static function png(int $width, int $height, ?int $bytes = null, bool $noise = false): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\0".($noise ? random_bytes($width * 3) : str_repeat("\x6D\x4A\xFF", $width));
        }

        $head = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0));
        $body = $chunk('IDAT', gzcompress($raw, $noise ? 0 : 9));
        $end = $chunk('IEND', '');

        if ($bytes !== null) {
            $missing = $bytes - strlen($head.$body.$end);
            if ($missing < 20) {
                throw new \LogicException("a {$width}x{$height} PNG is already ".strlen($head.$body.$end).' bytes');
            }
            $body .= $chunk('tEXt', "Comment\0".str_repeat('x', $missing - 12 - 8));
        }

        $png = $head.$body.$end;
        if ($bytes !== null && strlen($png) !== $bytes) {
            throw new \LogicException('PNG padding is off');
        }

        return $png;
    }

    /** A square JPEG from GD, or null when GD is not installed. */
    protected static function jpeg(int $size): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }
        $image = imagecreatetruecolor($size, $size);
        imagefill($image, 0, 0, imagecolorallocate($image, 0x6D, 0x4A, 0xFF));
        ob_start();
        imagejpeg($image, null, 80);

        return (string) ob_get_clean();
    }
}
