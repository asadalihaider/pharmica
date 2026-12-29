//! The shell's encrypted SQLite database (SQLCipher) with full sync to disk (SYN-2; Q-047).
//! The raw 32-byte database key is created once and kept only in secure storage.
//!
//! Safe updates (SYN-9, Q-082): before a local migration the database file is copied next to
//! it and that copy is kept; `LocalDb::rollback` puts it back. Migrations only add, so an
//! update never deletes unsynced data.

use std::fs::File;
use std::path::{Path, PathBuf};

use rand::RngCore;
use rusqlite::{params, Connection, OptionalExtension};

use crate::keystore::KeyStore;
use crate::Error;

/// Name of the database key in secure storage.
pub const DATABASE_KEY: &str = "pharmica-pos-database-key";

const SCHEMA_VERSION: i64 = 15;

const SCHEMA: &str = "
    CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
    -- Last device sequence used per install epoch; restarts at 1 for each epoch (SYN-3).
    CREATE TABLE sequences (install_epoch INTEGER PRIMARY KEY, last_sequence INTEGER NOT NULL);
    -- Every document, exactly as first signed, until acknowledged and then for 14 days (SYN-5).
    CREATE TABLE documents (
        doc_id TEXT PRIMARY KEY,
        install_epoch INTEGER NOT NULL,
        device_sequence INTEGER NOT NULL,
        receipt_number TEXT NOT NULL,
        bytes BLOB NOT NULL,
        signature BLOB NOT NULL,
        saved_at INTEGER NOT NULL,
        acknowledged_at INTEGER,
        UNIQUE (install_epoch, device_sequence)
    );
    -- Quantities of the device's own sales, re-applied to stock above the posted-through mark.
    CREATE TABLE document_lines (
        doc_id TEXT NOT NULL,
        line_id TEXT NOT NULL,
        product_id INTEGER NOT NULL,
        quantity_base_units INTEGER NOT NULL,
        PRIMARY KEY (doc_id, line_id)
    );
    -- Synced state (sync-api.yaml StateChanges).
    CREATE TABLE products (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL, linked INTEGER NOT NULL,
        capture_level TEXT NOT NULL, controlled INTEGER NOT NULL
    );
    CREATE TABLE packs (
        id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, gtin TEXT, pack_units INTEGER NOT NULL,
        conversion_version INTEGER NOT NULL, reference_mrp_paisa INTEGER NOT NULL
    );
    CREATE TABLE pack_prices (pack_id INTEGER PRIMARY KEY, selling_price_paisa INTEGER NOT NULL);
    CREATE TABLE batches (
        batch_id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, number TEXT NOT NULL,
        expiry TEXT NOT NULL, printed_mrp_paisa INTEGER NOT NULL,
        presumed_gone INTEGER NOT NULL, recalled INTEGER NOT NULL
    );
    CREATE TABLE stock (
        product_id INTEGER NOT NULL, stock_state TEXT NOT NULL, quantity_base_units INTEGER NOT NULL,
        PRIMARY KEY (product_id, stock_state)
    );
    CREATE TABLE posted_through (
        device_id INTEGER NOT NULL, install_epoch INTEGER NOT NULL, device_sequence INTEGER NOT NULL,
        PRIMARY KEY (device_id, install_epoch)
    );
";

