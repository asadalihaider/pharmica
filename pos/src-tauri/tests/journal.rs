//! SYN-2 (slice 7 part; Q-047, Q-048, Q-077, Q-140): every bill is also appended to a journal on
//! a second drive, USB stick or cloud-synced folder, sealed to the tenant recovery key so the counter can write it but
//! not read it; a missing or failing journal never blocks a sale and is reported with every
//! batch; the database key is backed up to the server sealed to the same recovery key.
//!
//! The test-facing API is described at the top of `support/mod.rs` (slice 7).
//!
//! Q-140 (owner, 2026-12-14; SYN-2 amended): a folder on the database's volume is no longer
//! refused. It is accepted and written to as usual (`status` "ok"), and `JournalStatus` gains
//! `same_volume: bool`, true while the journal folder is on the database's volume (by `Volumes`),
//! false otherwise and when no folder is set, so the counter can show its warning banner.
#![allow(non_snake_case)]

mod support;

use std::sync::{Arc, Mutex};

use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use support::*;

/// The business date of the clock rigs at T0.
const DATE: &str = "2026-12-10";

fn verifies(public_key: &[u8], bytes: &[u8], signature: &[u8]) -> bool {
    let key = VerifyingKey::from_bytes(public_key.try_into().expect("32-byte public key")).unwrap();
    let signature = Signature::from_slice(signature).expect("64-byte signature");
    key.verify(bytes, &signature).is_ok()
}

fn is_rfc3339(text: &str) -> bool {
    let b = text.as_bytes();
    b.len() >= 20
        && b[4] == b'-'
        && b[7] == b'-'
        && (b[10] == b'T' || b[10] == b't')
        && b[13] == b':'
        && b[16] == b':'
        && (text.ends_with('Z')
            || text.ends_with('z')
            || b[b.len() - 6] == b'+'
            || b[b.len() - 6] == b'-')
}

/// A clock rig with its journal on a USB stick, set by a manager (Q-088).
fn rig_with_journal() -> (Rig, std::path::PathBuf) {
    let mut rig = Rig::at_t0();
    rig.unlock_as(MANAGER_USER_ID, MANAGER_PIN);
    let stick = rig.plug_stick();
    rig.pos()
        .set_journal_folder(&stick)
        .expect("a folder on another volume is accepted");
    (rig, stick)
}

#[test]
fn test_SYN_2_sale_journalled_before_print() {
    let (mut rig, stick) = rig_with_journal();
    assert_eq!(rig.pos().journal_status().unwrap().status, "ok");

    // At the moment the printer is called, the journal already holds the bill.
    let seen: Arc<Mutex<Vec<Vec<String>>>> = Arc::default();
    let (folder, seen_by_hook) = (stick.clone(), seen.clone());
    rig.printer.on_print(move |_| {
        seen_by_hook
            .lock()
            .unwrap()
            .push(journal_lines(&folder, DATE));
    });

    let first = rig.sell(3);
    let second = rig.sell(1);

    assert!(first.printed && second.printed);
    let seen = seen.lock().unwrap().clone();
    assert_eq!(seen.len(), 2, "the printer ran twice");
    assert_eq!(
        seen[0].len(),
        1,
        "the first bill was journalled before it printed"
    );
    assert_eq!(
        seen[1].len(),
        2,
        "the second bill was journalled before it printed"
    );
    assert_eq!(
        open_journal_line(&seen[0][0])["doc_id"],
        json!(first.doc_id)
    );
    assert_eq!(
        open_journal_line(&seen[1][1])["doc_id"],
        json!(second.doc_id)
    );

    // One append-only file per business date, nothing else in the folder.
    let files: Vec<String> = std::fs::read_dir(&stick)
        .unwrap()
        .map(|e| e.unwrap().file_name().to_string_lossy().into_owned())
        .collect();
    assert_eq!(files, vec![format!("journal-{DATE}.pjl")]);
    assert_eq!(journal_lines(&stick, DATE), seen[1]);
    assert_eq!(rig.pos().journal_status().unwrap().status, "ok");
}

