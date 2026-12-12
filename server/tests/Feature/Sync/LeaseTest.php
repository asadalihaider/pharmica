<?php

namespace Tests\Feature\Sync;

use Carbon\CarbonImmutable;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\TestCase;

/**
 * The licence lease (SYN-4; sync-api.yaml Lease, DocumentBatchResult and StateResponse;
 * core-tables.md tenants.paid_through_date; Q-078, Q-083). Every POST /sync/documents and
 * GET /sync/state response carries a fresh lease: the exact JSON bytes
 * {tenant_id, device_id, install_epoch, issued_at, expires_at} (base64url) with an Ed25519
 * signature that verifies with lease_public_key from registration. expires_at is the earlier of
 * issued_at + 14 days and the end of the tenant's paid_through_date + LICENCE_GRACE_DAYS (default
 * 7) in Asia/Karachi; with no paid_through_date only the 14-day cap applies (Q-083, pending
 * owner review). The tests run with the default grace of 7 days.
 */
class LeaseTest extends TestCase
{
    use DeviceFixtures, HardeningFixtures;

    private const DAY_MS = 86_400_000;

    private array $acme;

    private array $device;

    private string $leaseKey;

    private array $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        [$this->device, $response] = $this->registerDevice($this->acme, $this->makeUser($this->acme, 'manager'));
        $this->leaseKey = $this->publicKeyIn($response, 'lease_public_key');
        $this->product = $this->makeProduct();
    }

    private function setPaidThrough(?string $date): void
    {
        $this->fixture()->update('update tenants set paid_through_date = ? where id = ?', [$date, $this->acme['tenant_id']]);
    }

    /** The Asia/Karachi date of an instant, moved by $days. */
    private static function karachiDate(string $rfc3339, int $days = 0): string
    {
        return CarbonImmutable::parse($rfc3339)->setTimezone('Asia/Karachi')->addDays($days)->toDateString();
    }

    /** The end of a date in Asia/Karachi: the start of the next day there. */
    private static function endOfKarachiDay(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' 00:00:00', 'Asia/Karachi')->addDay()->utc();
    }

    /** expires_at is the end of $date in Asia/Karachi, allowing it to be stated as the last second of the day. */
    private function assertExpiresAtEndOf(string $date, array $lease): void
    {
        $end = self::endOfKarachiDay($date)->getTimestampMs();
        $expires = self::instant($lease['expires_at'])->getTimestampMs();
        $this->assertGreaterThanOrEqual($end - 1000, $expires, "expires_at {$lease['expires_at']} is the end of {$date} in Asia/Karachi");
        $this->assertLessThanOrEqual($end, $expires, "expires_at {$lease['expires_at']} is the end of {$date} in Asia/Karachi");
    }

    private function assertFourteenDays(array $lease): void
    {
        $this->assertEqualsWithDelta(14 * self::DAY_MS, self::millisBetween($lease['issued_at'], $lease['expires_at']), 1000, 'expires_at = issued_at + 14 days');
    }

    private function leaseFromDocuments(int $sequence): array
    {
        $response = $this->sendSale($this->device, $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)]));
        $response->assertOk();

        return $this->verifiedLease($response, $this->leaseKey);
    }

    private function leaseFromState(): array
    {
        $response = $this->state($this->device);
        $response->assertOk();

        return $this->verifiedLease($response, $this->leaseKey);
    }

    public function test_SYN_4_documents_response_carries_signed_lease(): void
    {
        $sale = $this->sale($this->device, 1, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 2)]);

        $response = $this->sendSale($this->device, $sale);

        $response->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $lease = $this->verifiedLease($response, $this->leaseKey);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->device['device_id'], 1],
            [$lease['tenant_id'], $lease['device_id'], $lease['install_epoch']],
        );
        $this->assertEqualsWithDelta(0, self::millisBetween($response->json('server_time'), $lease['issued_at']), 5000, 'issued at the response');
        $this->assertGreaterThan(0, self::millisBetween($lease['issued_at'], $lease['expires_at']));

        // The signature covers exactly those bytes.
        $bytes = $this->fromB64url($response->json('lease.bytes'));
        $tampered = str_replace('"install_epoch":1', '"install_epoch":9', $bytes);
        $this->assertNotSame($bytes, $tampered, 'the lease bytes name the install epoch');
        $this->assertFalse(sodium_crypto_sign_verify_detached($this->fromB64url($response->json('lease.signature')), $tampered, $this->leaseKey));

        // A batch whose every document is rejected still renews the lease.
        $rejected = $this->send($this->device, [$this->item($this->device, $this->sale($this->device, 2, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)]), signature: self::b64url(str_repeat("\1", 64)))]);
        $rejected->assertOk()->assertJsonPath('results.0.status', 'rejected_signature');
        $again = $this->verifiedLease($rejected, $this->leaseKey);
        $this->assertSame([$this->acme['tenant_id'], $this->device['device_id'], 1], [$again['tenant_id'], $again['device_id'], $again['install_epoch']]);
        $this->assertGreaterThanOrEqual(0, self::millisBetween($lease['issued_at'], $again['issued_at']), 'each response carries a fresh lease');

        // A duplicate re-send also carries one.
        $this->verifiedLease($this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'duplicate'), $this->leaseKey);
    }

    public function test_SYN_4_state_response_carries_signed_lease(): void
    {
        $full = $this->state($this->device);
        $full->assertOk()->assertJsonPath('full', true);
        $lease = $this->verifiedLease($full, $this->leaseKey);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->device['device_id'], 1],
            [$lease['tenant_id'], $lease['device_id'], $lease['install_epoch']],
        );
        $this->assertEqualsWithDelta(0, self::millisBetween($full->json('server_time'), $lease['issued_at']), 5000);

        $incremental = $this->state($this->device, $full->json('cursor'));
        $incremental->assertOk()->assertJsonPath('full', false);
        $next = $this->verifiedLease($incremental, $this->leaseKey);
        $this->assertSame($this->device['device_id'], $next['device_id']);
        $this->assertEqualsWithDelta(0, self::millisBetween($incremental->json('server_time'), $next['issued_at']), 5000);

        // After a re-enrolment the lease names the new install epoch.
        [$reinstalled] = $this->registerDevice($this->acme, $this->makeUser($this->acme, 'owner'), $this->device['device_id'], ip: '10.11.0.2');
        $this->device = $reinstalled;
        $this->assertSame(2, $this->leaseFromState()['install_epoch']);
    }

    public function test_SYN_4_state_carries_lease_public_key(): void
    {
        // The registered device: the same key on full and incremental pulls.
        $full = $this->state($this->device);
        $full->assertOk()->assertJsonPath('full', true);
        $this->assertSame($this->leaseKey, $this->publicKeyIn($full, 'lease_public_key'));
        $incremental = $this->state($this->device, $full->json('cursor'));
        $incremental->assertOk()->assertJsonPath('full', false);
        $this->assertSame($this->leaseKey, $this->publicKeyIn($incremental, 'lease_public_key'));

        // A device registered before slice 7 (no lease key from registration) gets it from state,
        // and it verifies the lease in the same response (Q-086).
        $earlier = $this->makeDevice($this->acme, 'W2');
        $state = $this->state($earlier);
        $state->assertOk();
        $key = $this->publicKeyIn($state, 'lease_public_key');
        $this->assertSame($this->leaseKey, $key);
        $lease = $this->verifiedLease($state, $key);
        $this->assertSame([$this->acme['tenant_id'], $earlier['device_id'], 1], [$lease['tenant_id'], $lease['device_id'], $lease['install_epoch']]);

        // The server's key, the same for another tenant.
        $globex = $this->makeTenant('globex');
        $theirs = $this->makeDevice($globex, 'W1');
        $this->assertSame($this->leaseKey, $this->publicKeyIn($this->state($theirs)->assertOk(), 'lease_public_key'));
    }

    public function test_SYN_4_lease_expires_14_days_after_issue(): void
    {
        // Paid well beyond the 14 days: the 14-day cap applies.
        $this->setPaidThrough(CarbonImmutable::now('Asia/Karachi')->addDays(60)->toDateString());
        $this->assertFourteenDays($this->leaseFromDocuments(1));
        $this->assertFourteenDays($this->leaseFromState());

        // Paid through 7 days ahead: with 7 days' grace that ends after the 14 days, so the cap still
        // applies (checked unless the Karachi date changed between the two responses).
        $issued = $this->leaseFromState()['issued_at'];
        $this->setPaidThrough(self::karachiDate($issued, 7));
        $lease = $this->leaseFromState();
        if (self::karachiDate($lease['issued_at']) === self::karachiDate($issued)) {
            $this->assertFourteenDays($lease);
        }
        $this->assertSame($this->device['device_id'], $lease['device_id']);
    }

    public function test_SYN_4_lease_capped_by_paid_through_plus_grace(): void
    {
        $issued = $this->leaseFromState()['issued_at'];

        // Paid through 2 days ahead: the lease ends at the end of that day + 7 days of grace.
        $paid = self::karachiDate($issued, 2);
        $this->setPaidThrough($paid);
        $fromState = $this->leaseFromState();
        $this->assertExpiresAtEndOf(self::karachiDate($paid.'T12:00:00+05:00', 7), $fromState);
        $this->assertLessThan(14 * self::DAY_MS, self::millisBetween($fromState['issued_at'], $fromState['expires_at']));
        $this->assertExpiresAtEndOf(self::karachiDate($paid.'T12:00:00+05:00', 7), $this->leaseFromDocuments(1));

        // Paid through 6 days ahead: grace ends just before the 14 days do.
        $paid = self::karachiDate($issued, 6);
        $this->setPaidThrough($paid);
        $lease = $this->leaseFromState();
        $this->assertExpiresAtEndOf(self::karachiDate($paid.'T12:00:00+05:00', 7), $lease);
        $this->assertLessThan(14 * self::DAY_MS, self::millisBetween($lease['issued_at'], $lease['expires_at']));

        // Paid through 10 days ago: the grace ended 3 days ago, so the lease is issued already expired.
        $paid = self::karachiDate($issued, -10);
        $this->setPaidThrough($paid);
        $lease = $this->leaseFromState();
        $this->assertExpiresAtEndOf(self::karachiDate($paid.'T12:00:00+05:00', 7), $lease);
        $this->assertLessThan(0, self::millisBetween($lease['issued_at'], $lease['expires_at']));
    }

    public function test_SYN_4_lease_without_paid_through_uses_14_day_cap(): void
    {
        // No billing yet: paid_through_date is null (Q-083, pending owner review).
        $this->assertNull($this->fixture()->selectOne('select paid_through_date from tenants where id = ?', [$this->acme['tenant_id']])->paid_through_date);

        $this->assertFourteenDays($this->leaseFromDocuments(1));
        $this->assertFourteenDays($this->leaseFromState());

        // Clearing a paid-through date goes back to the 14-day cap.
        $this->setPaidThrough(CarbonImmutable::now('Asia/Karachi')->subDays(30)->toDateString());
        $lapsed = $this->leaseFromState();
        $this->assertLessThan(0, self::millisBetween($lapsed['issued_at'], $lapsed['expires_at']));
        $this->setPaidThrough(null);
        $this->assertFourteenDays($this->leaseFromState());
    }
}
