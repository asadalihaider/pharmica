//! SYN-2 (slice 4 part, Q-047): every bill is saved to the encrypted SQLite database with a
//! full sync to disk before the receipt prints; the database key lives in secure storage.
#![allow(non_snake_case)]

mod support;

use std::sync::{Arc, Mutex};

use pharmica_pos::db::LocalDb;
use pharmica_pos::Pos;
use support::*;

/// What a separate connection saw at print time: held receipt numbers and PRAGMA synchronous.
type Seen = Arc<Mutex<Vec<(Vec<String>, i64)>>>;

#[test]
fn test_SYN_2_sale_saved_and_synced_to_disk_before_print() {
    let mut rig = Rig::ready();

    // At the moment the printer is called, a separate connection must already see the bill.
    let seen: Seen = Arc::default();
    let (path, keys, seen_by_hook) = (rig.db_path.clone(), rig.keys.clone(), seen.clone());
    rig.printer.on_print(move |_| {
        let db = LocalDb::open(&path, &keys).expect("open the database while printing");
        let held: Vec<String> = db
            .held_documents()
            .expect("read held documents")
            .into_iter()
            .map(|d| d.receipt_number)
            .collect();
        let synchronous = db.synchronous().expect("read PRAGMA synchronous");
        seen_by_hook.lock().unwrap().push((held, synchronous));
    });

    let sale = rig.sell(3);

    assert!(sale.printed);
    assert_eq!(rig.printer.printed().len(), 1);
    let seen = seen.lock().unwrap().clone();
    assert_eq!(seen.len(), 1, "the printer ran once");
    assert_eq!(
        seen[0].0,
        vec![sale.receipt_number.clone()],
        "saved and committed before printing"
    );
    assert_eq!(seen[0].1, 2, "PRAGMA synchronous = FULL (2)");

    // The shell's own connection syncs fully too.
    let db = LocalDb::open(&rig.db_path, &rig.keys).unwrap();
    assert_eq!(db.synchronous().unwrap(), 2);
    assert!(contains(
        &rig.printer.printed()[0],
        sale.receipt_number.as_bytes()
    ));
}

#[test]
fn test_SYN_2_save_failure_prints_nothing() {
    let mut rig = Rig::ready();

    // Another connection holds the write lock, so the shell cannot save.
    let blocker = raw_connection(&rig.db_path, &rig.db_key);
    blocker
        .execute_batch("BEGIN EXCLUSIVE;")
        .expect("take the write lock");

    let result = rig.pos().complete_sale(&Rig::sale_of(2));

    assert!(
        result.is_err(),
        "a sale that cannot be saved is not completed"
    );
    assert!(
        rig.printer.printed().is_empty(),
        "nothing prints without a saved bill"
    );

    blocker.execute_batch("ROLLBACK;").unwrap();
    drop(blocker);
    assert!(rig.pos().held_documents().unwrap().is_empty());

    // The failed attempt used no sequence number.
    let next = rig.sell(2);
    assert_eq!(next.device_sequence, 1);
    assert_eq!(rig.printer.printed().len(), 1);
}

#[test]
fn test_SYN_2_print_failure_keeps_saved_sale() {
    let mut rig = Rig::ready();
    rig.printer.fail_with(Some("paper out"));

    let sale = rig
        .pos()
        .complete_sale(&Rig::sale_of(4))
        .expect("the sale is saved even if printing fails");

    assert!(!sale.printed);
    assert!(rig.printer.printed().is_empty());
    let held = rig.pos().held_documents().unwrap();
    assert_eq!(held.len(), 1);
    assert_eq!(held[0].doc_id, sale.doc_id);

    // It survives a restart and is sent with its exact bytes.
    rig.reopen();
    let held = rig.pos().held_documents().unwrap();
    assert_eq!(held.len(), 1);
    rig.pos().sync().expect("sync");
    let sent = sent_batches(&rig.server.requests());
    assert!(sent
        .iter()
        .flatten()
        .any(|(id, bytes, _)| id == &sale.doc_id && bytes == &held[0].bytes));
}

#[test]
fn test_SYN_2_database_encrypted_at_rest() {
    let mut rig = Rig::ready();
    let sale = rig.sell(3);
    let identity = rig.pos().identity().unwrap().expect("registered");
    rig.pos = None;

    let on_disk = rig.dir.all_bytes();
    assert!(!on_disk.is_empty());
    assert!(
        !contains(&on_disk, b"SQLite format 3"),
        "no plaintext SQLite header"
    );
    assert!(!contains(&on_disk, sale.receipt_number.as_bytes()));
    assert!(!contains(&on_disk, sale.doc_id.as_bytes()));
    assert!(!contains(&on_disk, b"Panadol 500mg"));
    assert!(!contains(&on_disk, identity.device_token.as_bytes()));

    // Without the key, SQLite cannot read it.
    let plain = rusqlite::Connection::open(&rig.db_path).unwrap();
    assert!(plain
        .query_row("SELECT count(*) FROM sqlite_master", [], |r| r
            .get::<_, i64>(0))
        .is_err());

    // With the key from secure storage it reads.
    let keyed = raw_connection(&rig.db_path, &rig.db_key);
    assert!(
        keyed
            .query_row("SELECT count(*) FROM sqlite_master", [], |r| r
                .get::<_, i64>(0))
            .unwrap()
            > 0
    );
}

#[test]
fn test_SYN_2_database_key_created_once_in_secure_storage() {
    let mut rig = Rig::fresh();

    // Rig::fresh checked that the first open stored exactly one secret.
    assert_eq!(rig.db_key.len(), 32, "a 32-byte database key");
    assert_eq!(rig.keys.write_count(), 1);
    let name = rig.keys.snapshot().keys().next().unwrap().clone();

    rig.reopen();
    rig.reopen();
    assert_eq!(rig.keys.write_count(), 1, "reopening reuses the stored key");
    assert_eq!(rig.keys.snapshot().get(&name), Some(&rig.db_key));

    // The key is kept in secure storage only, never written next to the database.
    let on_disk = rig.dir.all_bytes();
    assert!(!contains(&on_disk, &rig.db_key));
    assert!(!contains(&on_disk, hex(&rig.db_key).as_bytes()));
    assert!(!contains(
        &on_disk,
        hex(&rig.db_key).to_uppercase().as_bytes()
    ));

    // A second, unrelated install gets its own key.
    let other = Rig::fresh();
    assert_ne!(other.db_key, rig.db_key);
}

#[test]
fn test_SYN_2_wrong_key_cannot_open_database() {
    let mut rig = Rig::ready();
    let sale = rig.sell(1);
    rig.pos = None;

    // A key store without this database's key cannot open it, through the library or directly.
    let stranger = MemoryKeyStore::new();
    assert!(LocalDb::open(&rig.db_path, &stranger).is_err());
    assert!(Pos::open(
        &rig.db_path,
        Box::new(MemoryKeyStore::new()),
        Box::new(RecordingPrinter::new()),
        Box::new(FakeServer::new()),
    )
    .is_err());

    let wrong = raw_connection(&rig.db_path, &[7u8; 32]);
    assert!(wrong
        .query_row("SELECT count(*) FROM sqlite_master", [], |r| r
            .get::<_, i64>(0))
        .is_err());

    // The failed attempts did not damage or replace the database.
    let db = LocalDb::open(&rig.db_path, &rig.keys).expect("the right key still opens it");
    let held = db.held_documents().unwrap();
    assert_eq!(held.len(), 1);
    assert_eq!(held[0].doc_id, sale.doc_id);
}
