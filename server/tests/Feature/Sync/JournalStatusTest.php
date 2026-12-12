<?php

namespace Tests\Feature\Sync;

use Illuminate\Testing\TestResponse;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * The device's journal status (SYN-2; sync-api.yaml DocumentBatch journal_status and
 * journal_status_since; core-tables.md devices.journal_status, journal_status_since,
 * journal_status_reported_at; Q-077). Every POST /sync/documents may carry the state of the
 * device's journal drive; the server keeps the latest per device for the back office. No push
 * alert in R1.
 */
class JournalStatusTest extends TestCase
{
    use SalesFixtures;

    private array $acme;

    private array $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->product = $this->makeProduct();
    }

    private function batch(array $device, int $sequence, array $journal): TestResponse
    {
        $sale = $this->sale($device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1)]);

        return $this->withToken($device['token'])->postJson(
            '/api/v1/sync/documents',
            array_replace(['documents' => [$this->item($device, $sale)]], $journal),
        );
    }

    /** @return array{0: ?string, 1: ?string, 2: ?float} status, since (UTC text) and seconds since the report */
    private function journalOf(array $device): array
    {
        $row = $this->fixture()->selectOne(
            "select journal_status, to_char(journal_status_since at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS') as since,
                    extract(epoch from now() - journal_status_reported_at) as age
             from devices where id = ?",
            [$device['device_id']],
        );

        return [$row->journal_status, $row->since, $row->age === null ? null : (float) $row->age];
    }

    public function test_SYN_2_journal_status_recorded_per_device(): void
    {
        $w1 = $this->makeDevice($this->acme, 'W1');
        $w2 = $this->makeDevice($this->acme, 'W2');
        $this->assertSame([null, null, null], $this->journalOf($w1), 'null until first reported');

        $this->batch($w1, 1, ['journal_status' => 'missing', 'journal_status_since' => '2026-12-10T09:00:00+05:00'])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged');

        [$status, $since, $age] = $this->journalOf($w1);
        $this->assertSame(['missing', '2026-12-10 04:00:00'], [$status, $since]);
        $this->assertNotNull($age, 'the server time of the report is kept');
        $this->assertGreaterThanOrEqual(-1, $age);
        $this->assertLessThan(60, $age);
        $this->assertSame([null, null, null], $this->journalOf($w2), 'another device is not affected');

        // The latest report replaces it.
        $this->batch($w1, 2, ['journal_status' => 'failing', 'journal_status_since' => '2026-12-10T11:15:30+05:00'])->assertOk();
        $this->assertSame(['failing', '2026-12-10 06:15:30'], array_slice($this->journalOf($w1), 0, 2));

        // A batch without a journal status leaves the last report as it was.
        $this->batch($w1, 3, [])->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertSame(['failing', '2026-12-10 06:15:30'], array_slice($this->journalOf($w1), 0, 2));

        // Each device keeps its own.
        $this->batch($w2, 1, ['journal_status' => 'ok', 'journal_status_since' => '2026-12-09T18:00:00Z'])->assertOk();
        $this->assertSame(['ok', '2026-12-09 18:00:00'], array_slice($this->journalOf($w2), 0, 2));
        $this->assertSame(['failing', '2026-12-10 06:15:30'], array_slice($this->journalOf($w1), 0, 2));

        // A value outside the enum is an invalid batch: the whole request fails and nothing changes.
        $response = $this->batch($w1, 4, ['journal_status' => 'broken', 'journal_status_since' => '2026-12-10T12:00:00+05:00']);
        $response->assertStatus(400);
        $this->assertIsString($response->json('error'));
        $this->assertSame(['failing', '2026-12-10 06:15:30'], array_slice($this->journalOf($w1), 0, 2));
        $this->assertSame(0, $this->fixture()->table('inbox')->where('device_id', $w1['device_id'])->where('device_sequence', 4)->count());
    }
}
