//! SYN-5: retention, retry with the exact bytes, batches, purge after 14 days, server epoch
//! change, the state cursor and re-applying own documents above posted-through
//! (sync-api.yaml /sync/documents and /sync/state; envelope.md section 1; TXN-2).
#![allow(non_snake_case)]

mod support;

use std::collections::BTreeSet;
use std::time::{Duration, SystemTime};

use serde_json::json;
use support::*;

const DAY: Duration = Duration::from_secs(86_400);

fn acknowledged(rig: &mut Rig) -> Vec<(String, bool)> {
    rig.pos()
        .held_documents()
        .unwrap()
        .into_iter()
        .map(|d| (d.doc_id, d.acknowledged))
        .collect()
}

#[test]
fn test_SYN_5_unacknowledged_documents_are_kept() {
    let mut rig = Rig::ready();
    let sale = rig.sell(2);
    let far_future = SystemTime::now() + 400 * DAY;

    // Unreachable server, a failed request, and every per-document refusal: still held, not acknowledged.
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();
    rig.server.with(|s| s.online = true);
    let replies = [
        DocumentsReply::HttpStatus(500),
        DocumentsReply::HttpStatus(503),
        DocumentsReply::Status("rejected_signature"),
        DocumentsReply::Status("rejected_malformed"),
        DocumentsReply::Status("conflict"),
    ];
    for reply in replies {
        rig.server.with(|s| s.documents_reply = reply.clone());
        let _ = rig.pos().sync();
        rig.pos().purge_acknowledged(far_future).unwrap();
        assert_eq!(
            acknowledged(&mut rig),
            vec![(sale.doc_id.clone(), false)],
            "{reply:?}"
        );
    }

    // Kept across a restart too.
    rig.reopen();
    rig.pos().purge_acknowledged(far_future).unwrap();
    assert_eq!(acknowledged(&mut rig), vec![(sale.doc_id.clone(), false)]);

    // Once acknowledged it is marked so.
    rig.server.with(|s| s.documents_reply = DocumentsReply::Ack);
    rig.pos().sync().unwrap();
    assert_eq!(acknowledged(&mut rig), vec![(sale.doc_id.clone(), true)]);
}

#[test]
fn test_SYN_5_retry_resends_exact_same_bytes() {
    let mut rig = Rig::ready();
    let sale = rig.sell(5);
    let held = rig.pos().held_documents().unwrap().remove(0);

    rig.server
        .with(|s| s.documents_reply = DocumentsReply::HttpStatus(500));
    let _ = rig.pos().sync();
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();
    rig.reopen();
    rig.server.with(|s| {
        s.online = true;
        s.documents_reply = DocumentsReply::Ack;
    });
    rig.pos().sync().unwrap();

    let attempts: Vec<_> = sent_batches(&rig.server.requests())
        .into_iter()
        .flatten()
        .filter(|(id, _, _)| id == &sale.doc_id)
        .collect();
    assert!(
        attempts.len() >= 2,
        "sent at least twice: {}",
        attempts.len()
    );
    for (_, bytes, signature) in &attempts {
        assert_eq!(bytes, &held.bytes, "the exact bytes first saved");
        assert_eq!(signature, &held.signature);
    }
    let stored = rig
        .server
        .with(|s| s.inbox.get(&sale.doc_id).unwrap().0.clone());
    assert_eq!(stored, held.bytes);

    // An acknowledged document is not sent again.
    let before = rig.server.request_count();
    rig.pos().sync().unwrap();
    let again = sent_batches(&rig.server.requests()[before..]);
    assert!(!again.iter().flatten().any(|(id, _, _)| id == &sale.doc_id));
}

#[test]
fn test_SYN_5_batches_hold_at_most_100_documents() {
    let mut rig = Rig::ready();
    for _ in 0..250 {
        rig.sell(1);
    }

    rig.pos().sync().unwrap();

    let batches = sent_batches(&rig.server.requests());
    assert!(!batches.is_empty());
    for batch in &batches {
        assert!(
            !batch.is_empty() && batch.len() <= 100,
            "batch of {}",
            batch.len()
        );
    }
    let distinct: BTreeSet<String> = batches
        .iter()
        .flatten()
        .map(|(id, _, _)| id.clone())
        .collect();
    assert_eq!(distinct.len(), 250);
    assert!(acknowledged(&mut rig).iter().all(|(_, ack)| *ack));
}

#[test]
fn test_SYN_5_acknowledged_documents_purged_after_14_days() {
    let mut rig = Rig::ready();
    let acked = rig.sell(1);
    rig.pos().sync().unwrap();
    rig.server.with(|s| s.online = false);
    let unacked = rig.sell(1);
    let _ = rig.pos().sync();
    let now = SystemTime::now();

    rig.pos().purge_acknowledged(now + 13 * DAY).unwrap();
    assert_eq!(
        acknowledged(&mut rig),
        vec![
            (acked.doc_id.clone(), true),
            (unacked.doc_id.clone(), false)
        ],
        "kept for 14 days after acknowledgement"
    );

    rig.pos().purge_acknowledged(now + 15 * DAY).unwrap();
    assert_eq!(
        acknowledged(&mut rig),
        vec![(unacked.doc_id.clone(), false)]
    );

    rig.pos().purge_acknowledged(now + 400 * DAY).unwrap();
    assert_eq!(
        acknowledged(&mut rig),
        vec![(unacked.doc_id.clone(), false)],
        "never purged unacknowledged"
    );
}

