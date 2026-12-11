//! The shell's encrypted SQLite database (SQLCipher) with full sync to disk (SYN-2; Q-047).
//! The raw 32-byte database key is created once and kept only in secure storage.

use std::path::Path;

use rand::RngCore;
use rusqlite::{params, Connection, OptionalExtension};

use crate::keystore::KeyStore;
use crate::Error;

/// Name of the database key in secure storage.
pub const DATABASE_KEY: &str = "pharmica-pos-database-key";

const SCHEMA_VERSION: i64 = 1;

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

/// A document the shell holds (SYN-5).
#[derive(Clone, Debug, PartialEq)]
pub struct HeldDocument {
    pub doc_id: String,
    pub install_epoch: i64,
    pub device_sequence: i64,
    pub receipt_number: String,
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
            conn.execute_batch(&format!(
                "BEGIN IMMEDIATE; {SCHEMA} PRAGMA user_version = {SCHEMA_VERSION}; COMMIT;"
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
            "SELECT doc_id, install_epoch, device_sequence, receipt_number, bytes, signature,
                    acknowledged_at IS NOT NULL
             FROM documents ORDER BY install_epoch, device_sequence",
        )?;
        let rows = stmt.query_map([], |r| {
            Ok(HeldDocument {
                doc_id: r.get(0)?,
                install_epoch: r.get(1)?,
                device_sequence: r.get(2)?,
                receipt_number: r.get(3)?,
                bytes: r.get(4)?,
                signature: r.get(5)?,
                acknowledged: r.get(6)?,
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
