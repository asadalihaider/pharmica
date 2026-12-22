<?php

namespace Tests\Feature\Prescriptions;

use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\TestCase;

/**
 * Slice 22b: who the database lets read patient data (PRM-5, SAF-5, TEN-2; Q-240; core-tables.md
 * section 19j), checked with raw SQL as the application role.
 */
class PatientDataTest extends TestCase
{
    use DeviceFixtures, LedgerFixtures, PrescriptionFixtures;

    private const PATIENT_TABLES = ['patients', 'prescriptions', 'prescription_lines', 'prescription_photos'];

    private array $acme;

    private array $sale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $qp = $this->makeUser($this->acme, 'qp');
        $device = $this->makeDevice($this->acme);
        $controlled = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $this->sale = $this->sale($device, 1, [$this->saleLine($controlled['product_id'], $controlled['pack_id'], 10, $this->fullRecord($qp))], ['schema_version' => 2]);
        $this->sendSale($device, $this->sale)->assertOk();
        $this->fixture()->insert(
            "insert into prescription_photos (tenant_id, legal_entity_id, branch_id, prescription_id, path, mime, bytes, sha256, added_at, added_by_user_id)
             select tenant_id, legal_entity_id, branch_id, id, 'x.jpg', 'image/jpeg', 1, sha256('x'), now(), ? from prescriptions",
            [$qp],
        );
    }

    private function as(string $role, \Closure $callback): mixed
    {
        return app(TenantTransaction::class)->run(new TenantContext(tenantId: $this->acme['tenant_id'], role: $role), $callback);
    }

    private function refused(string $role, string $sql): void
    {
        try {
            $this->as($role, fn () => DB::statement($sql));
            $this->fail("{$role} could run: {$sql}");
        } catch (QueryException $e) {
            $this->assertContains($e->errorInfo[0], ['42501', 'P0001'], $e->getMessage());
        }
    }

    public function test_PRM_5_only_qp_manager_and_owner_see_rows(): void
    {
        $count = fn (string $role, string $table) => $this->as($role, fn () => (int) DB::selectOne("select count(*) as n from {$table}")->n);

        foreach (['qp' => 1, 'manager' => 1, 'owner' => 1, 'cashier' => 0, 'support' => 0, 'device' => 0, '' => 0] as $role => $expected) {
            foreach (self::PATIENT_TABLES as $table) {
                $this->assertSame($expected, $count($role, $table), "{$table} as '{$role}'");
            }
        }
        // Prescribers also go to the counters.
        foreach (['owner' => 1, 'device' => 1, 'cashier' => 0, 'support' => 0, '' => 0] as $role => $expected) {
            $this->assertSame($expected, $count($role, 'prescribers'), "prescribers as '{$role}'");
        }
    }

    public function test_PRM_5_only_posting_writes_prescriptions(): void
    {
        $document = (int) $this->documentOf($this->sale['doc_id'])->id;

        foreach (['owner', 'manager', 'qp', 'cashier', 'support', ''] as $role) {
            $this->refused($role, "select record_prescription({$document}, '{\"level\": \"prescription_reference\", \"lines\": []}')");
        }
        $this->refused('owner', "insert into patients (tenant_id, legal_entity_id, branch_id, name, address, match_key, created_at)
            select tenant_id, legal_entity_id, id, 'X', 'Y', sha256('x'), now() from branches");
        // A cashier cannot add a photo.
        $this->refused('cashier', "insert into prescription_photos (tenant_id, legal_entity_id, branch_id, prescription_id, path, mime, bytes, sha256, added_at, added_by_user_id)
            select tenant_id, legal_entity_id, id, 1, 'y.jpg', 'image/jpeg', 1, sha256('y'), now(), 1 from branches");
    }

    public function test_PRM_5_prescriptions_never_edited_or_deleted(): void
    {
        foreach ([...self::PATIENT_TABLES, 'prescribers'] as $table) {
            $this->refused('owner', "delete from {$table}");
            $this->refused('owner', "update {$table} set branch_id = branch_id");
        }
    }

    public function test_PRM_5_raw_bytes_not_readable_and_documents_carry_no_rx(): void
    {
        $inbox = (int) $this->postingOf($this->sale['doc_id'])->inbox_id;

        foreach (['owner', 'cashier', 'support', 'device'] as $role) {
            $this->refused($role, 'select raw_bytes from inbox');
            $this->refused($role, 'select new_raw_bytes from sync_conflicts');
        }
        foreach (['owner', 'manager', 'qp', 'cashier', 'support', ''] as $role) {
            $this->refused($role, "select signed_bytes({$inbox})");
            $document = $this->as($role, fn () => DB::selectOne('select signed_document(?) as d', [$inbox])->d);
            $this->assertStringNotContainsString('Zubaida', $document);
            $this->assertStringNotContainsString('Saima', $document);
            $line = json_decode($document, true)['body']['lines'][0];
            $this->assertArrayNotHasKey('rx', $line);
            $this->assertArrayNotHasKey('dispensed_by_user_id', $line);
            $this->assertSame($this->sale['receipt_number'], json_decode($document, true)['receipt_number']);
        }
        $this->assertSame(
            hash('sha256', $this->bytesOf($this->sale)),
            $this->as('device', fn () => DB::selectOne("select encode(sha256(signed_bytes(?)), 'hex') as h", [$inbox])->h),
        );

        // Another store's document is not reachable by its number.
        $bravo = $this->makeTenant('bravo');
        $other = app(TenantTransaction::class)->run(new TenantContext(tenantId: $bravo['tenant_id'], role: 'device'),
            fn () => DB::selectOne('select signed_document(?) as d, signed_bytes(?) as b', [$inbox, $inbox]));
        $this->assertNull($other->d);
        $this->assertNull($other->b);
    }

    public function test_SAF_5_database_errors_are_logged_without_values(): void
    {
        $handler = new TestHandler;
        Log::getLogger()->pushHandler($handler);

        try {
            $this->as('device', fn () => DB::select('select ?::int as patient', ['Zubaida Khatoon']));
            $this->fail('The query should fail.');
        } catch (QueryException $e) {
            report($e);
        }

        $this->assertNotSame([], $handler->getRecords());
        $logged = implode("\n", array_map(fn ($r) => $r->formatted ?? json_encode($r->toArray()), $handler->getRecords()));
        $this->assertStringContainsString('22P02', $logged);
        $this->assertStringNotContainsString('Zubaida', $logged);
        $this->assertStringNotContainsString('Khatoon', $logged);
    }
}
