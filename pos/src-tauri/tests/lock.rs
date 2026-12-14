//! SYN-7 (Q-079): the POS locks after 5 minutes without input, keeping the sale in progress, and
//! unlocks offline with a cashier's PIN, checked against the Argon2id hash from `/sync/state`
//! `cashiers`. After 5 wrong PINs every attempt waits 1 minute, doubling with each further
//! failure.
//!
//! The test-facing API is described at the top of `support/mod.rs` (slice 7).
#![allow(non_snake_case)]

mod support;

use std::time::Duration;

use pharmica_pos::Error;
use support::*;

fn cashier_ids(rig: &mut Rig) -> Vec<(i64, String)> {
    let mut list: Vec<(i64, String)> = rig
        .pos()
        .cashiers()
        .unwrap()
        .into_iter()
        .map(|c| (c.user_id, c.name))
        .collect();
    list.sort();
    list
}

/// A clock rig with two cashiers (PINs 2468 and 0421), awake.
fn rig_with_cashiers() -> Rig {
    let clock = FakeClock::at(t0());
    let mut rig = Rig::fresh_at(clock);
    serve_cashiers(
        &rig.server,
        vec![
            cashier_item(CASHIER_USER_ID, "cashier@acme.example", "cashier", PIN_HASH),
            cashier_item(
                OTHER_CASHIER_ID,
                "sana@acme.example",
                "cashier",
                OTHER_PIN_HASH,
            ),
        ],
    );
    rig.pos().register("ABCD2345").unwrap();
    rig.pos().sync().unwrap();
    rig.wake();
    rig
}

/// Idle long enough to lock.
fn lock(rig: &mut Rig) {
    rig.advance(Duration::from_secs(6 * 60));
    assert!(
        rig.pos().is_locked().unwrap(),
        "locked after 6 idle minutes"
    );
}

#[test]
fn test_SYN_7_cashiers_stored_from_state() {
    let mut rig = rig_with_cashiers();

    assert_eq!(
        cashier_ids(&mut rig),
        vec![
            (CASHIER_USER_ID, "cashier@acme.example".to_string()),
            (OTHER_CASHIER_ID, "sana@acme.example".to_string())
        ]
    );

    // Kept across a restart, and the hashes are not on disk in clear.
    rig.reopen();
    assert_eq!(cashier_ids(&mut rig).len(), 2);
    rig.pos = None;
    let disk = rig.dir.all_bytes();
    assert!(!contains(&disk, PIN_HASH.as_bytes()));
    assert!(!contains(&disk, b"sana@acme.example"));
    rig.reopen();

    // An incremental pull with a changed PIN: the new hash unlocks, the old one no longer does.
    serve_cashiers(
        &rig.server,
        vec![cashier_item(
            OTHER_CASHIER_ID,
            "sana@acme.example",
            "cashier",
            PIN_1357_HASH,
        )],
    );
    rig.pos().sync().unwrap();
    assert_eq!(
        cashier_ids(&mut rig).len(),
        2,
        "an incremental pull adds or replaces"
    );
    rig.wake();
    lock(&mut rig);
    assert!(rig.pos().unlock(OTHER_CASHIER_ID, OTHER_PIN).is_err());
    rig.pos()
        .unlock(OTHER_CASHIER_ID, "1357")
        .expect("the new PIN");

    // A full pull replaces the list: a cashier no longer listed is gone and cannot unlock.
    rig.server.with(|s| s.server_epoch = 2);
    serve_cashiers(
        &rig.server,
        vec![cashier_item(
            CASHIER_USER_ID,
            "cashier@acme.example",
            "cashier",
            PIN_HASH,
        )],
    );
    rig.pos().sync().unwrap();
    assert_eq!(
        cashier_ids(&mut rig),
        vec![(CASHIER_USER_ID, "cashier@acme.example".to_string())]
    );
    lock(&mut rig);
    assert!(rig.pos().unlock(OTHER_CASHIER_ID, "1357").is_err());
    assert!(rig.pos().is_locked().unwrap());
}