/// Schema version 2 (slice 6; ACC-1, ACC-4, SYN-6; Q-063, Q-064, Q-066): the doc_type of each
/// held document, the device's shifts with their running totals, cached credit limits and the
/// udhaar of the device's own sales (re-applied to the cached balance above the posted-through
/// mark, like stock).
const SCHEMA_V2: &str = "
    ALTER TABLE documents ADD COLUMN doc_type TEXT NOT NULL DEFAULT 'sale';
    -- At most one open shift (closing_doc_id NULL), with its opening float and the totals of
    -- the device's own documents in it, kept in the same transaction as each document (SYN-6).
    CREATE TABLE shifts (
        shift_id TEXT PRIMARY KEY,
        opened_at TEXT NOT NULL,
        business_date TEXT NOT NULL,
        opening_float_paisa INTEGER NOT NULL,
        sale_count INTEGER NOT NULL DEFAULT 0,
        payout_total_paisa INTEGER NOT NULL DEFAULT 0,
        closing_doc_id TEXT
    );
    CREATE UNIQUE INDEX shifts_one_open ON shifts ((closing_doc_id IS NULL)) WHERE closing_doc_id IS NULL;
    -- Sale tenders per method in each shift, udhaar included (ACC-4).
    CREATE TABLE shift_tenders (
        shift_id TEXT NOT NULL, method TEXT NOT NULL, amount_paisa INTEGER NOT NULL,
        PRIMARY KEY (shift_id, method)
    );
    -- Synced state (sync-api.yaml CreditLimitItem, Q-066).
    CREATE TABLE credit_limits (
        customer_id INTEGER PRIMARY KEY, limit_paisa INTEGER NOT NULL, balance_paisa INTEGER NOT NULL
    );
    CREATE TABLE document_udhaar (
        doc_id TEXT NOT NULL, customer_id INTEGER NOT NULL, amount_paisa INTEGER NOT NULL
    );
    -- The slice-4 business-date shift is replaced by the shifts table.
    DELETE FROM meta WHERE key IN ('shift_id', 'shift_business_date');
";

/// Schema version 3 (slice 6b; SYN-1, ACC-1; Q-073, Q-074, Q-075): the name, phone and
/// client_uuid of each cached customer, and the customers created on this device, kept until a
/// `credit_limits` item with the same client_uuid links them to their server ID.
const SCHEMA_V3: &str = "
    ALTER TABLE credit_limits ADD COLUMN name TEXT NOT NULL DEFAULT '';
    ALTER TABLE credit_limits ADD COLUMN phone TEXT;
    ALTER TABLE credit_limits ADD COLUMN client_uuid TEXT;
    CREATE TABLE local_customers (
        client_uuid TEXT PRIMARY KEY,
        name TEXT NOT NULL,
        phone TEXT NOT NULL,
        customer_id INTEGER
    );
";

/// Schema version 4 (slice 7; SYN-2, SYN-4, SYN-7, SYN-8; Q-077 to Q-081): the schema version
/// each document was saved at (shift closings are version 2), the cashiers who can unlock the POS
/// with their roles and PIN hashes, and the date confirmation of a shift opened with a wrong-looking clock.
/// Journal settings and status, the recovery and lease public keys, the lease, the last server
/// time, the time-used checkpoint, the wrong-PIN count and wait and the key backup state are
/// `meta` entries.
const SCHEMA_V4: &str = "
    ALTER TABLE documents ADD COLUMN schema_version INTEGER NOT NULL DEFAULT 1;
    ALTER TABLE shifts ADD COLUMN confirmed_device_time TEXT;
    ALTER TABLE shifts ADD COLUMN confirmed_date TEXT;
    CREATE TABLE cashiers (user_id INTEGER PRIMARY KEY, name TEXT NOT NULL, role TEXT NOT NULL, pin_hash TEXT NOT NULL);
";

/// Schema version 5 (slice 9; CAT-1; Q-136): the dosage form of each product and when it was
/// pinned to the counter (Unix milliseconds, so offsets compare as instants).
const SCHEMA_V5: &str = "
    ALTER TABLE products ADD COLUMN form TEXT;
    ALTER TABLE products ADD COLUMN pinned_at_ms INTEGER;
";

/// Schema version 6 (slice 10; ACC-1, PRM-1, PRM-2, CAT-1, LOC-1; Q-128 to Q-131, Q-147): the
/// catalogue name of each pack, the photo of each cashier (base64url as `/sync/state` sends it)
/// and the store's promo codes, active or not. The counter's language is a `meta` entry.
const SCHEMA_V6: &str = "
    ALTER TABLE packs ADD COLUMN pack_name TEXT;
    ALTER TABLE cashiers ADD COLUMN photo TEXT;
    CREATE TABLE promo_codes (
        id INTEGER PRIMARY KEY,
        code TEXT NOT NULL,
        percent_off INTEGER NOT NULL,
        cap_paisa INTEGER NOT NULL,
        valid_from TEXT NOT NULL,
        valid_to TEXT NOT NULL,
        active INTEGER NOT NULL
    );
