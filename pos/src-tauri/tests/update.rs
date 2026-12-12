//! SYN-9 (local part, Q-082): safe updates. Before a local migration the shell copies the SQLite
//! file and keeps the previous version for rollback; rollback puts it back; no update while a
//! shift is open; an update never deletes unsynced data. The signed updater and the rings are a
//! later slice.
//!
//! The old database is built here exactly as the slice-6b shell (schema version 3) left it. It
//! also serves SYN-4 (Q-086): such a device was registered without a lease public key.
//! The test-facing API is described at the top of `support/mod.rs` (slice 7).
#![allow(non_snake_case)]

mod support;

use std::path::{Path, PathBuf};

use ed25519_dalek::{Signer, SigningKey};
use pharmica_pos::db::{LocalDb, DATABASE_KEY};
use pharmica_pos::keystore::KeyStore;
use pharmica_pos::{Pos, SIGNING_KEY};
use rusqlite::params;
use serde_json::json;
use support::*;

/// The slice 4, 6 and 6b schemas (db.rs at schema version 3), verbatim.
const SCHEMA_V1: &str = "
    CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
    CREATE TABLE sequences (install_epoch INTEGER PRIMARY KEY, last_sequence INTEGER NOT NULL);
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
    CREATE TABLE document_lines (
        doc_id TEXT NOT NULL,
        line_id TEXT NOT NULL,
        product_id INTEGER NOT NULL,
        quantity_base_units INTEGER NOT NULL,
        PRIMARY KEY (doc_id, line_id)
    );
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

const SCHEMA_V2: &str = "
    ALTER TABLE documents ADD COLUMN doc_type TEXT NOT NULL DEFAULT 'sale';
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
    CREATE TABLE shift_tenders (
        shift_id TEXT NOT NULL, method TEXT NOT NULL, amount_paisa INTEGER NOT NULL,
        PRIMARY KEY (shift_id, method)
    );
    CREATE TABLE credit_limits (
        customer_id INTEGER PRIMARY KEY, limit_paisa INTEGER NOT NULL, balance_paisa INTEGER NOT NULL
    );
    CREATE TABLE document_udhaar (
        doc_id TEXT NOT NULL, customer_id INTEGER NOT NULL, amount_paisa INTEGER NOT NULL
    );
    DELETE FROM meta WHERE key IN ('shift_id', 'shift_business_date');
";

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

const SHIFT_ID: &str = "0193b1f0-0000-7000-8000-00000000aa01";
const TOKEN: &str = "1.Zm9yLXRlc3RzLW9ubHktbm90LWEtcmVhbC10b2tlbi0xMjM0NTY3OA";

/// One held document of the old database: (doc_id, sequence, bytes, signature, acknowledged_at).
type OldDocument = (String, i64, Vec<u8>, Vec<u8>, Option<i64>);