#[test]
fn test_SYN_2_journal_entry_opens_with_recovery_secret() {
    let (mut rig, stick) = rig_with_journal();
    let sales = [rig.sell(2), rig.sell(5)];

    let held = rig.pos().held_documents().unwrap();
    let device_key = registered_public_key(&rig.server);
    let lines = journal_lines(&stick, DATE);
    let entries: Vec<Value> = lines.iter().map(|l| open_journal_line(l)).collect();

    for sale in &sales {
        let entry = entries
            .iter()
            .find(|e| e["doc_id"] == json!(sale.doc_id))
            .unwrap_or_else(|| panic!("sale {} is in the journal", sale.doc_id));
        let mut keys: Vec<&str> = entry
            .as_object()
            .unwrap()
            .keys()
            .map(String::as_str)
            .collect();
        keys.sort();
        assert_eq!(
            keys,
            vec!["bytes", "doc_id", "receipt_number", "sha256", "signature"]
        );
        let document = held.iter().find(|d| d.doc_id == sale.doc_id).unwrap();
        assert_eq!(entry["receipt_number"], json!(sale.receipt_number));
        let bytes = decode_b64_any(entry["bytes"].as_str().unwrap());
        assert_eq!(bytes, document.bytes, "the exact document bytes");
        let signature = decode_b64_any(entry["signature"].as_str().unwrap());
        assert_eq!(signature, document.signature);
        assert!(verifies(&device_key, &bytes, &signature));
        assert_eq!(entry["sha256"], json!(hex(&Sha256::digest(&bytes))));
    }

    // The counter cannot read it back: nothing is in clear, and another key does not open it.
    let raw = std::fs::read(journal_file(&stick, DATE)).unwrap();
    for sale in &sales {
        assert!(!contains(&raw, sale.doc_id.as_bytes()));
        assert!(!contains(&raw, sale.receipt_number.as_bytes()));
    }
    let stranger = crypto_box::SecretKey::from([0x11; 32]);
    for line in &lines {
        assert!(stranger.unseal(&decode_b64_any(line)).is_err());
    }
}

#[test]
fn test_SYN_2_journal_on_database_volume_accepted_with_warning() {
    let mut rig = Rig::at_t0();
    // Only an owner or manager sets the journal folder (Q-088).
    rig.unlock_as(MANAGER_USER_ID, MANAGER_PIN);
    assert!(
        !rig.pos().journal_status().unwrap().same_volume,
        "no folder set: not on the database's volume"
    );
    // A folder next to the database, on its volume ("C:"): accepted, with a warning (Q-140).
    let same_volume = rig.dir.0.join("journal-on-c");
    std::fs::create_dir_all(&same_volume).unwrap();

    rig.pos()
        .set_journal_folder(&same_volume)
        .expect("a journal on the database's volume is accepted (Q-140)");

    let sale = rig.sell(1);
    assert!(sale.printed);
    let status = rig.pos().journal_status().unwrap();
    assert_eq!(status.status, "ok", "written to as usual");
    assert!(
        status.same_volume,
        "the shell reports the journal is on the database's volume"
    );
    let entries: Vec<Value> = journal_lines(&same_volume, DATE)
        .iter()
        .map(|l| open_journal_line(l))
        .collect();
    assert!(
        entries.iter().any(|e| e["doc_id"] == json!(sale.doc_id)),
        "the bill is journalled there, sealed"
    );
    let raw = std::fs::read(journal_file(&same_volume, DATE)).unwrap();
    assert!(!contains(&raw, sale.doc_id.as_bytes()), "nothing in clear");

    // A folder on another volume is accepted and used, with no warning.
    let stick = rig.plug_stick();
    rig.pos()
        .set_journal_folder(&stick)
        .expect("another volume");
    let next = rig.sell(1);
    let status = rig.pos().journal_status().unwrap();
    assert_eq!(status.status, "ok");
    assert!(!status.same_volume, "a stick is not the database's volume");
    let entries: Vec<Value> = journal_lines(&stick, DATE)
        .iter()
        .map(|l| open_journal_line(l))
        .collect();
    assert!(entries.iter().any(|e| e["doc_id"] == json!(next.doc_id)));
    let on_c: Vec<Value> = journal_lines(&same_volume, DATE)
        .iter()
        .map(|l| open_journal_line(l))
        .collect();
    assert!(
        !on_c.iter().any(|e| e["doc_id"] == json!(next.doc_id)),
        "the old folder is no longer written to"
    );
}

#[test]
fn test_SYN_2_missing_journal_never_blocks_sale() {
    let mut rig = Rig::at_t0();
    // Only an owner or manager sets the journal folder (Q-088).
    rig.unlock_as(MANAGER_USER_ID, MANAGER_PIN);

    // No journal folder set: missing.
    let status = rig.pos().journal_status().unwrap();
    assert_eq!(status.status, "missing");
    assert!(is_rfc3339(&status.since), "{}", status.since);
    let sale = rig.sell(2);
    assert!(sale.printed);
    assert_eq!(rig.printer.printed().len(), 1);
    assert_eq!(rig.pos().journal_status().unwrap().status, "missing");

    // The stick is pulled out: the sale still completes and prints, and the journal is not ok.
    let stick = rig.plug_stick();
    rig.pos().set_journal_folder(&stick).unwrap();
    assert_eq!(rig.pos().journal_status().unwrap().status, "ok");
    std::fs::remove_dir_all(&stick).unwrap();

    let after = rig
        .pos()
        .complete_sale(&Rig::sale_of(1))
        .expect("a sale with the journal gone still completes");

    assert!(after.printed);
    assert_eq!(rig.printer.printed().len(), 2);
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .any(|d| d.doc_id == after.doc_id));
    assert_ne!(rig.pos().journal_status().unwrap().status, "ok");
}