#[test]
fn test_SYN_5_server_epoch_change_resends_all_held_and_pulls_full_state() {
    let mut rig = Rig::ready();
    let first = rig.sell(1);
    let second = rig.sell(2);
    rig.pos().sync().unwrap();
    let held = rig.pos().held_documents().unwrap();
    assert!(held.iter().all(|d| d.acknowledged));

    // The server is restored: its epoch changes and its inbox lost both documents.
    rig.server.with(|s| {
        s.server_epoch = 2;
        s.inbox.clear();
    });
    let mark = rig.server.request_count();
    rig.pos().sync().unwrap();
    rig.pos().sync().unwrap();
    let after = rig.server.requests()[mark..].to_vec();

    let resent: Vec<_> = sent_batches(&after).into_iter().flatten().collect();
    for d in &held {
        assert!(
            resent.iter().any(|(id, bytes, sig)| id == &d.doc_id
                && bytes == &d.bytes
                && sig == &d.signature),
            "re-sent with the exact bytes: {}",
            d.doc_id
        );
    }
    assert!(rig
        .server
        .with(|s| s.inbox.contains_key(&first.doc_id) && s.inbox.contains_key(&second.doc_id)));
    assert!(
        state_requests(&after)
            .iter()
            .any(|r| cursor_of(r).is_none()),
        "full state re-downloaded without a cursor"
    );
}

#[test]
fn test_SYN_5_state_cursor_stored_and_sent_on_next_pull() {
    let mut rig = Rig::fresh();
    rig.pos().register("ABCD2345").unwrap();

    rig.pos().sync().unwrap();
    rig.pos().sync().unwrap();
    rig.reopen();
    rig.pos().sync().unwrap();

    let cursors: Vec<Option<String>> = state_requests(&rig.server.requests())
        .iter()
        .map(cursor_of)
        .collect();
    assert_eq!(
        cursors,
        vec![None, Some("c1".to_string()), Some("c2".to_string())],
        "first pull is full; each later pull sends the cursor the previous one returned, across restarts"
    );
    for r in state_requests(&rig.server.requests()) {
        assert_eq!(r.method, "GET");
        assert!(r.bearer.is_some());
    }
}

#[test]
fn test_SYN_5_own_documents_above_posted_through_reapplied_to_stock() {
    let mut rig = Rig::ready();
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 100);

    rig.sell(3); // sequence 1
    rig.sell(5); // sequence 2
    assert_eq!(
        rig.pos().stock(PRODUCT_ID).unwrap(),
        92,
        "own unposted sales count locally"
    );

    // Server has posted only sequence 1; its snapshot includes it, so only sequence 2 is re-applied.
    let mark = |epoch: i64, sequence: i64| json!({ "device_id": DEVICE_ID, "install_epoch": epoch, "device_sequence": sequence });
    rig.server.with(|s| {
        s.changes = catalog_changes(97);
        s.posted_through =
            json!([mark(2, 1), { "device_id": 99, "install_epoch": 1, "device_sequence": 40 }]);
    });
    rig.pos().sync().unwrap();
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 92);

    // Another counter sold 2; both of ours are posted now.
    rig.server.with(|s| {
        s.changes = catalog_changes(90);
        s.posted_through = json!([mark(2, 2)]);
    });
    rig.pos().sync().unwrap();
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 90);

    // A mark for an earlier epoch of this device does not cover this epoch's documents.
    rig.sell(4); // sequence 3
    rig.server.with(|s| {
        s.changes = catalog_changes(90);
        s.posted_through = json!([mark(1, 50), mark(2, 2)]);
    });
    rig.pos().sync().unwrap();
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 86);
}

/// Q-146 (owner, 2026-12-14): `/sync/state` carries the store's name at the top level as
/// `store_name`; the shell keeps it in the device database for the top bar and the lock screen.
/// `Pos::store_name(&self) -> Result<Option<String>, Error>`: None before any state has carried
/// it; the latest name after each pull; kept across a reopen (and while offline).
#[test]
fn test_SYN_5_store_name_kept_from_state() {
    let mut rig = Rig::fresh();
    rig.server
        .with(|s| s.store_name = Some("Acme Pharmacy".to_string()));
    assert_eq!(rig.pos().store_name().unwrap(), None, "nothing pulled yet");
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
    assert_eq!(
        rig.pos().store_name().unwrap().as_deref(),
        Some("Acme Pharmacy")
    );

    // Renamed on the store screen: the next pull brings the new name.
    rig.server
        .with(|s| s.store_name = Some("Acme Pharmacy Gulberg".to_string()));
    rig.pos().sync().expect("second sync");
    assert_eq!(
        rig.pos().store_name().unwrap().as_deref(),
        Some("Acme Pharmacy Gulberg")
    );

    // Kept in the device database, offline too.
    rig.server.with(|s| s.online = false);
    rig.reopen();
    assert_eq!(
        rig.pos().store_name().unwrap().as_deref(),
        Some("Acme Pharmacy Gulberg")
    );
}
