<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Models\Device;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

class RowLevelSecurityTest extends TestCase
{
    use SalesFixtures;

    /** Tables that are deliberately not tenant-owned. Each needs a reason. */
    private const GLOBAL_TABLES = [
        'migrations', // owner-only migration log (ENG-5); the app role has no grant on it
        'concepts', 'products', 'packs', // global catalog, read-only to the app role (core-tables.md section 3)
        'rule_versions', 'concept_classifications', // global, read-only to the app role (core-tables.md section 3, Q-055, Q-057)
        'concept_classification_history', // global, no grant to the app role (core-tables.md section 3, Q-230)
        'staff_users', // Netrex staff, global, read-only to the app role (core-tables.md section 19f, Q-187)
        'host_status', // one row per server, global, read-only to the app role (core-tables.md section 19g, Q-210)
        'catalog_link_queue', // the linking queue, global, no grant to the app role (core-tables.md section 19h, Q-213)
    ];

    public function test_TEN_1_app_role_is_not_owner_superuser_or_bypassrls(): void
    {
        $role = DB::selectOne(
            'select rolname, rolsuper, rolbypassrls, rolcreaterole, rolcreatedb
             from pg_roles where rolname = current_user'
        );

        $this->assertSame('pharmica_app', $role->rolname);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
        $this->assertFalse($role->rolcreaterole);
        $this->assertFalse($role->rolcreatedb);

        $this->assertFalse(DB::selectOne("select pg_has_role('pharmica_owner', 'MEMBER') as m")->m);

        $owned = $this->fixture()->select(
            "select c.relname from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and pg_get_userbyid(c.relowner) <> 'pharmica_owner'"
        );
        $this->assertSame([], $owned, 'Every relation in public is owned by pharmica_owner (migrations run as owner).');

        $functions = $this->fixture()->select(
            "select p.proname from pg_proc p
             join pg_namespace n on n.oid = p.pronamespace
             where n.nspname = 'public' and pg_get_userbyid(p.proowner) <> 'pharmica_owner'"
        );
        $this->assertSame([], $functions);

        $this->assertFalse(DB::selectOne("select has_schema_privilege('public', 'CREATE') as c")->c);
    }

    public function test_TEN_1_every_tenant_owned_table_has_forced_rls_and_policy(): void
    {
        $tables = $this->fixture()->table('pg_tables')->where('schemaname', 'public')->pluck('tablename')->all();
        $tenantOwned = $this->tenantOwnedTables();

        $this->assertNotEmpty($tenantOwned);

        foreach ($tables as $table) {
            if (in_array($table, self::GLOBAL_TABLES, true)) {
                continue;
            }

            $this->assertTrue(
                $table === 'tenants' || in_array($table, $tenantOwned, true),
                "{$table} is neither tenant-owned nor listed as a global table.",
            );

            $flags = $this->fixture()->selectOne(
                "select relrowsecurity, relforcerowsecurity from pg_class
                 where oid = ('public.' || quote_ident(?))::regclass",
                [$table],
            );
            $this->assertTrue($flags->relrowsecurity, "{$table}: row-level security is not enabled.");
            $this->assertTrue($flags->relforcerowsecurity, "{$table}: row-level security is not forced.");

            $policies = $this->fixture()->table('pg_policies')
                ->where('schemaname', 'public')->where('tablename', $table)->count();
            $this->assertGreaterThan(0, $policies, "{$table} has no policy.");
        }

        $migrationsGrants = DB::selectOne(
            "select has_table_privilege('migrations', 'SELECT') as s, has_table_privilege('migrations', 'INSERT') as i"
        );
        $this->assertFalse($migrationsGrants->s);
        $this->assertFalse($migrationsGrants->i);
    }

