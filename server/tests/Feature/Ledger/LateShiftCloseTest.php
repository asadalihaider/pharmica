<?php

namespace Tests\Feature\Ledger;

use Illuminate\Support\Str;
use Tests\Support\HardeningFixtures;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * Shift closings at schema_version 2 and late closings (SYN-8; shift_close.v2.schema.json;
 * envelope.md; flags.md LATE_SHIFT_CLOSE; Q-071, Q-081). Version 2 adds closed_at (device
 * clock) and clock_confirmation ({device_time, confirmed_date} or null); version 1 still decodes.
 * A closing whose closed_at, as an Asia/Karachi date, is later than the shift's business date is
 * flagged LATE_SHIFT_CLOSE (document level) and still posts.
 */
class LateShiftCloseTest extends TestCase
{
    use HardeningFixtures, SalesFixtures;

    private array $acme;

    private array $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
    }

    private function closingOf(string $docId): ?object
    {
        return $this->fixture()->selectOne(
            'select s.* from shift_closings s
             join documents d on d.tenant_id = s.tenant_id and d.id = s.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ?',
            [$docId],
        );
    }

    /** @return list<array{0: string, 1: ?string}> code and line_id of the document's flags */
    private function flagRowsOf(string $docId): array
    {
        return array_map(fn ($r) => [$r->code, $r->line_id], $this->fixture()->select(
            'select f.code, f.line_id from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? order by f.id',
            [$docId],
        ));
    }

    private function sendClose(array $close): void
    {
        $this->send($this->device, [$this->item($this->device, $close)])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'acknowledged');
    }

    public function test_SYN_8_shift_close_v2_posts_with_clock_confirmation(): void
    {
        $shift = (string) Str::uuid7();
        // The PC showed 8 December; the cashier confirmed 10 December, the shift's business date.
        $close = $this->shiftCloseV2($this->device, 1, [
            'opened_at' => '2026-12-08T09:00:00+05:00',
            'closed_at' => '2026-12-08T21:30:00+05:00',
            'clock_confirmation' => ['device_time' => '2026-12-08T09:00:00+05:00', 'confirmed_date' => '2026-12-10'],
            'opening_float_paisa' => 20_000,
            'expected_cash_paisa' => 20_300,
            'counted_cash_paisa' => 20_250,
            'variance_paisa' => -50,
        ], ['shift_id' => $shift, 'business_date' => '2026-12-10', 'occurred_at' => '2026-12-08T21:30:00+05:00']);
        $this->assertSame(2, $close['schema_version']);

        $this->sendClose($close);

        $this->assertSame('posted', $this->postingOf($close['doc_id'])->status);
        $this->assertSame([], $this->flagRowsOf($close['doc_id']));
        $document = $this->documentOf($close['doc_id']);
        $this->assertSame(['shift_close', '2026-12-10'], [$document->doc_type, (string) $document->business_date]);
        $row = $this->closingOf($close['doc_id']);
        $this->assertNotNull($row);
        $this->assertSame(
            [$shift, 20_000, 20_300, 20_250, -50, 1, 0, 0],
            [$row->shift_id, $row->opening_float_paisa, $row->expected_cash_paisa, $row->counted_cash_paisa, $row->variance_paisa,
                $row->sale_count, $row->payout_total_paisa, $row->refund_total_paisa],
        );

        // Body faults at version 2 go to review as undecodable.
        $faults = [
            'closed_at missing' => function (array $c) {
                unset($c['body']['closed_at']);

                return $c;
            },
            'clock_confirmation missing' => function (array $c) {
                unset($c['body']['clock_confirmation']);

                return $c;
            },
            'closed_at without an offset' => fn (array $c) => array_replace_recursive($c, ['body' => ['closed_at' => '2026-12-10T21:00:00']]),
            'confirmed_date not a date' => fn (array $c) => array_replace_recursive($c, ['body' => ['clock_confirmation' => ['device_time' => '2026-12-08T09:00:00+05:00', 'confirmed_date' => '10/12/2026']]]),
            'confirmation without device_time' => fn (array $c) => array_replace($c, ['body' => array_replace($c['body'], ['clock_confirmation' => ['confirmed_date' => '2026-12-10']])]),
            'confirmation with an extra field' => fn (array $c) => array_replace($c, ['body' => array_replace($c['body'], ['clock_confirmation' => ['device_time' => '2026-12-08T09:00:00+05:00', 'confirmed_date' => '2026-12-10', 'by' => 7]])]),
            'unknown body field' => fn (array $c) => array_replace($c, ['body' => array_replace($c['body'], ['closed_by' => 7])]),
        ];
        $sequence = 1;
        foreach ($faults as $name => $break) {
            $faulty = $break($this->shiftCloseV2($this->device, ++$sequence));
            $this->sendClose($faulty);
            $posting = $this->postingOf($faulty['doc_id']);
            $this->assertSame(['review', 'UNDECODABLE'], [$posting->status, $posting->review_reason], $name);
            $this->assertNull($this->documentOf($faulty['doc_id']), $name);
        }
        $this->assertSame(1, $this->fixture()->table('shift_closings')->count());

        // The server copy of the version 2 schema is the contract, byte for byte.
        $this->assertSame(
            hash_file('sha256', base_path('../docs/contracts/shift_close.v2.schema.json')),
            hash_file('sha256', resource_path('contracts/shift_close.v2.schema.json')),
        );
    }

    public function test_SYN_8_shift_close_v1_still_posts(): void
    {
        $close = $this->shiftClose($this->device, 1, ['opening_float_paisa' => 1_000, 'expected_cash_paisa' => 1_300, 'counted_cash_paisa' => 1_300]);
        $this->assertSame(1, $close['schema_version']);

        $this->sendClose($close);

        $this->assertSame('posted', $this->postingOf($close['doc_id'])->status);
        $this->assertSame([], $this->flagRowsOf($close['doc_id']), 'version 1 has no closed_at and is never late');
        $this->assertSame(1_300, $this->closingOf($close['doc_id'])->counted_cash_paisa);

        // Version 1 does not take the version 2 fields.
        $mixed = $this->shiftClose($this->device, 2, ['closed_at' => '2026-12-10T21:00:00+05:00', 'clock_confirmation' => null]);
        $this->sendClose($mixed);
        $this->assertSame(['review', 'UNDECODABLE'], [$this->postingOf($mixed['doc_id'])->status, $this->postingOf($mixed['doc_id'])->review_reason]);
    }

    public function test_SYN_8_late_shift_close_flagged_and_posts(): void
    {
        $cases = [
            'half past midnight the next day' => '2026-12-11T00:30:00+05:00',
            'the next Karachi day given in UTC' => '2026-12-10T19:30:00Z',
            'days later' => '2026-12-14T10:00:00+05:00',
            'the next day in Karachi, still the 10th at +01:00' => '2026-12-10T21:00:00+01:00',
        ];

        $sequence = 0;
        foreach ($cases as $name => $closedAt) {
            $close = $this->shiftCloseV2($this->device, ++$sequence, ['closed_at' => $closedAt], ['business_date' => '2026-12-10']);
            $this->sendClose($close);

            // A flagged closing posts as posted_flagged (flags.md section 1, Q-084).
            $this->assertSame('posted_flagged', $this->postingOf($close['doc_id'])->status, $name);
            $this->assertSame([['LATE_SHIFT_CLOSE', null]], array_values(array_filter(
                $this->flagRowsOf($close['doc_id']),
                fn ($f) => $f[0] === 'LATE_SHIFT_CLOSE',
            )), $name);
            $this->assertNotNull($this->closingOf($close['doc_id']), "{$name}: the closing is still stored");
        }
        $this->assertSame(count($cases), $this->fixture()->table('shift_closings')->count());
    }

    public function test_SYN_8_same_day_shift_close_not_flagged(): void
    {
        $cases = [
            'the same evening' => '2026-12-10T23:59:59+05:00',
            'the last second in UTC' => '2026-12-10T18:59:59Z',
            'the 11th at +08:00 is still the 10th in Karachi' => '2026-12-11T02:59:59+08:00',
            'before the business date (confirmed date ahead of the clock)' => '2026-12-08T22:00:00+05:00',
        ];

        $sequence = 0;
        foreach ($cases as $name => $closedAt) {
            $close = $this->shiftCloseV2($this->device, ++$sequence, ['closed_at' => $closedAt], ['business_date' => '2026-12-10']);
            $this->sendClose($close);

            $this->assertSame('posted', $this->postingOf($close['doc_id'])->status, $name);
            $this->assertSame([], $this->flagRowsOf($close['doc_id']), $name);
        }
    }
}