/// A registered counter's database as the slice-6b shell left it: schema version 3, identity
/// B2-W3-E2, a closed shift with three sales of which the first is acknowledged and the other
/// two are not yet synced. Returns the key store holding its keys and its documents.
fn slice_6b_database(path: &Path) -> (MemoryKeyStore, Vec<OldDocument>) {
    let keys = MemoryKeyStore::new();
    let db_key = [0x3du8; 32];
    let signing = SigningKey::from_bytes(&[0x21; 32]);
    keys.set(DATABASE_KEY, &db_key).unwrap();
    keys.set(SIGNING_KEY, &signing.to_bytes()).unwrap();

    let conn = raw_connection(path, &db_key);
    conn.execute_batch(&format!(
        "BEGIN; {SCHEMA_V1} {SCHEMA_V2} {SCHEMA_V3} PRAGMA user_version = 3; COMMIT;"
    ))
    .unwrap();

    let identity = json!({
        "device_id": DEVICE_ID, "branch_code": "B2", "device_code": "W3",
        "install_epoch": 2, "device_token": TOKEN
    });
    for (key, value) in [
        ("identity", identity.to_string()),
        ("server_epoch", "1".to_string()),
        ("cursor", "c9".to_string()),
        ("online", "1".to_string()),
    ] {
        conn.execute(
            "INSERT INTO meta (key, value) VALUES (?1, ?2)",
            params![key, value],
        )
        .unwrap();
    }

    let saved_at = T0_UNIX as i64 - 3 * 86_400;
    let mut documents = Vec::new();
    for sequence in 1..=3i64 {
        let doc_id = format!("0193b1f0-0000-7000-8000-0000000000{sequence:02}");
        let receipt = format!("B2-W3-E2-{sequence:06}");
        let bytes = serde_json::to_vec(&json!({
            "doc_id": doc_id, "doc_type": "sale", "schema_version": 1, "install_epoch": 2,
            "device_sequence": sequence, "receipt_number": receipt, "captured_offline": true,
            "occurred_at": "2026-12-07T10:00:00+05:00", "business_date": "2026-12-07",
            "shift_id": SHIFT_ID,
            "body": {
                "cashier_user_id": CASHIER_USER_ID,
                "lines": [{
                    "line_id": format!("0193b1f0-0000-7000-8000-0000000001{sequence:02}"),
                    "item": { "kind": "product", "product_id": PRODUCT_ID, "pack_id": PACK_ID, "conversion_version": 1 },
                    "quantity_base_units": sequence, "pack_units": 10, "pack_mrp_paisa": 1000,
                    "pack_price_paisa": 1000, "line_amount_paisa": sequence * 100, "discount_paisa": 0,
                    "batch_source": "unconfirmed",
                    "tax_treatment": { "profile": "unregistered_retailer", "output_tax_paisa": 0 },
                    "rx": { "capture_level": "none" }
                }],
                "tenders": [{ "method": "cash", "amount_paisa": sequence * 100 }],
                "cash_rounding_paisa": 0,
                "total_paisa": sequence * 100
            }
        }))
        .unwrap();
        let signature = signing.sign(&bytes).to_bytes().to_vec();
        let acknowledged = (sequence == 1).then_some(saved_at + 60);
        conn.execute(
            "INSERT INTO documents (doc_id, install_epoch, device_sequence, receipt_number, doc_type, bytes, signature, saved_at, acknowledged_at)
             VALUES (?1, 2, ?2, ?3, 'sale', ?4, ?5, ?6, ?7)",
            params![doc_id, sequence, receipt, bytes, signature, saved_at, acknowledged],
        )
        .unwrap();
        conn.execute(
            "INSERT INTO document_lines (doc_id, line_id, product_id, quantity_base_units) VALUES (?1, ?2, ?3, ?4)",
            params![doc_id, format!("0193b1f0-0000-7000-8000-0000000001{sequence:02}"), PRODUCT_ID, sequence],
        )
        .unwrap();
        documents.push((doc_id, sequence, bytes, signature, acknowledged));
    }
    conn.execute_batch(&format!(
        "INSERT INTO sequences (install_epoch, last_sequence) VALUES (2, 3);
         INSERT INTO shifts (shift_id, opened_at, business_date, opening_float_paisa, sale_count, closing_doc_id)
             VALUES ('{SHIFT_ID}', '2026-12-07T09:00:00+05:00', '2026-12-07', 0, 3, 'closed-before-update');
         INSERT INTO shift_tenders (shift_id, method, amount_paisa) VALUES ('{SHIFT_ID}', 'cash', 600);
         INSERT INTO products (id, name, linked, capture_level, controlled) VALUES ({PRODUCT_ID}, 'Panadol 500mg', 1, 'none', 0);
         INSERT INTO packs (id, product_id, gtin, pack_units, conversion_version, reference_mrp_paisa)
             VALUES ({PACK_ID}, {PRODUCT_ID}, NULL, 10, 1, 1000);
         INSERT INTO stock (product_id, stock_state, quantity_base_units) VALUES ({PRODUCT_ID}, 'saleable', 100);"
    ))
    .unwrap();
    drop(conn);
    (keys, documents)
}