#[test]
fn test_SYN_7_unlock_with_correct_pin() {
    let mut rig = rig_with_cashiers();
    lock(&mut rig);
    rig.server.with(|s| s.online = false);
    let requests = rig.server.request_count();

    for (user_id, pin) in [
        (CASHIER_USER_ID, "1111"),
        (CASHIER_USER_ID, OTHER_PIN), // another cashier's PIN
        (999, PIN),                   // not a cashier
        (OTHER_CASHIER_ID, "421"),    // the leading zero matters
    ] {
        assert!(
            rig.pos().unlock(user_id, pin).is_err(),
            "user {user_id} PIN {pin} refused"
        );
        assert!(rig.pos().is_locked().unwrap());
    }

    rig.pos()
        .unlock(OTHER_CASHIER_ID, OTHER_PIN)
        .expect("the cashier's own PIN unlocks");

    assert!(!rig.pos().is_locked().unwrap());
    assert_eq!(rig.server.request_count(), requests, "checked offline");
    let sale = rig.sell(1);
    assert!(sale.printed);
}

#[test]
fn test_SYN_7_wrong_pins_back_off() {
    let mut rig = rig_with_cashiers();
    lock(&mut rig);

    for attempt in 1..=5 {
        assert!(
            rig.pos().unlock(CASHIER_USER_ID, "0000").is_err(),
            "wrong PIN {attempt}"
        );
    }

    // Now even the right PIN waits a minute.
    assert!(rig.pos().unlock(CASHIER_USER_ID, PIN).is_err());
    rig.advance(Duration::from_secs(59));
    assert!(rig.pos().unlock(CASHIER_USER_ID, PIN).is_err());
    assert!(rig.pos().is_locked().unwrap());

    // After the minute, a 6th wrong PIN doubles the wait to 2 minutes.
    rig.advance(Duration::from_secs(1));
    assert!(rig.pos().unlock(CASHIER_USER_ID, "0000").is_err());
    rig.advance(Duration::from_secs(119));
    assert!(rig.pos().unlock(CASHIER_USER_ID, PIN).is_err());

    // A 7th wrong PIN: 4 minutes.
    rig.advance(Duration::from_secs(1));
    assert!(rig.pos().unlock(CASHIER_USER_ID, "0000").is_err());
    rig.advance(Duration::from_secs(239));
    assert!(rig.pos().unlock(CASHIER_USER_ID, PIN).is_err());
    assert!(rig.pos().is_locked().unwrap());

    rig.advance(Duration::from_secs(1));
    rig.pos()
        .unlock(CASHIER_USER_ID, PIN)
        .expect("the right PIN after the wait");
    assert!(!rig.pos().is_locked().unwrap());

    // An unlock resets the count: one wrong PIN later is just wrong, and the right one works at once.
    rig.wake();
    lock(&mut rig);
    assert!(rig.pos().unlock(CASHIER_USER_ID, "0000").is_err());
    rig.pos().unlock(CASHIER_USER_ID, PIN).expect("no wait");
}

