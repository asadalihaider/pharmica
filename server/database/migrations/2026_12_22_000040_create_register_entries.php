<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 22c (SAF-4, STK-7, PRM-5, RX-5; Q-242 to Q-248; core-tables.md section 19k): the
 * controlled register, the one function that writes it, the balances the nightly check reads, and
 * the `register` reconciliation check.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE register_entries (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                id bigint GENERATED ALWAYS AS IDENTITY,
                number bigint NOT NULL CHECK (number > 0),
                kind text NOT NULL CHECK (kind IN ('movement', 'opening', 'discrepancy')),
                product_id bigint NOT NULL REFERENCES products (id),
                document_id bigint NOT NULL,
                line_id uuid,
                batch_id bigint,
                quantity_base_units bigint NOT NULL,
                missing_base_units bigint CHECK (missing_base_units > 0),
                balance_base_units bigint NOT NULL,
                counted boolean NOT NULL,
                late boolean NOT NULL,
                reissued boolean NOT NULL,
                occurred_at timestamptz NOT NULL,
                numbered_at timestamptz NOT NULL,
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, branch_id, number),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id),
                CONSTRAINT register_entries_kind_quantity CHECK (
                    CASE kind WHEN 'movement' THEN quantity_base_units <> 0 WHEN 'discrepancy' THEN quantity_base_units = 0 ELSE true END),
                CONSTRAINT register_entries_missing CHECK ((kind = 'discrepancy') = (missing_base_units IS NOT NULL))
            );
            CREATE INDEX register_entries_product ON register_entries (tenant_id, branch_id, product_id, number);
            CREATE INDEX register_entries_numbered_at ON register_entries (tenant_id, branch_id, numbered_at);

            -- TEN-2 as everywhere, and PRM-5 for the application, as on prescriptions.
            ALTER TABLE register_entries ENABLE ROW LEVEL SECURITY;
            ALTER TABLE register_entries FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON register_entries
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));
            CREATE POLICY patient_data_readers ON register_entries AS RESTRICTIVE TO pharmica_app
                USING ((SELECT current_setting('app.user_role', true)) IN ('owner', 'manager', 'qp'))
                WITH CHECK ((SELECT current_setting('app.user_role', true)) IN ('owner', 'manager', 'qp'));
            GRANT SELECT ON register_entries TO pharmica_app;

            CREATE FUNCTION record_register_entries(p_document_id bigint, p_movements jsonb, p_epoch_started_at timestamptz)
            RETURNS TABLE (r_line_id uuid, r_kind text, r_number bigint, r_missing_base_units bigint, r_late boolean, r_reissued boolean)
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
            DECLARE
                d record;
                m record;
                v_number bigint;
                v_now timestamptz;
                v_balances jsonb := '{}';
                v_balance bigint;
                v_last bigint;
                v_counted boolean;
                v_late boolean;
                v_reissued boolean;
            BEGIN
                SELECT tenant_id, legal_entity_id, branch_id, id, doc_type, occurred_at, posted_at INTO STRICT d
                FROM documents WHERE id = p_document_id;
                IF d.posted_at <> now() THEN
                    RAISE EXCEPTION 'only the transaction that posts a document enters it in the register';
                END IF;

                -- Numbers follow posting order without gaps: one writer per branch until commit.
                PERFORM pg_advisory_xact_lock(hashtextextended('register:' || d.tenant_id || ':' || d.branch_id, 0));
                v_now := clock_timestamp();
                SELECT coalesce(max(e.number), 0) INTO v_number FROM register_entries e WHERE e.branch_id = d.branch_id;
                v_reissued := coalesce(d.occurred_at < p_epoch_started_at AND v_now >= p_epoch_started_at, false);

                FOR m IN
                    SELECT (x ->> 'product_id')::bigint AS product_id, (x ->> 'batch_id')::bigint AS batch_id, (x ->> 'line_id')::uuid AS line_id,
                           (x ->> 'quantity_base_units')::bigint AS quantity, (x ->> 'missing_base_units')::bigint AS missing
                    FROM jsonb_array_elements(p_movements) WITH ORDINALITY AS t (x, n) ORDER BY n
                LOOP
                    SELECT coalesce((SELECT c.counted FROM product_costs c WHERE c.branch_id = d.branch_id AND c.product_id = m.product_id), false)
                           OR d.doc_type IN ('opening_stock', 'stock_count') INTO v_counted;

                    IF v_balances ? m.product_id::text THEN
                        v_balance := (v_balances ->> m.product_id::text)::bigint;
                    ELSE
                        -- What the store held before these movements, which stock_balances already has (Q-242).
                        SELECT coalesce(sum(b.quantity_base_units), 0) INTO v_balance FROM stock_balances b
                        WHERE b.branch_id = d.branch_id AND b.product_id = m.product_id AND b.stock_state IN ('saleable', 'quarantine');
                        SELECT v_balance - sum((x ->> 'quantity_base_units')::bigint) INTO v_balance
                        FROM jsonb_array_elements(p_movements) x WHERE (x ->> 'product_id')::bigint = m.product_id;
                        SELECT e.balance_base_units INTO v_last FROM register_entries e
                        WHERE e.branch_id = d.branch_id AND e.product_id = m.product_id ORDER BY e.number DESC LIMIT 1;

                        -- The register starts, or takes the stock up again, by itself (Q-245).
                        IF v_last IS DISTINCT FROM v_balance THEN
                            v_number := v_number + 1;
                            INSERT INTO register_entries (tenant_id, legal_entity_id, branch_id, number, kind, product_id, document_id,
                                quantity_base_units, balance_base_units, counted, late, reissued, occurred_at, numbered_at)
                            VALUES (d.tenant_id, d.legal_entity_id, d.branch_id, v_number, 'opening', m.product_id, d.id,
                                v_balance - coalesce(v_last, 0), v_balance, v_counted, false, false, d.occurred_at, v_now);
                        END IF;
                    END IF;

                    v_balance := v_balance + m.quantity;
                    v_balances := v_balances || jsonb_build_object(m.product_id::text, v_balance);
                    v_late := EXISTS (
                        SELECT 1 FROM register_entries e
                        WHERE e.branch_id = d.branch_id AND e.product_id = m.product_id AND e.kind = 'movement' AND e.document_id <> d.id
                          AND least(e.occurred_at, e.numbered_at) > d.occurred_at);

                    v_number := v_number + 1;
                    INSERT INTO register_entries (tenant_id, legal_entity_id, branch_id, number, kind, product_id, document_id, line_id, batch_id,
                        quantity_base_units, balance_base_units, counted, late, reissued, occurred_at, numbered_at)
                    VALUES (d.tenant_id, d.legal_entity_id, d.branch_id, v_number, 'movement', m.product_id, d.id, m.line_id, m.batch_id,
                        m.quantity, v_balance, v_counted, v_late, v_reissued, d.occurred_at, v_now);
                    RETURN QUERY SELECT m.line_id, 'movement', v_number, NULL::bigint, v_late, v_reissued;

                    IF m.missing > 0 THEN
                        v_number := v_number + 1;
                        INSERT INTO register_entries (tenant_id, legal_entity_id, branch_id, number, kind, product_id, document_id, line_id, batch_id,
                            quantity_base_units, missing_base_units, balance_base_units, counted, late, reissued, occurred_at, numbered_at)
                        VALUES (d.tenant_id, d.legal_entity_id, d.branch_id, v_number, 'discrepancy', m.product_id, d.id, m.line_id, m.batch_id,
                            0, m.missing, v_balance, v_counted, v_late, v_reissued, d.occurred_at, v_now);
                        RETURN QUERY SELECT m.line_id, 'discrepancy', v_number, m.missing, v_late, v_reissued;
                    END IF;
                END LOOP;
            END;
            $$;

            CREATE FUNCTION register_balances(p_branch_id bigint) RETURNS TABLE (product_id bigint, balance_base_units bigint)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public AS $$
                SELECT DISTINCT ON (e.product_id) e.product_id, e.balance_base_units
                FROM register_entries e WHERE e.branch_id = p_branch_id ORDER BY e.product_id, e.number DESC;
            $$;

            REVOKE ALL ON FUNCTION record_register_entries(bigint, jsonb, timestamptz), register_balances(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION record_register_entries(bigint, jsonb, timestamptz), register_balances(bigint) TO pharmica_app;

            ALTER TABLE reconciliation_differences DROP CONSTRAINT reconciliation_differences_check_name_check;
            ALTER TABLE reconciliation_differences ADD CONSTRAINT reconciliation_differences_check_name_check
                CHECK (check_name IN ('stock_quantity', 'stock_value', 'lots', 'khata', 'distributor', 'shift_closing', 'register'));
        SQL);
    }
};