    public function test_TEN_1_raw_sql_as_app_role_sees_only_current_tenant(): void
    {
        $product = $this->makeProduct();
        foreach (['acme', 'bravo'] as $slug) {
            $tenant = $this->makeTenant($slug);
            $userId = $this->makeUser($tenant);
            $device = $this->makeDevice($tenant);
            $this->makeEnrolmentCodeRow($tenant, $userId);
            $this->makeRecoveryKeyRows($tenant, $device);
            $this->makePromoCodeRow($tenant);
            $this->makeBatch($tenant, $product['product_id']);
            $customer = $this->makeCustomer($tenant);
            $this->makePurchaseRows($tenant, $userId, $product);
            $this->makePrescriptionRows($tenant, $userId);

            // A posted, flagged sale (cash and udhaar, and cash rounding for a CASH_ROUNDING
            // posting fact, slice 6), a shift closing and a hash conflict fill the inbox and
            // ledger tables, khata, tender and posting-fact tables included. The line is 100
            // paisa, rounded by -4 to a total of 96, paid 46 cash + 50 udhaar (no TENDER_MISMATCH).
            // makePurchaseRows fills the slice 5a purchase, quick-receive and cost tables;
            // makeCountRows the slice 5b count tables.
            $sale = $this->sale($device, 1, [$this->saleLine(999_999, 1, 1)], body: [
                'customer' => ['kind' => 'existing', 'customer_id' => $customer],
                'tenders' => [['method' => 'cash', 'amount_paisa' => 46], ['method' => 'udhaar', 'amount_paisa' => 50]],
                'cash_rounding_paisa' => -4,
                'total_paisa' => 96,
            ]);
            $this->sendSale($device, $sale)->assertOk();
            $this->makeCountRows($tenant, $userId, $device, $product, $sale);
            $this->sendSale($device, $this->shiftClose($device, 2))->assertOk();
            // Slice 12 (Q-162): the sale filled sale_bills and sale_lines; a return of its line
            // fills return_lines, and an approval row fills approvals.
            $this->sendSale($device, $this->deviceDocument($device, 3, 'return', [
                'cashier_user_id' => $userId,
                'kind' => 'with_bill',
                'original' => ['sale_doc_id' => $sale['doc_id'], 'receipt_number' => $sale['receipt_number']],
                'returned_lines' => [['line_id' => (string) Str::uuid7(), 'original_line_id' => $sale['body']['lines'][0]['line_id'], 'quantity_base_units' => 1, 'refund_paisa' => 46]],
                'tenders' => [['method' => 'cash', 'amount_paisa' => -46]],
                'cash_rounding_paisa' => 0,
                'total_paisa' => -46,
            ]))->assertOk();
            $this->fixture()->insert(
                "insert into approvals (tenant_id, legal_entity_id, branch_id, id, action, device_id, approver_user_id, started_by_user_id, created_at)
                 values (?, ?, ?, ?, 'void_bill', ?, ?, ?, now())",
                [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], (string) Str::uuid7(), $device['device_id'], $userId, $userId],
            );
            $changed = $this->sale($device, 1, [$this->saleLine(999_999, 1, 2)], ['doc_id' => $sale['doc_id']]);
            $this->sendSale($device, $changed)->assertJsonPath('results.0.status', 'conflict');
        }

        $acmeId = $this->fixture()->selectOne("select id from tenants where slug = 'acme'")->id;
        $tables = $this->tenantOwnedTables();

