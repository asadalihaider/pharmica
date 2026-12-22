<?php

namespace App\Modules\Prescriptions;

use Illuminate\Database\Connection;

/**
 * What posting does with the `rx` of a sale's lines, and of an exchange's new lines (RX-1, RX-4,
 * PRM-3; core-tables.md section 19j), inside the caller's transaction.
 *
 * A line captured at a lower level than its product's classification needs under the rule version
 * in force is flagged CAPTURE_INCOMPLETE and still posts; a product with no concept or no such
 * classification needs an acknowledgement (Q-055). Each different prescription on the bill is
 * recorded once, with its lines, whatever level was needed. Flags never carry a patient detail.
 */
final class Capture
{
    private const LEVELS = ['none' => 0, 'acknowledgement' => 1, 'prescription_reference' => 2, 'full_record' => 3];

    /**
     * @param  list<object>  $lines  sale.schema.json lines
     * @param  list<array{line_id: string, product_id: int, batch_id: ?int, quantity_base_units: int}>  $billLines  as posted, one per line, in order
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    public function record(Connection $db, object $documentRow, array $lines, array $billLines, array &$flags): void
    {
        $required = $this->required($db, array_column($billLines, 'product_id'));
        $version = $db->selectOne('select code from rule_versions where in_force_from <= current_date order by in_force_from desc limit 1')?->code;

        $prescriptions = [];
        foreach ($lines as $i => $line) {
            $captured = (string) $line->rx->capture_level;
            $needs = $required[$billLines[$i]['product_id']] ?? 'acknowledgement';
            $unknown = $this->unknownPeople($db, $line->rx->full_record ?? null);

            if (self::LEVELS[$captured] < self::LEVELS[$needs] || $unknown !== []) {
                $flags[] = [$line->line_id, 'CAPTURE_INCOMPLETE', [
                    'rule_version' => $version, 'required' => $needs, 'captured' => $captured, ...($unknown === [] ? [] : ['unknown' => $unknown]),
                ]];
            }

            $prescription = $this->prescription($line->rx);
            if ($prescription === null) {
                continue;
            }
            // client_uuids are made per line and do not tell two prescriptions apart.
            $key = json_encode($prescription);
            $prescriptions[$key] ??= [...$this->withIds($prescription, $line->rx), 'lines' => []];
            $prescriptions[$key]['lines'][] = [
                'line_id' => $line->line_id,
                'product_id' => $billLines[$i]['product_id'],
                'batch_id' => $billLines[$i]['batch_id'],
                'quantity_base_units' => $billLines[$i]['quantity_base_units'],
                'directions' => $line->rx->full_record->directions ?? null,
                'dispensed_by_user_id' => $line->dispensed_by_user_id ?? null,
            ];
        }

        foreach ($prescriptions as $prescription) {
            $db->select('select record_prescription(?, ?::jsonb)', [$documentRow->id, json_encode($prescription, JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, string> product => the level its classification in force needs
     */
    private function required(Connection $db, array $productIds): array
    {
        $levels = [];
        foreach ($db->select(
            'select p.id, c.capture_level from products p
             join concept_classifications c on c.concept_id = p.concept_id
              and c.rule_version_id = (select id from rule_versions where in_force_from <= current_date order by in_force_from desc limit 1)
             where p.id = any(?::bigint[])',
            ['{'.implode(',', array_unique($productIds)).'}'],
        ) as $row) {
            $levels[(int) $row->id] = (string) $row->capture_level;
        }

        return $levels;
    }

    /** @return list<string> `prescriber` and `patient`, when the record names one the store does not know */
    private function unknownPeople(Connection $db, ?object $record): array
    {
        $prescriberId = $record->prescriber->prescriber_id ?? null;
        $patientId = $record->patient->patient_id ?? null;
        if ($prescriberId === null && $patientId === null) {
            return [];
        }

        return json_decode($db->selectOne('select to_json(unknown_prescription_people(?, ?)) as u', [$prescriberId, $patientId])->u, true);
    }

    /** @return array<string, mixed>|null what makes two lines the same prescription; null when the line has none */
    private function prescription(object $rx): ?array
    {
        if ($rx->capture_level === 'prescription_reference') {
            return [
                'level' => 'prescription_reference',
                'prescriber_name' => $rx->prescription_ref->prescriber_name,
                'prescription_number' => $rx->prescription_ref->prescription_number,
            ];
        }
        if ($rx->capture_level !== 'full_record') {
            return null;
        }
        $person = fn (object $p) => array_diff_key((array) $p, ['client_uuid' => true]);

        return [
            'level' => 'full_record',
            'prescriber' => $person($rx->full_record->prescriber),
            'patient' => $person($rx->full_record->patient),
            'original_reference' => $rx->full_record->original_reference,
        ];
    }

    /**
     * @param  array<string, mixed>  $prescription
     * @return array<string, mixed> with the first line's client_uuids for a new prescriber or patient
     */
    private function withIds(array $prescription, object $rx): array
    {
        return $prescription['level'] !== 'full_record' ? $prescription : [
            ...$prescription, 'prescriber' => $rx->full_record->prescriber, 'patient' => $rx->full_record->patient,
        ];
    }
}