#[test]
fn test_SYN_2_failing_journal_never_blocks_sale() {
    let (mut rig, stick) = rig_with_journal();

    // Today's journal file cannot be written: a directory stands where it should be.
    let file = journal_file(&stick, DATE);
    let _ = std::fs::remove_file(&file);
    std::fs::create_dir(&file).unwrap();

    let sale = rig
        .pos()
        .complete_sale(&Rig::sale_of(2))
        .expect("a sale with a failing journal still completes");

    assert!(sale.printed);
    assert_eq!(rig.printer.printed().len(), 1);
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .any(|d| d.doc_id == sale.doc_id));
    let status = rig.pos().journal_status().unwrap();
    assert_eq!(status.status, "failing");
    assert!(is_rfc3339(&status.since), "{}", status.since);

    // Once it can be written again, the next sale is journalled and the status is ok.
    std::fs::remove_dir(&file).unwrap();
    let next = rig.sell(1);
    assert_eq!(rig.pos().journal_status().unwrap().status, "ok");
    let entries: Vec<Value> = journal_lines(&stick, DATE)
        .iter()
        .map(|l| open_journal_line(l))
        .collect();
    assert!(entries.iter().any(|e| e["doc_id"] == json!(next.doc_id)));
}

#[test]
fn test_SYN_2_journal_status_sent_with_batch() {
    let mut rig = Rig::at_t0();
    // Only an owner or manager sets the journal folder (Q-088).
    rig.unlock_as(MANAGER_USER_ID, MANAGER_PIN);

    rig.sell(1);
    rig.pos().sync().unwrap();
    let stick = rig.plug_stick();
    rig.pos().set_journal_folder(&stick).unwrap();
    rig.sell(1);
    rig.pos().sync().unwrap();
    let file = journal_file(&stick, DATE);
    let _ = std::fs::remove_file(&file);
    std::fs::create_dir(&file).unwrap();
    rig.sell(1);
    rig.pos().sync().unwrap();

    let batches = document_batch_bodies(&rig.server.requests());
    assert_eq!(batches.len(), 3, "one batch per sync with a held document");
    let reported: Vec<&str> = batches
        .iter()
        .map(|b| {
            b["journal_status"]
                .as_str()
                .expect("journal_status in every batch")
        })
        .collect();
    assert_eq!(reported, vec!["missing", "ok", "failing"]);
    for batch in &batches {
        let since = batch["journal_status_since"]
            .as_str()
            .expect("journal_status_since in every batch");
        assert!(is_rfc3339(since), "{since}");
    }
    let last = rig.pos().journal_status().unwrap();
    assert_eq!(batches[2]["journal_status_since"], json!(last.since));
}

#[test]
fn test_SYN_2_database_key_backup_uploaded_after_register() {
    let mut rig = Rig::fresh();
    let identity = rig.pos().register("ABCD2345").unwrap();
    rig.pos().sync().unwrap();

    let uploads = key_backup_requests(&rig.server.requests());
    assert_eq!(uploads.len(), 1, "one upload, stored at the first attempt");
    let upload = &uploads[0];
    assert_eq!(upload.method, "POST");
    assert_eq!(
        upload.bearer.as_deref(),
        Some(identity.device_token.as_str())
    );
    let body: Value = serde_json::from_slice(upload.body.as_deref().unwrap()).unwrap();
    assert_eq!(body.as_object().unwrap().len(), 1, "only sealed_key");
    let sealed = unb64url(body["sealed_key"].as_str().unwrap());
    assert_eq!(sealed.len(), 80, "a sealed box of a 32-byte key");
    assert_eq!(
        unseal(&sealed).expect("sealed to the tenant recovery key"),
        rig.db_key,
        "the database key"
    );
    assert!(!contains(&sealed, &rig.db_key));

    // Stored: later syncs and restarts do not upload it again.
    rig.pos().sync().unwrap();
    rig.reopen();
    rig.pos().sync().unwrap();
    assert_eq!(key_backup_requests(&rig.server.requests()).len(), 1);

    // A new install epoch backs the key up again, with the new token.
    rig.server.with(|s| {
        s.register_reply["install_epoch"] = json!(3);
        s.register_reply["device_token"] =
            json!("1.c2Vjb25kLWVwb2NoLXRva2VuLWZvci10ZXN0cy0xMjM0NTY3ODkw");
    });
    rig.pos().register("WXYZ6789").unwrap();
    rig.pos().sync().unwrap();
    let uploads = key_backup_requests(&rig.server.requests());
    assert_eq!(uploads.len(), 2);
    assert_eq!(
        uploads[1].bearer.as_deref(),
        Some("1.c2Vjb25kLWVwb2NoLXRva2VuLWZvci10ZXN0cy0xMjM0NTY3ODkw")
    );
    let body: Value = serde_json::from_slice(uploads[1].body.as_deref().unwrap()).unwrap();
    assert_eq!(
        unseal(&unb64url(body["sealed_key"].as_str().unwrap())).unwrap(),
        rig.db_key
    );
}

