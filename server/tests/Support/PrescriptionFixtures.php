<?php

namespace Tests\Support;

/**
 * Slice 22b helpers (RX-1, RX-4, SAF-5, PRM-3, PRM-5; Q-234 to Q-240): classified products, the
 * `rx` of a sale line (sale.v2.schema.json) and reads of core-tables.md section 19j.
 * Use with DeviceFixtures or SalesFixtures.
 *
 * Service surface the tests rely on: `App\Modules\Prescriptions\Prescriptions` and the page
 * `App\Filament\Pages\PrescriptionsPage` (/admin/prescriptions).
 */
trait PrescriptionFixtures
{
    /** Classifies the product's concept under the rule version in force. */
    protected function classify(array $product, string $level): void
    {
        $this->fixture()->insert(
            "insert into concept_classifications (concept_id, rule_version_id, medicinal, capture_level, controlled, licence_restriction, qp_supervision, verified_by, verified_at)
             select p.concept_id, r.id, true, ?, ? = 'full_record', 'none', false, 'Test Pharmacist', now()
             from products p, rule_versions r where p.id = ? and r.code = 'PB_DR_2007'",
            [$level, $level, $product['product_id']],
        );
    }

    /** @return array{product_id: int, pack_id: int} an activated product with this capture level */
    protected function classified(array $tenant, string $name, string $level): array
    {
        $product = $this->makeProduct($name);
        $this->activateProduct($tenant, $product);
        $this->classify($product, $level);

        return $product;
    }

    protected function reference(string $prescriber = 'Dr Saima Akhtar', string $number = 'OPD-4411'): array
    {
        return ['rx' => ['capture_level' => 'prescription_reference', 'prescription_ref' => ['prescriber_name' => $prescriber, 'prescription_number' => $number]]];
    }

    /** A controlled line's capture, dispensed by $dispensedBy. */
    protected function fullRecord(int $dispensedBy, array $overrides = []): array
    {
        return [
            'dispensed_by_user_id' => $dispensedBy,
            'rx' => ['capture_level' => 'full_record', 'full_record' => array_replace([
                'prescriber' => ['kind' => 'new', 'client_uuid' => '0b8f7a52-3c1e-4d7a-9a55-0f6f3d1c2b01', 'name' => 'Dr Saima Akhtar', 'registration_number' => '12345-P'],
                'patient' => ['kind' => 'new', 'client_uuid' => '0b8f7a52-3c1e-4d7a-9a55-0f6f3d1c2b02', 'name' => 'Zubaida Khatoon', 'address' => '14 Canal Road, Lahore'],
                'directions' => 'One at night',
                'original_reference' => 'REG-88',
            ], $overrides)],
        ];
    }

    /** @return list<object> prescriptions of the document with this doc_id, with names joined, oldest first */
    protected function prescriptionsOf(string $docId): array
    {
        return $this->fixture()->select(
            'select x.*, r.name as known_prescriber, r.registration_number, a.name as patient_name, a.address as patient_address
             from prescriptions x
             join documents d on d.tenant_id = x.tenant_id and d.id = x.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             left join prescribers r on r.tenant_id = x.tenant_id and r.id = x.prescriber_id
             left join patients a on a.tenant_id = x.tenant_id and a.id = x.patient_id
             where i.doc_id = ? order by x.id',
            [$docId],
        );
    }

    /** @return list<object> */
    protected function prescriptionLinesOf(int $prescriptionId): array
    {
        return $this->fixture()->select('select * from prescription_lines where prescription_id = ? order by id', [$prescriptionId]);
    }

    protected function rowCount(string $table): int
    {
        return (int) $this->fixture()->selectOne("select count(*) as n from {$table}")->n;
    }
}