";

/// Schema version 7 (slice 11; ACC-1, ACC-4, SYN-6; Q-158): the khata payments of the device's
/// own documents (taken off the cached balance above the posted-through mark, like udhaar), and
/// each shift's khata payment count and totals per method for its closing (version 3).
const SCHEMA_V7: &str = "
    CREATE TABLE document_khata_payments (
        doc_id TEXT NOT NULL, customer_id INTEGER NOT NULL, amount_paisa INTEGER NOT NULL
    );
    ALTER TABLE shifts ADD COLUMN khata_payment_count INTEGER NOT NULL DEFAULT 0;
    CREATE TABLE shift_khata_payments (
        shift_id TEXT NOT NULL, method TEXT NOT NULL, amount_paisa INTEGER NOT NULL,
        PRIMARY KEY (shift_id, method)
    );
";

/// Schema version 8 (slice 12; RET-1, RET-3, SYN-6; Q-162): the store's sale bills from
/// `/sync/state` `bills` and this counter's own bills, kept 90 days, with their lines; the lines
/// this counter's returns took and the bills its voids and cancellations reversed (re-applied
/// above the posted-through mark, like stock); and each shift's refunds and counts for its
/// closing (version 4), with the cash refunded while offline for the offline refund cap.
const SCHEMA_V8: &str = "
    CREATE TABLE bills (
        device_id INTEGER NOT NULL,
        doc_id TEXT NOT NULL,
        receipt_number TEXT NOT NULL,
        occurred_at TEXT NOT NULL,
        occurred_at_ms INTEGER NOT NULL,
        customer_id INTEGER,
        total_paisa INTEGER NOT NULL,
        udhaar_paisa INTEGER NOT NULL,
        voided INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (device_id, doc_id)
    );
    CREATE INDEX bills_receipt ON bills (receipt_number);
    CREATE TABLE bill_lines (
        device_id INTEGER NOT NULL,
        doc_id TEXT NOT NULL,
        line_id TEXT NOT NULL,
        product_id INTEGER NOT NULL,
        pack_units INTEGER NOT NULL,
        quantity_base_units INTEGER NOT NULL,
        paid_paisa INTEGER NOT NULL,
        returned_base_units INTEGER NOT NULL,
        PRIMARY KEY (device_id, doc_id, line_id)
    );
    CREATE TABLE document_returns (
        doc_id TEXT NOT NULL,
        bill_device_id INTEGER NOT NULL,
        bill_doc_id TEXT NOT NULL,
        line_id TEXT NOT NULL,
        quantity_base_units INTEGER NOT NULL,
        refund_paisa INTEGER NOT NULL
    );
    CREATE TABLE document_reversals (
        doc_id TEXT PRIMARY KEY,
        bill_device_id INTEGER NOT NULL,
        bill_doc_id TEXT NOT NULL
    );
    ALTER TABLE shifts ADD COLUMN return_count INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE shifts ADD COLUMN void_count INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE shifts ADD COLUMN cancel_count INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE shifts ADD COLUMN refund_total_paisa INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE shifts ADD COLUMN khata_refund_total_paisa INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE shifts ADD COLUMN offline_refund_paisa INTEGER NOT NULL DEFAULT 0;
";

/// Schema version 9 (slice 13a; STK-2, SAF-2; Q-175, Q-176): the server's shelf estimate per
/// product, which prices a line whose batch is not confirmed.
const SCHEMA_V9: &str = "
    CREATE TABLE shelf_mrps (
        product_id INTEGER PRIMARY KEY,
        lowest_mrp_paisa INTEGER,
        reference_counts INTEGER NOT NULL
    );
";

/// Whether a product is counted in the branch, so its stock is known (STK-5, STK-7, Q-194);
/// filled by the next full pull.
const SCHEMA_V10: &str = "
    ALTER TABLE stock ADD COLUMN counted INTEGER NOT NULL DEFAULT 0;