/// The upgraded shell on the old database, on a fake clock and volumes.
fn open_upgraded(
    path: &Path,
    keys: &MemoryKeyStore,
    server: &FakeServer,
    clock: &FakeClock,
) -> Pos {
    let mut pos = Pos::open_with(
        path,
        Box::new(keys.clone()),
        Box::new(RecordingPrinter::new()),
        Box::new(server.clone()),
        Box::new(clock.clone()),
        Box::new(FakeVolumes::default()),
    )
    .expect("the new shell opens the old database");
    pos.set_utc_offset_minutes(KARACHI_MINUTES);
    pos
}

fn fake_server_at(clock: &FakeClock) -> FakeServer {
    let server = FakeServer::new();
    server.with(|s| s.clock = Some(clock.clone()));
    server
}

fn user_version(path: &Path, keys: &MemoryKeyStore) -> i64 {
    let key = keys.get(DATABASE_KEY).unwrap().unwrap();
    raw_connection(path, &key)
        .query_row("PRAGMA user_version", [], |r| r.get(0))
        .unwrap()
}

/// Every file under `dir`, other than `except`, whose bytes are exactly `bytes`.
fn copies_of(dir: &Path, except: &Path, bytes: &[u8]) -> Vec<PathBuf> {
    let mut found = Vec::new();
    let mut pending = vec![dir.to_path_buf()];
    while let Some(folder) = pending.pop() {
        for entry in std::fs::read_dir(&folder).unwrap() {
            let path = entry.unwrap().path();
            if path.is_dir() {
                pending.push(path);
            } else if path != except && std::fs::read(&path).unwrap() == bytes {
                found.push(path);
            }
        }
    }
    found
}

/// (doc_id, sequence, bytes, signature, acknowledged) of each held document.
type HeldSummary = (String, i64, Vec<u8>, Vec<u8>, bool);

fn held_summary(pos: &Pos) -> Vec<HeldSummary> {
    pos.held_documents()
        .unwrap()
        .into_iter()
        .map(|d| {
            (
                d.doc_id,
                d.device_sequence,
                d.bytes,
                d.signature,
                d.acknowledged,
            )
        })
        .collect()
}

#[test]
fn test_SYN_9_migration_copies_database_first() {
    let dir = TempDir::new();
    let path = dir.0.join("pos.db");
    let (keys, _) = slice_6b_database(&path);
    let old_bytes = std::fs::read(&path).unwrap();
    let clock = FakeClock::at(t0());
    let server = fake_server_at(&clock);

    let pos = open_upgraded(&path, &keys, &server, &clock);
    drop(pos);

    assert!(user_version(&path, &keys) > 3, "the database was migrated");
    let copies = copies_of(&dir.0, &path, &old_bytes);
    assert_eq!(
        copies.len(),
        1,
        "exactly one copy of the database as it was before the migration"
    );

    // The copy is the old database, readable with the same key.
    let key = keys.get(DATABASE_KEY).unwrap().unwrap();
    let copy = raw_connection(&copies[0], &key);
    let version: i64 = copy
        .query_row("PRAGMA user_version", [], |r| r.get(0))
        .unwrap();
    assert_eq!(version, 3);
    let documents: i64 = copy
        .query_row("SELECT count(*) FROM documents", [], |r| r.get(0))
        .unwrap();
    assert_eq!(documents, 3);
    drop(copy);

    // Opening again without a migration keeps that copy as it is.
    drop(open_upgraded(&path, &keys, &server, &clock));
    assert_eq!(copies_of(&dir.0, &path, &old_bytes), copies);
}