#[test]
fn test_SYN_7_locks_after_inactivity_keeping_sale() {
    let mut rig = rig_with_cashiers();
    let shift = rig.pos().open_shift(1_000).unwrap();
    let first = rig.sell(1);
    rig.pos().touch().unwrap();

    // Input keeps it open.
    rig.advance(Duration::from_secs(4 * 60 + 59));
    assert!(!rig.pos().is_locked().unwrap());
    rig.pos().touch().unwrap();
    rig.advance(Duration::from_secs(4 * 60 + 59));
    rig.pos().tick().unwrap();
    assert!(!rig.pos().is_locked().unwrap());

    // 5 minutes without input: locked, and input does not unlock it.
    rig.advance(Duration::from_secs(2));
    rig.pos().tick().unwrap();
    assert!(rig.pos().is_locked().unwrap());
    rig.pos().touch().unwrap();
    assert!(rig.pos().is_locked().unwrap());

    // Locked: the sale in progress cannot be completed by whoever is at the PC ...
    let in_progress = tendered_sale(3, vec![tender("cash", 300, None)], None);
    let held = rig.pos().held_documents().unwrap().len();
    let refused = rig.pos().complete_sale(&in_progress);
    assert!(matches!(refused, Err(Error::Locked)), "{refused:?}");
    assert_eq!(rig.pos().held_documents().unwrap().len(), held);
    assert_eq!(rig.printer.printed().len(), 1);

    // ... and nothing was lost: the shift and the earlier bill are as they were.
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift.clone()));
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .any(|d| d.doc_id == first.doc_id));

    // After the cashier's PIN the same sale completes in the same shift.
    rig.pos().unlock(CASHIER_USER_ID, PIN).unwrap();
    let done = rig
        .pos()
        .complete_sale(&in_progress)
        .expect("the kept sale completes");
    assert_eq!(done.total_paisa, 300);
    assert_eq!(done.device_sequence, first.device_sequence + 1);
    let doc = held_document(rig.pos(), &done.doc_id);
    assert_eq!(doc["shift_id"], serde_json::json!(shift.shift_id));
}

#[test]
fn test_SYN_7_shell_opens_locked() {
    let mut rig = rig_with_cashiers();
    let first = rig.sell(1);

    // A restart, with no time passing: the shell opens locked (Q-085).
    rig.reopen_locked();
    assert!(rig.pos().is_locked().unwrap(), "opens locked");
    rig.pos().touch().unwrap();
    assert!(rig.pos().is_locked().unwrap(), "input does not unlock it");
    let held = rig.pos().held_documents().unwrap().len();
    let printed = rig.printer.printed().len();
    let sale = rig.pos().complete_sale(&Rig::sale_of(1));
    assert!(matches!(sale, Err(Error::Locked)), "sale: {sale:?}");
    assert_eq!(rig.pos().held_documents().unwrap().len(), held);
    assert_eq!(rig.printer.printed().len(), printed);

    // A cashier's PIN unlocks it, and selling goes on.
    rig.pos()
        .unlock(OTHER_CASHIER_ID, OTHER_PIN)
        .expect("unlock after open");
    assert!(!rig.pos().is_locked().unwrap());
    let next = rig.sell(1);
    assert_eq!(next.device_sequence, first.device_sequence + 1);

    // A shell that has never been registered also opens locked.
    let mut fresh = Rig::fresh_at(FakeClock::at(t0()));
    assert!(fresh.pos().is_locked().unwrap());
}

#[test]
fn test_SYN_7_pin_back_off_survives_restart() {
    let mut rig = rig_with_cashiers();
    lock(&mut rig);
    for attempt in 1..=5 {
        assert!(
            rig.pos().unlock(CASHIER_USER_ID, "0000").is_err(),
            "wrong PIN {attempt}"
        );
    }
    assert!(rig.pos().unlock(CASHIER_USER_ID, PIN).is_err(), "waiting");
    rig.pos().tick().unwrap();

    // A restart does not end the wait.
    rig.restart_locked();
    assert!(rig.pos().is_locked().unwrap());
    assert!(
        rig.pos().unlock(CASHIER_USER_ID, PIN).is_err(),
        "still waiting after a restart"
    );

    // Nor does turning the PC clock back, or forward, and restarting again.
    rig.clock().set_skew(-86_400);
    rig.restart_locked();
    assert!(
        rig.pos().unlock(CASHIER_USER_ID, PIN).is_err(),
        "still waiting with the clock turned back"
    );
    rig.clock().set_skew(86_400);
    rig.restart_locked();
    assert!(
        rig.pos().unlock(CASHIER_USER_ID, PIN).is_err(),
        "still waiting with the clock turned forward"
    );
    assert!(rig.pos().is_locked().unwrap());

    // The count is kept too: after the wait, a 6th wrong PIN doubles it to 2 minutes.
    rig.advance(Duration::from_secs(3 * 60));
    assert!(rig.pos().unlock(CASHIER_USER_ID, "0000").is_err());
    assert!(
        rig.pos().unlock(CASHIER_USER_ID, PIN).is_err(),
        "the 6th wrong PIN starts a wait"
    );
    rig.advance(Duration::from_secs(119));
    assert!(rig.pos().unlock(CASHIER_USER_ID, PIN).is_err());
    rig.advance(Duration::from_secs(1));
    rig.pos()
        .unlock(CASHIER_USER_ID, PIN)
        .expect("the right PIN after the doubled wait");
    assert!(!rig.pos().is_locked().unwrap());
}

