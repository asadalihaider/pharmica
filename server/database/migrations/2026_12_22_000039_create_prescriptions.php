<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 22b (RX-1, RX-4, SAF-5, PRM-3, PRM-5; Q-234 to Q-240; core-tables.md section 19j):
 * prescribers, patients, prescriptions with their lines and photos, readable by role; the one
 * function that writes them; and signed bytes read only through functions that keep prescriptions
 * out of every screen.
 */
return new class extends Migration
{
    private const TENANCY = <<<'SQL'
        tenant_id bigint NOT NULL,
        legal_entity_id bigint NOT NULL,
        branch_id bigint NOT NULL,
        id bigint GENERATED ALWAYS AS IDENTITY,
        PRIMARY KEY (tenant_id, id),
        FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
        FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
        SQL;

    public function up(): void
    {
        $tenancy = self::TENANCY;

        DB::unprepared(<<<SQL
            CREATE TABLE prescribers (
                {$tenancy}
                client_uuid uuid,
                name text NOT NULL,
                registration_number text NOT NULL,
                match_key bytea NOT NULL CHECK (octet_length(match_key) = 32),
                created_at timestamptz NOT NULL,
                change_xid xid8 NOT NULL,
                UNIQUE (tenant_id, match_key)
            );
            CREATE INDEX prescribers_change_xid ON prescribers (tenant_id, change_xid);
            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON prescribers
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            CREATE TABLE patients (
                {$tenancy}
                client_uuid uuid,
                name text NOT NULL,
                address text NOT NULL,
                match_key bytea NOT NULL CHECK (octet_length(match_key) = 32),
                created_at timestamptz NOT NULL,
                UNIQUE (tenant_id, match_key)
            );

            CREATE TABLE prescriptions (
                {$tenancy}
                document_id bigint NOT NULL,
                level text NOT NULL CHECK (level IN ('prescription_reference', 'full_record')),
                prescriber_name text,
                prescription_number text,
                prescriber_id bigint,
                patient_id bigint,
                original_reference text,
                FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
                FOREIGN KEY (tenant_id, prescriber_id) REFERENCES prescribers (tenant_id, id),
                FOREIGN KEY (tenant_id, patient_id) REFERENCES patients (tenant_id, id),
                CONSTRAINT prescriptions_level_fields CHECK (
                    CASE level WHEN 'full_record' THEN prescription_number IS NULL AND original_reference IS NOT NULL
                               ELSE prescription_number IS NOT NULL AND original_reference IS NULL
                                    AND prescriber_id IS NULL AND patient_id IS NULL END)
            );
            CREATE INDEX prescriptions_document ON prescriptions (tenant_id, document_id);
            CREATE INDEX prescriptions_patient ON prescriptions (tenant_id, patient_id) WHERE patient_id IS NOT NULL;

            CREATE TABLE prescription_lines (
                {$tenancy}
                prescription_id bigint NOT NULL,
                line_id uuid NOT NULL,
                product_id bigint NOT NULL REFERENCES products (id),
                batch_id bigint,
                quantity_base_units bigint NOT NULL CHECK (quantity_base_units > 0),
                directions text,
                dispensed_by_user_id bigint,
                UNIQUE (tenant_id, prescription_id, line_id),
                FOREIGN KEY (tenant_id, prescription_id) REFERENCES prescriptions (tenant_id, id),
                FOREIGN KEY (tenant_id, batch_id) REFERENCES batches (tenant_id, id)
            );

            CREATE TABLE prescription_photos (
                {$tenancy}
                prescription_id bigint NOT NULL,
                path text NOT NULL,
                mime text NOT NULL CHECK (mime IN ('image/jpeg', 'image/png')),
                bytes bigint NOT NULL CHECK (bytes > 0),
                sha256 bytea NOT NULL CHECK (octet_length(sha256) = 32),
                added_at timestamptz NOT NULL,
                added_by_user_id bigint NOT NULL,
                UNIQUE (tenant_id, path),
                FOREIGN KEY (tenant_id, prescription_id) REFERENCES prescriptions (tenant_id, id),
                FOREIGN KEY (tenant_id, added_by_user_id) REFERENCES users (tenant_id, id)
            );
            CREATE INDEX prescription_photos_prescription ON prescription_photos (tenant_id, prescription_id);
        SQL);

        // TEN-2 as everywhere, and PRM-5: for the application the role in the transaction must also
        // be a reader's. The table owner keeps only the tenant rule, for record_prescription.
        $tenant = "tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint)";
        foreach (['prescribers', 'patients', 'prescriptions', 'prescription_lines', 'prescription_photos'] as $table) {
            $readers = $table === 'prescribers' ? "'owner', 'manager', 'qp', 'device'" : "'owner', 'manager', 'qp'";
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table} USING ({$tenant}) WITH CHECK ({$tenant});
                CREATE POLICY patient_data_readers ON {$table} AS RESTRICTIVE TO pharmica_app
                    USING ((SELECT current_setting('app.user_role', true)) IN ({$readers}))
                    WITH CHECK ((SELECT current_setting('app.user_role', true)) IN ({$readers}));
                GRANT SELECT ON {$table} TO pharmica_app;
            SQL);
        }
        DB::unprepared('GRANT INSERT ON prescription_photos TO pharmica_app;');

        DB::unprepared(<<<'SQL'
            -- Letters' case, outer spaces and runs of spaces do not tell two people apart (Q-237).
            CREATE FUNCTION person_match_key(p_first text, p_second text) RETURNS bytea LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, public AS $$
                SELECT sha256(convert_to(
                    lower(btrim(regexp_replace(p_first, '\s+', ' ', 'g'))) || E'\n' || lower(btrim(regexp_replace(p_second, '\s+', ' ', 'g'))),
                    'UTF8'));
            $$;
            REVOKE ALL ON FUNCTION person_match_key(text, text) FROM PUBLIC;

            CREATE FUNCTION record_prescription(p_document_id bigint, p_prescription jsonb) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
            DECLARE
                d record;
                r jsonb := p_prescription -> 'prescriber';
                a jsonb := p_prescription -> 'patient';
                v_prescriber_id bigint;
                v_prescriber_name text := p_prescription ->> 'prescriber_name';
                v_patient_id bigint;
                v_key bytea;
                v_id bigint;
            BEGIN
                IF current_setting('app.user_role', true) IS DISTINCT FROM 'device' THEN
                    RAISE EXCEPTION 'only posting records a prescription';
                END IF;

                SELECT tenant_id, legal_entity_id, branch_id, id INTO STRICT d FROM documents WHERE id = p_document_id;

                IF r ->> 'kind' = 'existing' THEN
                    SELECT id, name INTO v_prescriber_id, v_prescriber_name FROM prescribers WHERE id = (r ->> 'prescriber_id')::bigint;
                ELSIF r IS NOT NULL THEN
                    v_key := person_match_key(r ->> 'registration_number', r ->> 'name');
                    INSERT INTO prescribers (tenant_id, legal_entity_id, branch_id, client_uuid, name, registration_number, match_key, created_at)
                    VALUES (d.tenant_id, d.legal_entity_id, d.branch_id, (r ->> 'client_uuid')::uuid, r ->> 'name', r ->> 'registration_number', v_key, now())
                    ON CONFLICT (tenant_id, match_key) DO NOTHING;
                    SELECT id, name INTO STRICT v_prescriber_id, v_prescriber_name FROM prescribers WHERE match_key = v_key;
                END IF;

                IF a ->> 'kind' = 'existing' THEN
                    SELECT id INTO v_patient_id FROM patients WHERE id = (a ->> 'patient_id')::bigint;
                ELSIF a IS NOT NULL THEN
                    v_key := person_match_key(a ->> 'name', a ->> 'address');
                    INSERT INTO patients (tenant_id, legal_entity_id, branch_id, client_uuid, name, address, match_key, created_at)
                    VALUES (d.tenant_id, d.legal_entity_id, d.branch_id, (a ->> 'client_uuid')::uuid, a ->> 'name', a ->> 'address', v_key, now())
                    ON CONFLICT (tenant_id, match_key) DO NOTHING;
                    SELECT id INTO STRICT v_patient_id FROM patients WHERE match_key = v_key;
                END IF;

                INSERT INTO prescriptions (tenant_id, legal_entity_id, branch_id, document_id, level, prescriber_name, prescription_number,
                                           prescriber_id, patient_id, original_reference)
                VALUES (d.tenant_id, d.legal_entity_id, d.branch_id, d.id, p_prescription ->> 'level', v_prescriber_name,
                        p_prescription ->> 'prescription_number', v_prescriber_id, v_patient_id, p_prescription ->> 'original_reference')
                RETURNING id INTO v_id;

                INSERT INTO prescription_lines (tenant_id, legal_entity_id, branch_id, prescription_id, line_id, product_id, batch_id,
                                                quantity_base_units, directions, dispensed_by_user_id)
                SELECT d.tenant_id, d.legal_entity_id, d.branch_id, v_id, (l ->> 'line_id')::uuid, (l ->> 'product_id')::bigint,
                       (l ->> 'batch_id')::bigint, (l ->> 'quantity_base_units')::bigint, l ->> 'directions', (l ->> 'dispensed_by_user_id')::bigint
                FROM jsonb_array_elements(p_prescription -> 'lines') WITH ORDINALITY AS x (l, n) ORDER BY n;
            END;
            $$;

            -- Which of the people a document names by ID the store knows, for the flag; never who they are.
            CREATE FUNCTION unknown_prescription_people(p_prescriber_id bigint, p_patient_id bigint) RETURNS text[]
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public AS $$
                SELECT array_remove(ARRAY[
                    CASE WHEN p_prescriber_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM prescribers WHERE id = p_prescriber_id) THEN 'prescriber' END,
                    CASE WHEN p_patient_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM patients WHERE id = p_patient_id) THEN 'patient' END
                ], NULL);
            $$;

            CREATE FUNCTION signed_document(p_inbox_id bigint) RETURNS jsonb
            LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, public AS $$
            DECLARE
                v_document jsonb;
                v_key text;
            BEGIN
                BEGIN
                    SELECT convert_from(raw_bytes, 'UTF8')::jsonb INTO v_document FROM inbox WHERE id = p_inbox_id;
                EXCEPTION WHEN data_exception OR character_not_in_repertoire OR untranslatable_character OR program_limit_exceeded THEN
                    RETURN NULL;
                END;

                FOREACH v_key IN ARRAY ARRAY['lines', 'new_lines'] LOOP
                    IF jsonb_typeof(v_document #> ARRAY['body', v_key]) = 'array' THEN
                        v_document := jsonb_set(v_document, ARRAY['body', v_key], (
                            SELECT coalesce(jsonb_agg(CASE jsonb_typeof(e) WHEN 'object' THEN e - 'rx' - 'dispensed_by_user_id' ELSE e END ORDER BY n), '[]')
                            FROM jsonb_array_elements(v_document #> ARRAY['body', v_key]) WITH ORDINALITY AS x (e, n)));
                    END IF;
                END LOOP;

                RETURN v_document;
            END;
            $$;

            CREATE FUNCTION signed_bytes(p_inbox_id bigint) RETURNS bytea
            LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, public AS $$
            BEGIN
                IF current_setting('app.user_role', true) IS DISTINCT FROM 'device' THEN
                    RAISE EXCEPTION 'only posting reads signed bytes';
                END IF;

                RETURN (SELECT raw_bytes FROM inbox WHERE id = p_inbox_id);
            END;
            $$;

            REVOKE ALL ON FUNCTION record_prescription(bigint, jsonb), unknown_prescription_people(bigint, bigint),
                signed_document(bigint), signed_bytes(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION record_prescription(bigint, jsonb), unknown_prescription_people(bigint, bigint),
                signed_document(bigint), signed_bytes(bigint) TO pharmica_app;

            REVOKE SELECT ON inbox, sync_conflicts FROM pharmica_app;
            GRANT SELECT (tenant_id, legal_entity_id, branch_id, id, device_id, doc_id, doc_type, schema_version, install_epoch,
                          device_sequence, signature, sha256, received_at) ON inbox TO pharmica_app;
            GRANT SELECT (tenant_id, legal_entity_id, branch_id, id, device_id, doc_id, existing_sha256, new_sha256, received_at)
                ON sync_conflicts TO pharmica_app;
        SQL);
    }
};