#[test]
fn test_SYN_9_rollback_restores_previous_copy() {
    let dir = TempDir::new();
    let path = dir.0.join("pos.db");
    let (keys, documents) = slice_6b_database(&path);
    let old_bytes = std::fs::read(&path).unwrap();
    let clock = FakeClock::at(t0());
    let server = fake_server_at(&clock);
    drop(open_upgraded(&path, &keys, &server, &clock));
    assert_ne!(std::fs::read(&path).unwrap(), old_bytes);

    LocalDb::rollback(&path).expect("roll back to the previous version");

    assert_eq!(
        std::fs::read(&path).unwrap(),
        old_bytes,
        "the database is the pre-update file again"
    );
    assert_eq!(user_version(&path, &keys), 3);

    // Updating again works and keeps every document.
    let pos = open_upgraded(&path, &keys, &server, &clock);
    let held = held_summary(&pos);
    assert_eq!(held.len(), documents.len());
    drop(pos);

    // A database that was never migrated has no previous version to roll back to.
    let fresh_dir = TempDir::new();
    let fresh_path = fresh_dir.0.join("pos.db");
    let fresh_keys = MemoryKeyStore::new();
    drop(
        Pos::open_with(
            &fresh_path,
            Box::new(fresh_keys.clone()),
            Box::new(RecordingPrinter::new()),
            Box::new(server.clone()),
            Box::new(clock.clone()),
            Box::new(FakeVolumes::default()),
        )
        .unwrap(),
    );
    let fresh_bytes = std::fs::read(&fresh_path).unwrap();
    assert!(LocalDb::rollback(&fresh_path).is_err());
    assert_eq!(std::fs::read(&fresh_path).unwrap(), fresh_bytes);
}

#[test]
fn test_SYN_9_update_refused_while_shift_open() {
    let mut rig = Rig::at_t0();
    rig.wake();
    rig.pos()
        .ready_for_update()
        .expect("no shift open: an update may run");

    let shift = rig.pos().open_shift(1_000).unwrap();
    assert!(
        rig.pos().ready_for_update().is_err(),
        "an update is refused while a shift is open"
    );
    rig.sell(1);
    assert!(rig.pos().ready_for_update().is_err());
    // Asking changes nothing.
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift));

    rig.pos().close_shift(CASHIER_USER_ID, 1_100).unwrap();
    rig.pos()
        .ready_for_update()
        .expect("after the closing an update may run");

    // A sale that opens a shift by itself also counts as trading.
    rig.sell(1);
    assert!(rig.pos().ready_for_update().is_err());
}

#[test]
fn test_SYN_9_upgrade_keeps_unsynced_documents() {
    let dir = TempDir::new();
    let path = dir.0.join("pos.db");
    let (keys, documents) = slice_6b_database(&path);
    let clock = FakeClock::at(t0());
    let server = fake_server_at(&clock);

    let mut pos = open_upgraded(&path, &keys, &server, &clock);

    // Every document is held as it was: bytes, signatures and acknowledgements.
    let expected: Vec<HeldSummary> = documents
        .iter()
        .map(|(id, seq, bytes, sig, ack)| {
            (id.clone(), *seq, bytes.clone(), sig.clone(), ack.is_some())
        })
        .collect();
    assert_eq!(held_summary(&pos), expected);
    let identity = pos.identity().unwrap().expect("identity kept");
    assert_eq!(
        (
            identity.device_id,
            identity.branch_code.as_str(),
            identity.device_code.as_str(),
            identity.install_epoch,
            identity.device_token.as_str()
        ),
        (DEVICE_ID, "B2", "W3", 2, TOKEN)
    );

    // A purge right after the update deletes nothing unsynced.
    pos.purge_acknowledged(t0()).unwrap();
    assert_eq!(held_summary(&pos).iter().filter(|d| !d.4).count(), 2);

    // The unsynced documents are sent with their exact bytes.
    pos.sync().expect("sync after the update");
    let sent: Vec<(String, Vec<u8>)> = sent_batches(&server.requests())
        .into_iter()
        .flatten()
        .map(|(id, bytes, _)| (id, bytes))
        .collect();
    assert_eq!(
        sent,
        documents[1..]
            .iter()
            .map(|(id, _, bytes, _, _)| (id.clone(), bytes.clone()))
            .collect::<Vec<_>>()
    );
    assert!(pos.held_documents().unwrap().iter().all(|d| d.acknowledged));

    // The device sequence carries on.
    if pos.is_locked().unwrap() {
        pos.unlock(CASHIER_USER_ID, PIN).unwrap();
    }
    let next = pos.complete_sale(&Rig::sale_of(1)).unwrap();
    assert_eq!(next.device_sequence, 4);
    assert_eq!(next.receipt_number, "B2-W3-E2-000004");
}

