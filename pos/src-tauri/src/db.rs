//! The shell's encrypted SQLite database (SQLCipher) with full sync to disk (SYN-2; Q-047).
//! The raw 32-byte database key is created once and kept only in secure storage.

use std::path::Path;

use rand::RngCore;
use rusqlite::{params, Connection, OptionalExtension};

use crate::keystore::KeyStore;
use crate::Error;

/// Name of the database key in secure storage.
pub const DATABASE_KEY: &str = "pharmica-pos-database-key";

const SCHEMA_VERSION: i64 = 3;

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

/// A document the shell holds (SYN-5).
#[derive(Clone, Debug, PartialEq)]
pub struct HeldDocument {
    pub doc_id: String,
    pub install_epoch: i64,
    pub device_sequence: i64,
    pub receipt_number: String,
    /// `sale`, `payout` or `shift_close` (envelope.md, Q-063, Q-064).
    pub doc_type: String,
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
            let v1 = if version < 1 { SCHEMA } else { "" };
            let v2 = if version < 2 { SCHEMA_V2 } else { "" };
            // An existing database has cached customers without names or phones: drop the state
            // cursor so the next pull is a full pull and fills them in (SYN-5, Q-074, Q-075).
            let refill = if version >= 1 {
                "DELETE FROM meta WHERE key = 'cursor';"
            } else {
                ""
            };
            conn.execute_batch(&format!(
                "BEGIN IMMEDIATE; {v1} {v2} {SCHEMA_V3} {refill} PRAGMA user_version = {SCHEMA_VERSION}; COMMIT;"
            ))?;
        }

        Ok(LocalDb { conn })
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
                    acknowledged_at IS NOT NULL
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
