<?php

namespace Tests\Feature\Prescriptions;

use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Slice 22b: what posting does with a line's `rx` (RX-1, RX-4, PRM-3; Q-055, Q-234 to Q-239;
 * core-tables.md section 19j; flags.md CAPTURE_INCOMPLETE; sync-api.yaml PrescriberItem).
 */
class CaptureTest extends TestCase
{
    use DeviceFixtures, LedgerFixtures, PrescriptionFixtures, ReturnFixtures;

    private const NONE = ['rx' => ['capture_level' => 'none']];

    private const TAPPED = ['rx' => ['capture_level' => 'acknowledgement', 'acknowledged' => true]];

    private array $acme;

    private array $device;

    private int $qp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->qp = $this->makeUser($this->acme, 'qp');
        $this->device = $this->makeDevice($this->acme);
    }

    private function line(array $product, array $rx, int $units = 1): array
    {
        return $this->saleLine($product['product_id'], $product['pack_id'], $units, $rx);
    }

    /** Sends a sale of the lines and returns it. */
    private function sell(int $sequence, array ...$lines): array
    {
        $sale = $this->sale($this->device, $sequence, $lines, ['schema_version' => 2]);
        $this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertContains($this->postingOf($sale['doc_id'])->status, ['posted', 'posted_flagged']);

        return $sale;
    }

    /** @return array<string, array> line_id => details of CAPTURE_INCOMPLETE */
    private function incomplete(string $docId): array
    {
        $found = [];
        foreach ($this->fixture()->select(
            "select f.line_id, f.details from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? and f.code = 'CAPTURE_INCOMPLETE'",
            [$docId],
        ) as $flag) {
            $found[$flag->line_id] = json_decode($flag->details, true);
        }

        return $found;
    }

    public function test_RX_1_line_below_the_required_level_posts_flagged(): void
    {
        $antibiotic = $this->classified($this->acme, 'Augmentin 625mg', 'prescription_reference');
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $lines = [$this->line($antibiotic, self::TAPPED), $this->line($controlled, $this->reference())];

        $flags = $this->incomplete($this->sell(1, ...$lines)['doc_id']);

        $this->assertEquals([
            $lines[0]['line_id'] => ['rule_version' => 'PB_DR_2007', 'required' => 'prescription_reference', 'captured' => 'acknowledgement'],
            $lines[1]['line_id'] => ['rule_version' => 'PB_DR_2007', 'required' => 'full_record', 'captured' => 'prescription_reference'],
        ], $flags);
    }

    public function test_RX_1_line_at_or_above_the_required_level_is_not_flagged(): void
    {
        $otc = $this->classified($this->acme, 'Panadol 500mg', 'none');
        $antibiotic = $this->classified($this->acme, 'Augmentin 625mg', 'prescription_reference');

        $sale = $this->sell(1, $this->line($otc, self::NONE), $this->line($otc, self::TAPPED),
            $this->line($antibiotic, $this->reference()), $this->line($antibiotic, $this->fullRecord($this->qp)));

        $this->assertSame([], $this->incomplete($sale['doc_id']));
    }

    public function test_RX_1_unlinked_and_provisional_lines_need_an_acknowledgement(): void
    {
        $unlinked = $this->makeProduct('New Syrup', linked: false);
        $this->activateProduct($this->acme, $unlinked);
        $provisional = ['item' => ['kind' => 'provisional', 'client_uuid' => '0b8f7a52-3c1e-4d7a-9a55-0f6f3d1c2b09', 'name' => 'Loose balm']];
        $lines = [
            $this->line($unlinked, self::NONE), $this->line($unlinked, self::TAPPED),
            $this->line($unlinked, [...self::NONE, ...$provisional]), $this->line($unlinked, [...self::TAPPED, ...$provisional]),
        ];

        $flags = $this->incomplete($this->sell(1, ...$lines)['doc_id']);

        $this->assertEqualsCanonicalizing([$lines[0]['line_id'], $lines[2]['line_id']], array_keys($flags));
        $this->assertSame('acknowledgement', $flags[$lines[0]['line_id']]['required']);
    }

    public function test_RX_1_exchange_new_lines_are_checked_and_recorded(): void
    {
        $otc = $this->classified($this->acme, 'Panadol 500mg', 'none');
        $antibiotic = $this->classified($this->acme, 'Augmentin 625mg', 'prescription_reference');
        $sale = $this->sell(1, $this->line($otc, self::NONE, 5));
        $new = [$this->line($antibiotic, $this->reference(), 3), $this->line($antibiotic, self::TAPPED, 2)];
        $exchange = $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 5, 500)], ['new_lines' => $new]);
        $this->sendSale($this->device, $exchange)->assertOk();

        $this->assertSame([$new[1]['line_id']], array_keys($this->incomplete($exchange['doc_id'])));
        $records = $this->prescriptionsOf($exchange['doc_id']);
        $this->assertCount(1, $records);
        $this->assertSame([$new[0]['line_id']], array_column($this->prescriptionLinesOf($records[0]->id), 'line_id'));
    }

    public function test_RX_1_prescription_reference_recorded_once_for_its_lines(): void
    {
        $antibiotic = $this->classified($this->acme, 'Augmentin 625mg', 'prescription_reference');
        $drops = $this->classified($this->acme, 'Ciplox drops', 'prescription_reference');

        $sale = $this->sell(1, $this->line($antibiotic, $this->reference(), 6), $this->line($drops, $this->reference(), 1),
            $this->line($drops, $this->reference('Dr Imran', '2026-12-09'), 2));

        [$first, $second] = $this->prescriptionsOf($sale['doc_id']);
        $this->assertSame(['prescription_reference', 'Dr Saima Akhtar', 'OPD-4411', null, null], [$first->level, $first->prescriber_name, $first->prescription_number, $first->prescriber_id, $first->patient_id]);
        $this->assertSame(['Dr Imran', '2026-12-09'], [$second->prescriber_name, $second->prescription_number]);
        $lines = $this->prescriptionLinesOf($first->id);
        $this->assertSame([6, 1], array_map('intval', array_column($lines, 'quantity_base_units')));
        $this->assertSame([$antibiotic['product_id'], $drops['product_id']], array_map('intval', array_column($lines, 'product_id')));
        $this->assertCount(1, $this->prescriptionLinesOf($second->id));
        // A name on a prescription reference is not a known prescriber: it has no registration number.
        $this->assertSame(0, $this->rowCount('prescribers'));
    }

    public function test_RX_4_full_record_creates_prescriber_and_patient(): void
    {
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $batch = $this->makeBatch($this->acme, $controlled['product_id']);

        $sale = $this->sell(1, $this->line($controlled, [...$this->fullRecord($this->qp), 'batch' => ['batch_id' => $batch], 'batch_source' => 'picked'], 10));

        $this->assertSame([], $this->incomplete($sale['doc_id']));
        [$record] = $this->prescriptionsOf($sale['doc_id']);
        $this->assertSame(
            ['full_record', 'Dr Saima Akhtar', 'Dr Saima Akhtar', '12345-P', 'Zubaida Khatoon', '14 Canal Road, Lahore', 'REG-88', null],
            [$record->level, $record->prescriber_name, $record->known_prescriber, $record->registration_number, $record->patient_name, $record->patient_address, $record->original_reference, $record->prescription_number],
        );
        [$line] = $this->prescriptionLinesOf($record->id);
        $this->assertSame([10, 'One at night', $batch], [(int) $line->quantity_base_units, $line->directions, (int) $line->batch_id]);
    }

    public function test_RX_4_same_prescriber_and_patient_reused_only_on_exact_match(): void
    {
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $record = fn (array $prescriber, array $patient) => $this->line($controlled, $this->fullRecord($this->qp, [
            'prescriber' => ['kind' => 'new', 'client_uuid' => '0b8f7a52-3c1e-4d7a-9a55-0f6f3d1c2b11', 'name' => $prescriber[0], 'registration_number' => $prescriber[1]],
            'patient' => ['kind' => 'new', 'client_uuid' => '0b8f7a52-3c1e-4d7a-9a55-0f6f3d1c2b12', 'name' => $patient[0], 'address' => $patient[1]],
        ]));

        $this->sell(1, $record(['Dr Saima Akhtar', '12345-P'], ['Zubaida Khatoon', '14 Canal Road']));
        // Capitals and extra spaces are ignored.
        $this->sell(2, $record([' DR  Saima akhtar ', '12345-p'], ['zubaida  khatoon', '14 canal road ']));
        $this->assertSame([1, 1], [$this->rowCount('prescribers'), $this->rowCount('patients')]);
        $this->assertSame('Zubaida Khatoon', $this->fixture()->selectOne('select name from patients')->name);

        // Anything else is another person.
        $this->sell(3, $record(['Dr Saima Akhter', '12345-P'], ['Zubaida Khatoon', '15 Canal Road']));
        $this->assertSame([2, 2], [$this->rowCount('prescribers'), $this->rowCount('patients')]);

        // Another store's rows are never matched.
        $bravo = $this->makeTenant('bravo');
        $other = $this->makeDevice($bravo);
        $sale = $this->sale($other, 1, [$record(['Dr Saima Akhtar', '12345-P'], ['Zubaida Khatoon', '14 Canal Road'])], ['schema_version' => 2]);
        $this->sendSale($other, $sale)->assertOk();
        $this->assertSame([3, 3], [$this->rowCount('prescribers'), $this->rowCount('patients')]);
    }

    public function test_RX_4_unknown_prescriber_and_patient_ids_still_post(): void
    {
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $this->sell(1, $this->line($controlled, $this->fullRecord($this->qp)));
        $prescriber = (int) $this->fixture()->selectOne('select id from prescribers')->id;
        $patient = (int) $this->fixture()->selectOne('select id from patients')->id;
        $existing = fn (int $r, int $p) => $this->line($controlled, $this->fullRecord($this->qp, [
            'prescriber' => ['kind' => 'existing', 'prescriber_id' => $r], 'patient' => ['kind' => 'existing', 'patient_id' => $p],
        ]));

        $known = $this->sell(2, $existing($prescriber, $patient));
        $this->assertSame([], $this->incomplete($known['doc_id']));
        $this->assertSame(['Dr Saima Akhtar', 'Zubaida Khatoon'], [$this->prescriptionsOf($known['doc_id'])[0]->prescriber_name, $this->prescriptionsOf($known['doc_id'])[0]->patient_name]);

        $unknown = $this->sell(3, $existing(999_999, 999_998));
        $details = array_values($this->incomplete($unknown['doc_id']))[0];
        $this->assertSame(['prescriber', 'patient'], $details['unknown']);
        [$record] = $this->prescriptionsOf($unknown['doc_id']);
        $this->assertSame([null, null, 'REG-88'], [$record->prescriber_id, $record->patient_id, $record->original_reference]);
    }

    public function test_PRM_3_controlled_line_records_who_dispensed(): void
    {
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $cashier = $this->makeUser($this->acme, 'cashier');

        $sale = $this->sale($this->device, 1, [$this->line($controlled, $this->fullRecord($this->qp))], ['schema_version' => 2], ['cashier_user_id' => $cashier]);
        $this->sendSale($this->device, $sale)->assertOk();

        [$record] = $this->prescriptionsOf($sale['doc_id']);
        $this->assertSame($this->qp, (int) $this->prescriptionLinesOf($record->id)[0]->dispensed_by_user_id);
        // R1 has no QP duty state or flag (PRM-3).
        $this->assertSame([], array_filter($this->flagsOf($sale['doc_id']), fn (string $code) => str_contains($code, 'QP')));
    }

    public function test_RX_4_prescribers_sync_to_the_counter_and_patients_never(): void
    {
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $state = fn (?string $cursor = null) => $this->withToken($this->device['token'])
            ->getJson('/api/v1/sync/state'.($cursor === null ? '' : "?cursor={$cursor}"))->assertOk();
        $before = $state();
        $this->assertSame([], $before->json('changes.prescribers'));

        $this->sell(1, $this->line($controlled, $this->fullRecord($this->qp)));

        $after = $state($before->json('cursor'));
        $id = (int) $this->fixture()->selectOne('select id from prescribers')->id;
        $this->assertSame([['id' => $id, 'name' => 'Dr Saima Akhtar', 'registration_number' => '12345-P']], $after->json('changes.prescribers'));
        foreach ([$after, $state()] as $response) {
            $this->assertStringNotContainsString('Zubaida', $response->getContent());
            $this->assertStringNotContainsString('Canal Road', $response->getContent());
        }
    }
}