        app(TenantTransaction::class)->run(new TenantContext(tenantId: $acmeId, role: 'manager'), function () use ($acmeId, $tables) {
            $this->assertEquals([(object) ['id' => $acmeId]], DB::select('select id from tenants'));

            foreach ($tables as $table) {
                $all = $this->fixture()->selectOne("select count(*) as n from \"{$table}\"")->n;
                $this->assertGreaterThan(1, $all, "fixture rows missing in {$table}");

                $visible = DB::select("select distinct tenant_id from \"{$table}\"");
                $this->assertEquals([(object) ['tenant_id' => $acmeId]], $visible, "{$table} leaks another tenant's rows.");
            }
        });
    }

    /** One promo code, with columns as in core-tables.md promo_codes (slice 10, Q-129). */
    private function makePromoCodeRow(array $tenant): void
    {
        $this->fixture()->insert(
            "insert into promo_codes (tenant_id, legal_entity_id, branch_id, code, percent_off, cap_paisa, valid_from, valid_to, active, created_at, updated_at)
             values (?, ?, ?, 'PILOT10', 10, 10000, '2026-12-01', '2026-12-31', true, now(), now())",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id']],
        );
    }

    /** One prescription with its people, line and photo, as in core-tables.md section 19j (slice 22b). */
    private function makePrescriptionRows(array $tenant, int $userId): void
    {
        $db = $this->fixture();
        $tenancy = [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id']];
        $key = hash('sha256', 'fixture');
        $prescriber = $db->selectOne("insert into prescribers (tenant_id, legal_entity_id, branch_id, name, registration_number, match_key, created_at) values (?, ?, ?, 'Dr A', '1', decode(?, 'hex'), now()) returning id", [...$tenancy, $key])->id;
        $patient = $db->selectOne("insert into patients (tenant_id, legal_entity_id, branch_id, name, address, match_key, created_at) values (?, ?, ?, 'B', 'C', decode(?, 'hex'), now()) returning id", [...$tenancy, $key])->id;
        $document = $db->selectOne('select min(id) as id from documents where tenant_id = ?', [$tenant['tenant_id']])->id;
        $prescription = $db->selectOne(
            "insert into prescriptions (tenant_id, legal_entity_id, branch_id, document_id, level, prescriber_name, prescriber_id, patient_id, original_reference) values (?, ?, ?, ?, 'full_record', 'Dr A', ?, ?, 'R1') returning id",
            [...$tenancy, $document, $prescriber, $patient],
        )->id;
        $db->insert(
            'insert into prescription_lines (tenant_id, legal_entity_id, branch_id, prescription_id, line_id, product_id, quantity_base_units) select ?, ?, ?, ?, ?, id, 1 from products where is_suspense',
            [...$tenancy, $prescription, (string) Str::uuid7()],
        );
        $db->insert(
            "insert into prescription_photos (tenant_id, legal_entity_id, branch_id, prescription_id, path, mime, bytes, sha256, added_at, added_by_user_id) values (?, ?, ?, ?, 'a.jpg', 'image/jpeg', 1, decode(?, 'hex'), now(), ?)",
            [...$tenancy, $prescription, $key, $userId],
        );

        // One entry of the controlled register, as in core-tables.md section 19k (slice 22c).
        $db->insert(
            "insert into register_entries (tenant_id, legal_entity_id, branch_id, number, kind, product_id, document_id, quantity_base_units, balance_base_units, counted, late, reissued, occurred_at, numbered_at)
             select ?, ?, ?, 1, 'opening', id, ?, 0, 0, false, false, false, now(), now() from products where is_suspense",
            [...$tenancy, $document],
        );

        // One substitute a QP confirmed, as in core-tables.md section 19l (slice 24).
        $db->insert(
            'insert into sale_substitutions (tenant_id, legal_entity_id, branch_id, document_id, line_id, product_id, requested_product_id, confirmed_by_user_id, dispensed_by_user_id)
             select ?, ?, ?, ?, ?, id, id, ?, ? from products where is_suspense',
            [...$tenancy, $document, (string) Str::uuid7(), $userId, $userId],
        );
    }

    /** One unbound enrolment code, with columns as in core-tables.md enrolment_codes (Q-058). */
    private function makeEnrolmentCodeRow(array $tenant, int $userId): void
    {
        $this->fixture()->insert(
            "insert into enrolment_codes (tenant_id, legal_entity_id, branch_id, code_hash, device_id, created_by_user_id, expires_at, used_at)
             values (?, ?, ?, decode(?, 'hex'), null, ?, now() + interval '15 minutes', null)",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], bin2hex(random_bytes(32)), $userId],
        );
    }

    /**
     * The tenant recovery key and one database key backup of the device, with columns as in
     * core-tables.md tenant_keys and device_key_backups (slice 7, Q-047, Q-048, Q-084).
     */
    private function makeRecoveryKeyRows(array $tenant, array $device): void
    {
        $recovery = sodium_crypto_box_keypair();
        $kek = sodium_crypto_secretbox_keygen();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $this->fixture()->insert(
            "insert into tenant_keys (tenant_id, recovery_public_key, recovery_secret_sealed, created_at)
             values (?, decode(?, 'hex'), decode(?, 'hex'), now())",
            [
                $tenant['tenant_id'],
                bin2hex(sodium_crypto_box_publickey($recovery)),
                bin2hex($nonce.sodium_crypto_secretbox(sodium_crypto_box_secretkey($recovery), $nonce, $kek)),
            ],
        );
        $this->fixture()->insert(
            "insert into device_key_backups (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, sealed_key, created_at)
             values (?, ?, ?, ?, ?, decode(?, 'hex'), now())",
            [
                $tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $device['device_id'], $device['install_epoch'],
                bin2hex(sodium_crypto_box_seal(random_bytes(32), sodium_crypto_box_publickey($recovery))),
            ],
        );
    }

    /**
     * Slice 5a rows (STK-3, STK-6, Q-092 to Q-095), with columns as in core-tables.md sections 3, 16
     * and 17: the product activated with a trade price, its cost state, a supplier, a posted purchase
     * with one line and a posted quick-receive with one line, each with its back-office document.
     */
    private function makePurchaseRows(array $tenant, int $userId, array $product): void
    {
        $db = $this->fixture();
        $tenancy = [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id']];

        $db->insert(
            'insert into tenant_products (tenant_id, legal_entity_id, branch_id, product_id, activated_at, trade_price_paisa, trade_price_units)
             values (?, ?, ?, ?, now(), 9000, 10)',
            [...$tenancy, $product['product_id']],
        );
        $db->insert(
            'insert into product_costs (tenant_id, legal_entity_id, branch_id, product_id, counted, value_paisa, rate_amount_paisa, rate_units, change_xid)
             values (?, ?, ?, ?, false, 0, 9000, 10, pg_current_xact_id())',
            [...$tenancy, $product['product_id']],
        );
        $supplierId = $db->selectOne(
            "insert into suppliers (tenant_id, legal_entity_id, branch_id, name) values (?, ?, ?, 'Muller & Phipps') returning id",
            $tenancy,
        )->id;

        $document = fn (string $docType) => $db->selectOne(
            "insert into documents (tenant_id, legal_entity_id, branch_id, doc_type, source, created_by_user_id, occurred_at, business_date, posted_at)
             values (?, ?, ?, ?, 'back_office', ?, now(), current_date, now()) returning id",
            [...$tenancy, $docType, $userId],
        )->id;

        $invoiceId = $db->selectOne(
            "insert into supplier_invoices (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, invoice_number, invoice_date, tax_profile)
             values (?, ?, ?, ?, ?, 'INV-1', current_date, 'unregistered') returning id",
            [...$tenancy, $document('purchase'), $supplierId],
        )->id;
        $db->insert(
            'insert into supplier_invoice_lines (tenant_id, legal_entity_id, branch_id, supplier_invoice_id, line_no, product_id, pack_id,
                 billed_packs, bonus_packs, rate_paisa, discount_paisa, tax_paisa)
             values (?, ?, ?, ?, 1, ?, ?, 1, 0, 9000, 0, 0)',
            [...$tenancy, $invoiceId, $product['product_id'], $product['pack_id']],
        );

        $receiveId = $db->selectOne(
            'insert into quick_receives (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, received_at)
             values (?, ?, ?, ?, ?, now()) returning id',
            [...$tenancy, $document('quick_receive'), $supplierId],
        )->id;
        $db->insert(
            'insert into quick_receive_lines (tenant_id, legal_entity_id, branch_id, quick_receive_id, product_id, pack_id, packs, rate_paisa)
             values (?, ?, ?, ?, ?, ?, 1, 9000)',
            [...$tenancy, $receiveId, $product['product_id'], $product['pack_id']],
        );

        // Slice 13a (Q-175): a receipt lot replaced by a lot correction, and its replacement.
        $correctionId = $db->selectOne(
            "insert into lot_corrections (tenant_id, legal_entity_id, branch_id, kind, user_id, created_at)
             values (?, ?, ?, 'lot', ?, now()) returning id",
            [...$tenancy, $userId],
        )->id;
        $purchase = $db->selectOne('select document_id from supplier_invoices where id = ?', [$invoiceId])->document_id;
        foreach ([$correctionId, null] as $replacedBy) {
            $db->insert(
                'insert into receipt_lots (tenant_id, legal_entity_id, branch_id, document_id, product_id, batch_id, not_printed, printed_mrp_paisa,
                                           units_base_units, margin_pack_units, received_at, supplier_id, replaced_by_correction_id)
                 values (?, ?, ?, ?, ?, null, true, null, 10, 10, now(), ?, ?)',
                [...$tenancy, $purchase, $product['product_id'], $supplierId, $replacedBy],
            );
        }

        // Slice 13b (RET-4, Q-174): a return to a distributor with a credited line, and a shelf-check mark.
        $returnId = $db->selectOne(
            'insert into supplier_returns (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, returned_at, created_by_user_id)
             values (?, ?, ?, ?, ?, now(), ?) returning id',
            [...$tenancy, $document('supplier_return'), $supplierId, $userId],
        )->id;
        $returnLineId = $db->selectOne(
            "insert into supplier_return_lines (tenant_id, legal_entity_id, branch_id, supplier_return_id, line_id, product_id, pack_id,
                 units_base_units, reason, from_state, cost_paisa)
             values (?, ?, ?, ?, gen_random_uuid(), ?, ?, 10, 'expired', 'saleable', 9000) returning id",
            [...$tenancy, $returnId, $product['product_id'], $product['pack_id']],
        )->id;
        $db->insert(
            "insert into supplier_return_settlements (tenant_id, legal_entity_id, branch_id, supplier_return_line_id, document_id, kind,
                 units_base_units, cost_paisa, credit_paisa, tax_paisa, credit_note_number, credit_note_date, created_by_user_id)
             values (?, ?, ?, ?, ?, 'credit', 10, 9000, 8000, 0, 'CN-1', current_date, ?)",
            [...$tenancy, $returnLineId, $document('supplier_return_credit'), $userId],
        );
        $db->insert(
            "insert into stock_marks (tenant_id, legal_entity_id, branch_id, product_id, kind, marked_at, created_by_user_id, change_xid)
             values (?, ?, ?, ?, 'old_stock_gone', now(), ?, pg_current_xact_id())",
            [...$tenancy, $product['product_id'], $userId],
        );

        // Slice 25 (RX-5; Q-222 to Q-227): a recall with one batch number and its shelf check.
        $recallId = $db->selectOne(
            "insert into recalls (tenant_id, legal_entity_id, branch_id, product_id, issued_by, issued_on, reason, recorded_at, recorded_by_user_id, change_xid)
             values (?, ?, ?, ?, 'drap', current_date, 'Test', now(), ?, pg_current_xact_id()) returning id",
            [...$tenancy, $product['product_id'], $userId],
        )->id;
        $recallBatchId = $db->selectOne(
            "insert into recall_batches (tenant_id, legal_entity_id, branch_id, recall_id, number, number_key) values (?, ?, ?, ?, 'r1', 'R1') returning id",
            [...$tenancy, $recallId],
        )->id;
        $db->insert(
            'insert into recall_pulls (tenant_id, legal_entity_id, branch_id, recall_batch_id, document_id, units_base_units, pulled_at, pulled_by_user_id, change_xid)
             values (?, ?, ?, ?, ?, 0, now(), ?, pg_current_xact_id())',
            [...$tenancy, $recallBatchId, $document('recall_pull'), $userId],
        );

        // Slice 14 (ACC-1, ACC-2, ACC-5; Q-181 to Q-183): a closed day, a payment to the
        // distributor with its sub-ledger entry and balance, and a reconciliation run with a difference.
        $db->insert(
            "insert into business_days (tenant_id, legal_entity_id, branch_id, business_date, closed_at, closed_by, open_shifts)
             values (?, ?, ?, current_date - 3, now(), 'all_shifts_closed', '[]')",
            $tenancy,
        );
        $paymentDocument = $document('supplier_payment');
        $db->insert(
            "insert into supplier_payments (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, amount_paisa, paid_on, method, reference, created_by_user_id)
             values (?, ?, ?, ?, ?, 500, current_date, 'cash', null, ?)",
            [...$tenancy, $paymentDocument, $supplierId, $userId],
        );
        $db->insert(
            'insert into supplier_entries (tenant_id, legal_entity_id, branch_id, supplier_id, document_id, amount_paisa, occurred_at, business_date, posted_at)
             values (?, ?, ?, ?, ?, -500, now(), current_date, now())',
            [...$tenancy, $supplierId, $paymentDocument],
        );
        $db->insert(
            'insert into supplier_balances (tenant_id, legal_entity_id, branch_id, supplier_id, balance_paisa) values (?, ?, ?, ?, -500)',
            [...$tenancy, $supplierId],
        );
        $runId = $db->selectOne(
            "insert into reconciliation_runs (tenant_id, legal_entity_id, branch_id, started_at, finished_at, trigger, difference_count)
             values (?, ?, ?, now(), now(), 'nightly', 1) returning id",
            $tenancy,
        )->id;
        $db->insert(
            "insert into reconciliation_differences (tenant_id, legal_entity_id, branch_id, run_id, check_name, subject, expected, found, details)
             values (?, ?, ?, ?, 'khata', 'customer 1', '0', '1', '{}')",
            [...$tenancy, $runId],
        );

        // Slice 15 (AUD-1, PRM-1, PRM-4; Q-184 to Q-187): an audit event, a closed audit window,
        // a permission choice and a support grant, with columns as in core-tables.md section 19f.
        $db->insert(
            "insert into audit_events (tenant_id, legal_entity_id, branch_id, actor_user_id, action, outcome, subject_type, subject_id, after)
             values (?, ?, ?, ?, 'user.role', 'done', 'user', '1', '{\"role\": \"manager\"}')",
            [...$tenancy, $userId],
        );
        $db->insert(
            "insert into audit_windows (tenant_id, window_date, audit_count, inbox_count, previous_sha256, sha256, closed_at)
             values (?, current_date - 1, 0, 0, decode(repeat('00', 32), 'hex'), decode(repeat('ab', 32), 'hex'), now())",
            [$tenant['tenant_id']],
        );
        $db->insert(
            "insert into role_permissions (tenant_id, role, permission, allowed, updated_at, updated_by_user_id)
             values (?, 'cashier', 'reports', true, now(), ?)",
            [$tenant['tenant_id'], $userId],
        );
        $db->insert(
            "insert into support_grants (tenant_id, granted_by_user_id, granted_at, ends_at, allow_changes)
             values (?, ?, now(), now() + interval '1 hour', false)",
            [$tenant['tenant_id'], $userId],
        );
    }

    /**
     * A posted stock count with one line, one device mark and one late-bill adjustment by the
     * tenant's posted sale, with columns as in core-tables.md section 18 (slice 5b, Q-098, Q-105).
     */
    private function makeCountRows(array $tenant, int $userId, array $device, array $product, array $sale): void
    {
        $db = $this->fixture();
        $tenancy = [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id']];

        $documentId = $db->selectOne(
            "insert into documents (tenant_id, legal_entity_id, branch_id, doc_type, source, created_by_user_id, occurred_at, business_date, posted_at)
             values (?, ?, ?, 'stock_count', 'back_office', ?, now(), current_date, now()) returning id",
            [...$tenancy, $userId],
        )->id;
        $countId = $db->selectOne(
            "insert into stock_counts (tenant_id, legal_entity_id, branch_id, document_id, started_at, counted_at)
             values (?, ?, ?, ?, now() - interval '5 minutes', now()) returning id",
            [...$tenancy, $documentId],
        )->id;
        $db->insert(
            'insert into stock_count_lines (tenant_id, legal_entity_id, branch_id, stock_count_id, product_id, counted_units, ledger_units, first_count)
             values (?, ?, ?, ?, ?, 5, 0, true)',
            [...$tenancy, $countId, $product['product_id']],
        );
        $db->insert(
            'insert into stock_count_marks (tenant_id, legal_entity_id, branch_id, stock_count_id, device_id, install_epoch, posted_through_sequence)
             values (?, ?, ?, ?, ?, ?, 0)',
            [...$tenancy, $countId, $device['device_id'], $device['install_epoch']],
        );
        $saleDocumentId = $this->documentOf($sale['doc_id'])->id;
        $db->insert(
            'insert into stock_count_adjustments (tenant_id, legal_entity_id, branch_id, stock_count_id, product_id, sale_document_id, line_id, units, amount_paisa)
             values (?, ?, ?, ?, ?, ?, ?, 1, 900)',
            [...$tenancy, $countId, $product['product_id'], $saleDocumentId, $sale['body']['lines'][0]['line_id']],
        );
    }

    public function test_TEN_1_app_role_cannot_disable_rls_or_alter_tables(): void
    {
        $statements = [
            'alter table devices disable row level security',
            'alter table devices no force row level security',
            'drop policy tenant_isolation on devices',
            'alter table devices add column x int',
            'create table sneaky (id int)',
        ];

        foreach ($statements as $sql) {
            try {
                DB::statement($sql);
                $this->fail("App role was allowed to run: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('42501', $e->getMessage(), $sql); // insufficient_privilege
            }
        }

        $this->makeTenant('acme');

        try {
            DB::transaction(function () {
                DB::statement('set local row_security = off');
                DB::select('select * from devices');
            });
            $this->fail('row_security = off let the app role read a protected table.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('row-level security', $e->getMessage());
        }
    }

    public function test_TEN_1_eloquent_scope_adds_tenant_predicate(): void
    {
        $acme = $this->makeTenant('acme');
        $bravo = $this->makeTenant('bravo');
        $this->makeDevice($acme, 'W1');
        $this->makeDevice($bravo, 'W1');

        // Without context the application wall fails closed on its own.
        $this->assertStringContainsString('false', Device::query()->toSql());

        app(TenantTransaction::class)->run(new TenantContext(tenantId: $acme['tenant_id'], role: 'manager'), function () use ($acme) {
            $query = Device::query();
            $this->assertStringContainsString('"devices"."tenant_id" = ?', $query->toSql());
            $this->assertSame([$acme['tenant_id']], $query->getBindings());
            $this->assertSame([$acme['tenant_id']], Device::query()->pluck('tenant_id')->all());
        });
    }

    public function test_TEN_2_missing_context_returns_no_rows_and_rejects_writes(): void
    {
        $acme = $this->makeTenant('acme');
        $device = $this->makeDevice($acme);

        foreach ($this->tenantOwnedTables() as $table) {
            // tenant_id only: the role may not read every column (raw signed bytes, section 19j).
            $this->assertSame([], DB::select("select tenant_id from \"{$table}\""), "{$table} returned rows without context.");
        }
        $this->assertSame([], DB::select('select id from tenants'));

        // An empty setting (what remains after an earlier SET LOCAL ends) also fails closed.
        DB::transaction(function () {
            DB::select("select set_config('app.tenant_id', '', true)");
            $this->assertSame([], DB::select('select id from devices'));
        });

        try {
            DB::insert(
                "insert into device_epochs (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, public_key, registered_at)
                 values (?, ?, ?, ?, 2, decode(repeat('ab', 32), 'hex'), now())",
                [$acme['tenant_id'], $acme['legal_entity_id'], $acme['branch_id'], $device['device_id']],
            );
            $this->fail('Insert without tenant context was accepted.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('row-level security', $e->getMessage());
        }
    }

    public function test_TEN_2_policies_read_context_through_subselect(): void
    {
        foreach (array_merge(['tenants'], $this->tenantOwnedTables()) as $table) {
            $policy = $this->fixture()->table('pg_policies')
                ->where('schemaname', 'public')
                ->where('tablename', $table)
                ->where('policyname', 'tenant_isolation')
                ->first();

            $this->assertNotNull($policy, "{$table} has no tenant_isolation policy.");
            $this->assertSame('{public}', $policy->roles, "{$table}: tenant_isolation must apply to every role.");

            foreach (['qual', 'with_check'] as $expr) {
                if ($expr === 'with_check' && $policy->cmd === 'SELECT') {
                    continue;
                }
                $this->assertMatchesRegularExpression(
                    "/\\(\\s*SELECT\\s+\\(?NULLIF\\(current_setting\\('app\\.tenant_id'::text, true\\), ''::text\\)\\)?::bigint/i",
                    (string) $policy->{$expr},
                    "{$table}.{$expr} does not read app.tenant_id through a sub-select.",
                );
            }
        }
    }
}