";

/// Whether a batch is confirmed gone, a known fact the expiry question skips (SAF-1, STK-2,
/// Q-201); filled by the next full pull.
const SCHEMA_V11: &str = "
    ALTER TABLE batches ADD COLUMN confirmed_gone INTEGER NOT NULL DEFAULT 0;
";

/// Name-only provisional items sold in the shift, capped at 5 (CAT-3, Q-214).
const SCHEMA_V12: &str = "
    ALTER TABLE shifts ADD COLUMN name_only_count INTEGER NOT NULL DEFAULT 0;
";

/// The batch numbers under a recall, on record here or not, replaced by every pull; number_key is
/// the form compared (SAF-1, RX-5, Q-222, Q-223).
const SCHEMA_V13: &str = "
    CREATE TABLE recalls (
        product_id INTEGER NOT NULL,
        number_key TEXT NOT NULL,
        number TEXT NOT NULL,
        to_pull INTEGER NOT NULL,
        PRIMARY KEY (product_id, number_key)
    );
";

/// The store's prescribers, searched when a prescription is entered (RX-4, Q-237); filled by the next
/// full pull. Patients are never kept in a table (SAF-5).
const SCHEMA_V14: &str = "
    CREATE TABLE prescribers (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL, registration_number TEXT NOT NULL
    );
";

/// The salt of each product, for the search, and the verified concept whose products may stand in
/// for one another (SAF-3, Q-249, Q-250); filled by the next full pull.
const SCHEMA_V15: &str = "
    ALTER TABLE products ADD COLUMN ingredients TEXT;
    ALTER TABLE products ADD COLUMN strength TEXT;
    ALTER TABLE products ADD COLUMN substitute_concept_id INTEGER;
";

/// A document the shell holds (SYN-5).
#[derive(Clone, Debug, PartialEq)]
pub struct HeldDocument {
    pub doc_id: String,
    pub install_epoch: i64,
    pub device_sequence: i64,
    pub receipt_number: String,
    /// `sale`, `payout`, `shift_close`, `khata_payment`, `return`, `sale_void` or `sale_cancel`
    /// (envelope.md, Q-063, Q-064, Q-158, Q-162).
    pub doc_type: String,
    /// The envelope's schema_version: 4 for shift closings since slice 12 (2 in slice 7, 3 in
    /// slice 11; Q-081, Q-158, Q-162), else 1.
    pub schema_version: i64,
    /// The exact bytes first signed and sent (TXN-2).
    pub bytes: Vec<u8>,
    pub signature: Vec<u8>,
    pub acknowledged: bool,
}

pub struct LocalDb {
    pub(crate) conn: Connection,
}

