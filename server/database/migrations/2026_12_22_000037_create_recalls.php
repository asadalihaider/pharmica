<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 25 (RX-5, SAF-1; Q-222 to Q-227; core-tables.md section 19i): recalls with their batch
 * numbers and shelf checks, and the `recall_pull` back-office document.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
            ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check
                CHECK (doc_type IN ('sale', 'payout', 'shift_close', 'khata_payment', 'return', 'sale_void', 'sale_cancel',
                    'purchase', 'quick_receive', 'opening_stock', 'stock_count', 'quarantine_release', 'quarantine_write_off',
                    'supplier_return', 'supplier_return_credit', 'supplier_return_cancel', 'supplier_payment', 'recall_pull'));

            CREATE TABLE recalls (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                product_id bigint NOT NULL REFERENCES products (id),
                issued_by text NOT NULL CHECK (issued_by IN ('drap', 'manufacturer', 'distributor', 'other')),
                issued_on date NOT NULL,
                reference text,
                reason text NOT NULL CHECK (btrim(reason) <> ''),
                recorded_at timestamptz NOT NULL,
                recorded_by_user_id bigint NOT NULL,
                withdrawn_at timestamptz,
                withdrawn_by_user_id bigint,
                withdrawn_reason text CHECK (btrim(withdrawn_reason) <> ''),
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, recorded_by_user_id) REFERENCES users (tenant_id, id),
                FOREIGN KEY (tenant_id, withdrawn_by_user_id) REFERENCES users (tenant_id, id),
                CONSTRAINT recalls_withdrawal CHECK (num_nonnulls(withdrawn_at, withdrawn_by_user_id, withdrawn_reason) IN (0, 3))
            );
            CREATE INDEX recalls_product ON recalls (tenant_id, branch_id, product_id);
            CREATE INDEX recalls_change_xid ON recalls (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON recalls
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            -- A recall is withdrawn once; nothing else about it ever changes (Q-227).
            CREATE FUNCTION recalls_withdraw_once() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.withdrawn_at IS NOT NULL OR NEW.withdrawn_at IS NULL
                   OR (NEW.tenant_id, NEW.legal_entity_id, NEW.branch_id, NEW.id, NEW.product_id, NEW.issued_by, NEW.issued_on,
                       NEW.reference, NEW.reason, NEW.recorded_at, NEW.recorded_by_user_id)
                      IS DISTINCT FROM
                      (OLD.tenant_id, OLD.legal_entity_id, OLD.branch_id, OLD.id, OLD.product_id, OLD.issued_by, OLD.issued_on,
                       OLD.reference, OLD.reason, OLD.recorded_at, OLD.recorded_by_user_id) THEN
                    RAISE EXCEPTION 'a recall is only withdrawn, once, and nothing else changes';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER recalls_withdraw_once BEFORE UPDATE ON recalls
                FOR EACH ROW EXECUTE FUNCTION recalls_withdraw_once();

            CREATE TABLE recall_batches (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                recall_id bigint NOT NULL,
                number text NOT NULL CHECK (number <> '' AND number = btrim(number)),
                number_key text NOT NULL CHECK (number_key = upper(number)),
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, recall_id, number_key),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, recall_id) REFERENCES recalls (tenant_id, id)
            );
            CREATE INDEX recall_batches_number ON recall_batches (tenant_id, branch_id, number_key);

            CREATE TABLE recall_pulls (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                recall_batch_id bigint NOT NULL,
                document_id bigint NOT NULL,
                units_base_units bigint NOT NULL CHECK (units_base_units >= 0),
                pulled_at timestamptz NOT NULL,
                pulled_by_user_id bigint NOT NULL,
                change_xid xid8 NOT NULL,
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, document_id),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, recall_batch_id) REFERENCES recall_batches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, pulled_by_user_id) REFERENCES users (tenant_id, id)
            );
            CREATE INDEX recall_pulls_batch ON recall_pulls (tenant_id, recall_batch_id);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON recall_pulls
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();
        SQL);

        foreach (['recalls', 'recall_batches', 'recall_pulls'] as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                    WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
                GRANT SELECT, INSERT ON {$table} TO pharmica_app;
            SQL);
        }

        DB::unprepared('GRANT UPDATE (withdrawn_at, withdrawn_by_user_id, withdrawn_reason) ON recalls TO pharmica_app;');
    }
};