#[test]
fn test_SYN_9_rollback_refused_after_new_documents() {
    let dir = TempDir::new();
    let path = dir.0.join("pos.db");
    let (keys, _) = slice_6b_database(&path);
    let clock = FakeClock::at(t0());
    let server = fake_server_at(&clock);

    // The update, then a sync (cashiers) and a new sale on the new version.
    let mut pos = open_upgraded(&path, &keys, &server, &clock);
    pos.sync().expect("sync after the update");
    if pos.is_locked().unwrap() {
        pos.unlock(CASHIER_USER_ID, PIN).unwrap();
    }
    let sale = pos.complete_sale(&Rig::sale_of(1)).unwrap();
    drop(pos);
    let migrated = std::fs::read(&path).unwrap();

    // Rolling back would lose that sale: refused, and the database is left as it is.
    assert!(
        LocalDb::rollback(&path).is_err(),
        "no rollback over documents made after the update"
    );
    assert_eq!(std::fs::read(&path).unwrap(), migrated);
    let pos = open_upgraded(&path, &keys, &server, &clock);
    let held = held_summary(&pos);
    assert!(held.iter().any(|d| d.0 == sale.doc_id), "the sale is kept");
    assert!(user_version(&path, &keys) > 3, "still the new version");
}

#[test]
fn test_SYN_4_lease_key_from_state_for_device_registered_earlier() {
    let dir = TempDir::new();
    let path = dir.0.join("pos.db");
    let (keys, _) = slice_6b_database(&path);
    let clock = FakeClock::at(t0());
    let server = fake_server_at(&clock);

    // Registered before slice 7: no lease public key stored, so no lease can be verified.
    server.with(|s| s.state_lease_key = false);
    let mut pos = open_upgraded(&path, &keys, &server, &clock);
    assert_eq!(pos.lease().unwrap(), None);
    pos.sync().expect("sync without a lease key");
    assert_eq!(
        pos.lease().unwrap(),
        None,
        "an unverifiable lease is not kept"
    );

    // /sync/state brings the key (Q-086): the lease is verified and stored.
    server.with(|s| s.state_lease_key = true);
    clock.advance(HOUR);
    pos.sync().expect("sync with the lease key in state");
    let lease = pos
        .lease()
        .unwrap()
        .expect("a lease kept once the key came with state");
    assert_eq!(
        (lease.tenant_id, lease.device_id, lease.install_epoch),
        (TENANT_ID, DEVICE_ID, 2)
    );
    assert_eq!(lease.issued_at, rfc3339(t0() + HOUR));
    assert_eq!(lease.expires_at, rfc3339(t0() + HOUR + 14 * DAY));

    // The key is kept: after a restart, with state no longer carrying it, leases are still
    // verified (a bad signature is ignored, a good one renews).
    drop(pos);
    server.with(|s| {
        s.state_lease_key = false;
        s.lease = LeaseReply::BadSignature {
            ttl_secs: 60 * 86_400,
        };
    });
    clock.advance(HOUR);
    let mut pos = open_upgraded(&path, &keys, &server, &clock);
    let _ = pos.sync();
    assert_eq!(pos.lease().unwrap(), Some(lease.clone()));
    server.with(|s| {
        s.lease = LeaseReply::Valid {
            ttl_secs: 14 * 86_400,
        }
    });
    pos.sync().unwrap();
    let renewed = pos.lease().unwrap().unwrap();
    assert_eq!(renewed.issued_at, rfc3339(t0() + 2 * HOUR));
}