impl LocalDb {
    /// Opens the database with the key from secure storage. On a first install (no key and no
    /// file) a new random key is stored first. A database without its key is never opened,
    /// replaced or written.
    pub fn open(path: &Path, keys: &dyn KeyStore) -> Result<LocalDb, Error> {
        let key = match keys.get(DATABASE_KEY).map_err(Error::KeyStore)? {
            Some(key) if key.len() == 32 => key,
            Some(_) => {
                return Err(Error::KeyStore(
                    "the stored database key is not 32 bytes".into(),
                ))
            }
            None if path.exists() => {
                return Err(Error::KeyStore(
                    "the database exists but its key is not in secure storage".into(),
                ))
            }
            None => {
                let mut key = vec![0u8; 32];
                rand::rngs::OsRng.fill_bytes(&mut key);
                keys.set(DATABASE_KEY, &key).map_err(Error::KeyStore)?;
                key
            }
        };

        let conn = Connection::open(path)?;
        let hex: String = key.iter().map(|b| format!("{b:02x}")).collect();
        conn.execute_batch(&format!("PRAGMA key = \"x'{hex}'\";"))?;
        // A wrong key fails here, before anything is written.
        conn.query_row("SELECT count(*) FROM sqlite_master", [], |r| {
            r.get::<_, i64>(0)
        })?;
        // Every commit is synced to disk before it returns (SYN-2).
        conn.execute_batch("PRAGMA synchronous = FULL;")?;
        conn.busy_timeout(std::time::Duration::from_millis(1000))?;

        let version: i64 = conn.query_row("PRAGMA user_version", [], |r| r.get(0))?;
        if version < SCHEMA_VERSION {
            // An older database is copied before it is changed, and the copy kept (SYN-9).
            if version >= 1 {
                keep_previous_version(path)?;
            }
            let step = |from: i64, sql: &'static str| if version < from { sql } else { "" };
            // An existing database lacks state that only a full pull fills in (customer names and
            // phones from version 3, cashiers from version 4, pack names, photos and promo codes
            // from version 6, the store's bills from version 8, shelf MRPs from version 9, counted
            // products from version 10, prescribers from version 14, salts from version 15): drop the state cursor so the next
            // pull is a full pull (SYN-5, Q-074, Q-075, Q-079).
            let refill = if version >= 1 {
                "DELETE FROM meta WHERE key = 'cursor';"
            } else {
                ""
            };
            conn.execute_batch(&format!(
                "BEGIN IMMEDIATE; {} {} {} {} {} {} {} {} {} {} {} {} {} {} {} {refill} PRAGMA user_version = {SCHEMA_VERSION}; COMMIT;",
                step(1, SCHEMA),
                step(2, SCHEMA_V2),
                step(3, SCHEMA_V3),
                step(4, SCHEMA_V4),
                step(5, SCHEMA_V5),
                step(6, SCHEMA_V6),
                step(7, SCHEMA_V7),
                step(8, SCHEMA_V8),
                step(9, SCHEMA_V9),
                step(10, SCHEMA_V10),
                step(11, SCHEMA_V11),
                step(12, SCHEMA_V12),
                step(13, SCHEMA_V13),
                step(14, SCHEMA_V14),
                step(15, SCHEMA_V15),
            ))?;
        }

        Ok(LocalDb { conn })
    }

    /// Puts back the copy of the database taken before the last migration (SYN-9, Q-082). The
    /// shell must be closed. The copy is kept, so a later update copies again before migrating.
    /// Refused, with the database untouched, when there is no copy (a database that was never
    /// migrated) or when a document was saved after the migration: putting the copy back would
    /// lose that bill and let its device sequence be used again (SYN-3, SYN-9, Q-082).
    pub fn rollback(db_path: &Path) -> Result<(), Error> {
        let previous = previous_version_path(db_path);
        if !previous.is_file() {
            return Err(Error::Invalid(
                "there is no previous version of the database to roll back to".into(),
            ));
        }
        if saved_after_update_path(db_path).exists() {
            return Err(Error::Invalid(
                "documents were saved after the update: rolling back would lose them".into(),
            ));
        }
        let restoring = sibling(db_path, ".rollback-tmp");
        std::fs::copy(&previous, &restoring)?;
        sync_file(&restoring)?;
        // A journal left by the newer version must not be applied to the older file.
        for suffix in ["-journal", "-wal", "-shm"] {
            let leftover = sibling(db_path, suffix);
            if leftover.exists() {
                std::fs::remove_file(leftover)?;
            }
        }
        std::fs::rename(&restoring, db_path)?;
        Ok(())
    }

    /// The connection's `PRAGMA synchronous` (2 = FULL).
    pub fn synchronous(&self) -> Result<i64, Error> {
        Ok(self
            .conn
            .query_row("PRAGMA synchronous", [], |r| r.get(0))?)
    }

    /// Held documents, ordered by install epoch, then device sequence.
    pub fn held_documents(&self) -> Result<Vec<HeldDocument>, Error> {
        let mut stmt = self.conn.prepare(
            "SELECT doc_id, install_epoch, device_sequence, receipt_number, doc_type, bytes, signature,
                    acknowledged_at IS NOT NULL, schema_version
             FROM documents ORDER BY install_epoch, device_sequence",
        )?;
        let rows = stmt.query_map([], |r| {
            Ok(HeldDocument {
                doc_id: r.get(0)?,
                install_epoch: r.get(1)?,
                device_sequence: r.get(2)?,
                receipt_number: r.get(3)?,
                doc_type: r.get(4)?,
                bytes: r.get(5)?,
                signature: r.get(6)?,
                acknowledged: r.get(7)?,
                schema_version: r.get(8)?,
            })
        })?;
        Ok(rows.collect::<Result<_, _>>()?)
    }