#[test]
fn test_SYN_2_key_backup_retried_until_stored() {
    let mut rig = Rig::fresh();
    rig.server.with(|s| s.key_backup_status = 500);

    rig.pos()
        .register("ABCD2345")
        .expect("registration does not wait for the backup");
    let _ = rig.pos().sync();
    assert_eq!(key_backup_requests(&rig.server.requests()).len(), 1);

    // Still failing, then offline: it keeps trying on every sync.
    let _ = rig.pos().sync();
    assert_eq!(key_backup_requests(&rig.server.requests()).len(), 2);
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();

    // After a restart, with the server back, it is stored, and then not sent again.
    rig.reopen();
    rig.server.with(|s| {
        s.online = true;
        s.key_backup_status = 200;
    });
    let before = key_backup_requests(&rig.server.requests()).len();
    rig.pos().sync().unwrap();
    let uploads = key_backup_requests(&rig.server.requests());
    assert_eq!(
        uploads.len(),
        before + 1,
        "uploaded once the server stores it"
    );
    rig.pos().sync().unwrap();
    assert_eq!(
        key_backup_requests(&rig.server.requests()).len(),
        before + 1
    );

    for upload in &uploads {
        let body: Value = serde_json::from_slice(upload.body.as_deref().unwrap()).unwrap();
        assert_eq!(
            unseal(&unb64url(body["sealed_key"].as_str().unwrap())).unwrap(),
            rig.db_key
        );
    }
}

#[test]
fn test_SYN_2_only_owner_or_manager_sets_journal_folder() {
    let mut rig = Rig::at_t0();
    let stick = rig.plug_stick();
    // Unlocked by a cashier: refused, and nothing changes.
    rig.unlock_as(CASHIER_USER_ID, PIN);
    assert!(
        rig.pos().set_journal_folder(&stick).is_err(),
        "a cashier cannot set the journal folder"
    );
    assert_eq!(rig.pos().journal_status().unwrap().status, "missing");
    rig.sell(1);
    assert!(journal_lines(&stick, DATE).is_empty(), "no journal written");

    // Unlocked by a manager: accepted and used.
    rig.unlock_as(MANAGER_USER_ID, MANAGER_PIN);
    rig.pos()
        .set_journal_folder(&stick)
        .expect("a manager sets the journal folder");
    let sale = rig.sell(1);
    assert_eq!(rig.pos().journal_status().unwrap().status, "ok");
    let entries: Vec<Value> = journal_lines(&stick, DATE)
        .iter()
        .map(|l| open_journal_line(l))
        .collect();
    assert!(entries.iter().any(|e| e["doc_id"] == json!(sale.doc_id)));

    // The cashier who unlocks next cannot change it.
    let other = rig.dir.0.join("other-stick");
    std::fs::create_dir_all(&other).unwrap();
    rig.volumes.mount(&other, "F:");
    rig.unlock_as(CASHIER_USER_ID, PIN);
    assert!(rig.pos().set_journal_folder(&other).is_err());
    let next = rig.sell(1);
    let entries: Vec<Value> = journal_lines(&stick, DATE)
        .iter()
        .map(|l| open_journal_line(l))
        .collect();
    assert!(
        entries.iter().any(|e| e["doc_id"] == json!(next.doc_id)),
        "still journalled to the manager's folder"
    );
    assert!(journal_lines(&other, DATE).is_empty());

    // An owner may set it too.
    serve_cashiers(
        &rig.server,
        vec![cashier_item(9, "owner@acme.example", "owner", PIN_HASH)],
    );
    rig.pos().sync().unwrap();
    rig.unlock_as(9, PIN);
    rig.pos()
        .set_journal_folder(&other)
        .expect("an owner sets the journal folder");
}