#[test]
fn test_SYN_7_cashier_deletion_removes_local_cashier() {
    // Q-116: an incremental /sync/state lists a disabled cashier, or one whose PIN was cleared, as a
    // `cashier` DeletionItem with the user id; the POS removes that cashier and its PIN hash.
    let mut rig = rig_with_cashiers();
    lock(&mut rig);
    rig.pos()
        .unlock(OTHER_CASHIER_ID, OTHER_PIN)
        .expect("Sana's PIN unlocks before the deletion");

    rig.server.with(|s| {
        s.changes["cashiers"] = serde_json::json!([]);
        s.changes["deletions"] = serde_json::json!([
            { "entity": "cashier", "id": OTHER_CASHIER_ID },
            { "entity": "cashier", "id": 999 }
        ]);
    });
    rig.pos().sync().unwrap();

    assert_eq!(
        cashier_ids(&mut rig),
        vec![(CASHIER_USER_ID, "cashier@acme.example".to_string())],
        "only the deleted cashier is removed; an unknown id is ignored"
    );

    // Offline, the removed cashier's PIN no longer unlocks; the other cashier's still does.
    rig.server.with(|s| s.online = false);
    rig.wake();
    lock(&mut rig);
    assert!(rig.pos().unlock(OTHER_CASHIER_ID, OTHER_PIN).is_err());
    assert!(rig.pos().is_locked().unwrap());

    // Still gone after a restart: the hash is removed from the local database, not only hidden.
    rig.reopen();
    assert_eq!(cashier_ids(&mut rig).len(), 1);
    rig.wake();
    lock(&mut rig);
    assert!(rig.pos().unlock(OTHER_CASHIER_ID, OTHER_PIN).is_err());
    rig.pos()
        .unlock(CASHIER_USER_ID, PIN)
        .expect("the remaining cashier unlocks");
}

/// Q-143 (owner, 2026-12-14; SYN-7): the device signing key is read from the system key store
/// (the Mac Keychain, Windows Credential Manager) once per app start and kept in memory, so a
/// sale does not ask the key store each time. `MemoryKeyStore` counts reads of
/// `pharmica_pos::SIGNING_KEY`; a `Pos` instance (one app start) reads it at most once, however
/// many sales it signs.
#[test]
fn test_SYN_7_signing_key_read_from_key_store_once() {
    let mut rig = Rig::ready();
    rig.keys.forget_reads();

    for quantity in 1..=5 {
        assert!(rig.sell(quantity).printed);
    }
    rig.pos().sync().expect("sync");
    rig.sell(2);
    assert!(
        rig.keys.read_count(pharmica_pos::SIGNING_KEY) <= 1,
        "six sales after unlock read the signing key {} times",
        rig.keys.read_count(pharmica_pos::SIGNING_KEY)
    );

    // A new app start (a new Pos instance) may read it once again, and only once.
    rig.keys.forget_reads();
    rig.reopen();
    for quantity in 1..=3 {
        rig.sell(quantity);
    }
    assert!(
        rig.keys.read_count(pharmica_pos::SIGNING_KEY) <= 1,
        "after reopening, three sales read the signing key {} times",
        rig.keys.read_count(pharmica_pos::SIGNING_KEY)
    );
}