    pub(crate) fn meta(&self, key: &str) -> Result<Option<String>, Error> {
        Ok(self
            .conn
            .query_row("SELECT value FROM meta WHERE key = ?1", params![key], |r| {
                r.get(0)
            })
            .optional()?)
    }

    pub(crate) fn set_meta(&self, key: &str, value: &str) -> Result<(), Error> {
        self.conn.execute(
            "INSERT INTO meta (key, value) VALUES (?1, ?2)
             ON CONFLICT (key) DO UPDATE SET value = excluded.value",
            params![key, value],
        )?;
        Ok(())
    }

    pub(crate) fn delete_meta(&self, key: &str) -> Result<(), Error> {
        self.conn
            .execute("DELETE FROM meta WHERE key = ?1", params![key])?;
        Ok(())
    }
}

/// Marks the copy taken before the last migration as superseded, before the first document saved
/// after that migration is committed (SYN-9): from then on `rollback` is refused. Written and
/// synced to disk first, so a crash can only refuse a rollback, never allow a lossy one.
pub(crate) fn mark_saved_after_update(db_path: &Path) -> Result<(), Error> {
    let marker = saved_after_update_path(db_path);
    if !previous_version_path(db_path).exists() || marker.exists() {
        return Ok(());
    }
    File::create(&marker)?.sync_all()?;
    if let Some(dir) = marker.parent() {
        // The marker's directory entry is on disk too (where the platform allows opening it).
        if let Ok(d) = File::open(dir) {
            let _ = d.sync_all();
        }
    }
    Ok(())
}

fn saved_after_update_path(db_path: &Path) -> PathBuf {
    sibling(db_path, ".saved-after-update")
}

/// Where the copy of the database taken before a migration is kept, next to the database.
fn previous_version_path(db_path: &Path) -> PathBuf {
    sibling(db_path, ".before-update")
}

fn sibling(db_path: &Path, suffix: &str) -> PathBuf {
    let mut name = db_path.file_name().unwrap_or_default().to_os_string();
    name.push(suffix);
    db_path.with_file_name(name)
}

/// Puts a copied file on disk. Windows refuses to sync a file that is open only for reading.
fn sync_file(path: &Path) -> std::io::Result<()> {
    File::options().write(true).open(path)?.sync_all()
}

/// Copies the database file, as it is before a migration, over the previous copy (SYN-9). The
/// copy is complete and on disk before it replaces the old one.
fn keep_previous_version(db_path: &Path) -> Result<(), Error> {
    let copying = sibling(db_path, ".before-update-tmp");
    std::fs::copy(db_path, &copying)?;
    sync_file(&copying)?;
    std::fs::rename(&copying, previous_version_path(db_path))?;
    // The new copy holds every document saved so far.
    let marker = saved_after_update_path(db_path);
    if marker.exists() {
        std::fs::remove_file(marker)?;
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn rollback_refused_after_a_document_was_saved() {
        let dir = std::env::temp_dir().join(format!("pharmica-db-unit-{}", uuid::Uuid::new_v4()));
        std::fs::create_dir_all(&dir).unwrap();
        let db = dir.join("pos.db");
        std::fs::write(&db, b"migrated, then a bill").unwrap();
        std::fs::write(previous_version_path(&db), b"before the update").unwrap();

        mark_saved_after_update(&db).unwrap();

        assert!(LocalDb::rollback(&db).is_err());
        assert_eq!(std::fs::read(&db).unwrap(), b"migrated, then a bill");

        // The next migration's copy holds every document again: rollback is allowed.
        keep_previous_version(&db).unwrap();
        assert!(LocalDb::rollback(&db).is_ok());
        std::fs::remove_dir_all(dir).unwrap();
    }
}
