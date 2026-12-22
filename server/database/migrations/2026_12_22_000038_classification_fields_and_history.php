<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 19 (core-tables.md section 3): the rest of a concept's classification, contradictions
 * refused (CAT-2, RX-1; Q-230), the two rule versions with an unverified one never in force
 * (RX-2; Q-232), and an insert-only history of every classification as verified (Q-231).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE rule_versions
                ADD CONSTRAINT rule_versions_in_force_is_verified CHECK (in_force_from IS NULL OR verified);

            -- in_force_from is when the product began using the version, not a legal date.
            INSERT INTO rule_versions (code, name, verified, in_force_from) VALUES
                ('PB_DR_2007', 'Punjab Drugs Rules 2007', true, '2026-12-11'),
                ('PB_DRAFT_2026', 'Draft Punjab Drugs and Therapeutic Goods Rules 2026', false, NULL);

            -- No default: every classification states each field (no row exists before this slice).
            ALTER TABLE concept_classifications
                ADD COLUMN medicinal boolean NOT NULL,
                ADD COLUMN licence_restriction text NOT NULL CHECK (licence_restriction IN ('none', 'form_9_only')),
                ADD COLUMN qp_supervision boolean NOT NULL,
                ADD CONSTRAINT concept_classifications_controlled_full_record
                    CHECK (controlled = (capture_level = 'full_record')),
                ADD CONSTRAINT concept_classifications_non_medicine
                    CHECK (medicinal OR (capture_level = 'none' AND NOT controlled AND licence_restriction = 'none' AND NOT qp_supervision));

            CREATE TABLE concept_classification_history (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                concept_id bigint NOT NULL REFERENCES concepts (id),
                rule_version_id bigint NOT NULL REFERENCES rule_versions (id),
                capture_level text NOT NULL,
                controlled boolean NOT NULL,
                medicinal boolean NOT NULL,
                licence_restriction text NOT NULL,
                qp_supervision boolean NOT NULL,
                verified_by text NOT NULL,
                verified_at timestamptz NOT NULL,
                recorded_at timestamptz NOT NULL,
                recorded_by_staff_user_id bigint NOT NULL REFERENCES staff_users (id)
            );
            CREATE INDEX concept_classification_history_concept ON concept_classification_history (concept_id, rule_version_id);
            REVOKE ALL ON concept_classification_history FROM PUBLIC;

            CREATE FUNCTION concept_classification_history_insert_only() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'concept_classification_history is insert-only';
                END
                $$;
            CREATE TRIGGER insert_only BEFORE UPDATE OR DELETE ON concept_classification_history
                FOR EACH ROW EXECUTE FUNCTION concept_classification_history_insert_only();
        SQL);
    }
};
