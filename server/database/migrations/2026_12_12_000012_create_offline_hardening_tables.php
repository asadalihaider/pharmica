<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 7, offline hardening (SYN-2, SYN-4, SYN-7; core-tables.md; Q-047, Q-048, Q-077, Q-078,
 * Q-079, Q-083): the tenant's paid-through date for the licence lease, the tenant recovery key
 * and the device database key backups (both insert-only for the application role), the latest
 * journal status per device, and cashier PINs with change tracking on users for /sync/state
 * `cashiers`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Null until billing records a payment; then the lease ends at its end plus grace (Q-078, Q-083).
            ALTER TABLE tenants ADD COLUMN paid_through_date date;

            -- One X25519 recovery key pair per tenant; the private key sealed with RECOVERY_KEK (Q-047).
            CREATE TABLE tenant_keys (
                tenant_id bigint NOT NULL PRIMARY KEY REFERENCES tenants (id),
                recovery_public_key bytea NOT NULL CHECK (length(recovery_public_key) = 32),
                recovery_secret_sealed bytea NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            -- The device's database key sealed to the tenant recovery key, per install epoch (Q-048).
            CREATE TABLE device_key_backups (
                tenant_id bigint NOT NULL,
                legal_entity_id bigint NOT NULL,
                branch_id bigint NOT NULL,
                device_id bigint NOT NULL,
                install_epoch integer NOT NULL,
                sealed_key bytea NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, device_id, install_epoch),
                FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id),
                FOREIGN KEY (tenant_id, device_id, install_epoch) REFERENCES device_epochs (tenant_id, device_id, install_epoch)
            );

            ALTER TABLE tenant_keys ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tenant_keys FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON tenant_keys
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            ALTER TABLE device_key_backups ENABLE ROW LEVEL SECURITY;
            ALTER TABLE device_key_backups FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON device_key_backups
                USING (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint))
                WITH CHECK (tenant_id = (SELECT NULLIF(current_setting('app.tenant_id', true), '')::bigint));

            -- Insert-only: never updated or deleted by the application (SYN-2).
            GRANT SELECT, INSERT ON tenant_keys, device_key_backups TO pharmica_app;

            -- The latest journal status each device reported (SYN-2, Q-077).
            ALTER TABLE devices ADD COLUMN journal_status text CHECK (journal_status IN ('ok', 'missing', 'failing'));
            ALTER TABLE devices ADD COLUMN journal_status_since timestamptz;
            ALTER TABLE devices ADD COLUMN journal_status_reported_at timestamptz;
            GRANT UPDATE (journal_status, journal_status_since, journal_status_reported_at) ON devices TO pharmica_app;

            -- Cashier PINs (SYN-7, Q-079): an Argon2id PHC string, set by users:set-pin.
            ALTER TABLE users ADD COLUMN pin_hash text;
            GRANT UPDATE (pin_hash) ON users TO pharmica_app;

            -- cashiers change tracking (SYN-5, SYN-7, Q-054, Q-079). Existing users take the
            -- migration's transaction ID; afterwards only the trigger sets it.
            ALTER TABLE users ADD COLUMN change_xid xid8 NOT NULL DEFAULT pg_current_xact_id();
            ALTER TABLE users ALTER COLUMN change_xid DROP DEFAULT;

            CREATE INDEX users_change_xid ON users (tenant_id, change_xid);

            CREATE TRIGGER set_change_xid BEFORE INSERT OR UPDATE ON users
                FOR EACH ROW EXECUTE FUNCTION set_change_xid();

            -- flags.md amended by Q-081: LATE_SHIFT_CLOSE (SYN-8, Q-071).
            ALTER TABLE document_flags DROP CONSTRAINT document_flags_code_check;
            ALTER TABLE document_flags ADD CONSTRAINT document_flags_code_check CHECK (code IN (
                'SEQUENCE_GAP', 'UNKNOWN_PRODUCT', 'UNKNOWN_CUSTOMER', 'DUPLICATE_RECEIPT_NUMBER',
                'SEQUENCE_FORK', 'NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH',
                'EXPIRED_BATCH_SOLD_OFFLINE', 'RECALLED_BATCH_SOLD_OFFLINE', 'MRP_TOLERANCE_EXCEEDED',
                'MRP_EXCEEDED', 'CAPTURE_INCOMPLETE', 'TENDER_MISMATCH', 'CREDIT_LIMIT_EXCEEDED',
                'UNLINKED_PRODUCT', 'PROVISIONAL_ITEM', 'PROVISIONAL_NAME_ONLY', 'QUICK_RECEIVE_UNMATCHED',
                'LICENCE_RESTRICTION', 'DOUBLE_REFUND', 'WEAK_APPROVAL', 'SELF_APPROVAL', 'LATE_SHIFT_CLOSE',
                'LATE_DOCUMENT', 'LATE_REGISTER_ENTRY', 'REGISTER_DISCREPANCY', 'REGISTER_REISSUED'
            ));
        SQL);
    }
};
