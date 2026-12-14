//! Slice 10: My profile on the shell, a user's own display name and photo (PRM-1, own name and
//! photo only; Q-131, Q-149, Q-150; sync-api.yaml `POST /users/profile`, ProfileRequest,
//! ProfileResponse, CashierItem).
//!
//! API under test:
//! - New: `Pos::update_profile(&mut self, name: &str, photo: Option<&str>, pin: &str) -> Result<Cashier, Error>`
//!   (photo: base64url of the image bytes, as the screen sends it; None removes the photo). Online
//!   only: it sends `POST /users/profile` with the device token and the JSON body
//!   `{user_id, pin, name, photo}` (user_id: the user who unlocked the POS) and is never queued.
//!   On 200 it keeps the answer's `cashier` like a cashiers item from /sync/state and returns it.
//!   Errors: `Error::Locked` while locked (nothing sent); `Error::Offline` when the server cannot
//!   be reached; `Error::Server { status, error }` for a refusal (403 `wrong_pin`, 422, 429). A
//!   refusal changes nothing kept on the device.
//! - `Cashier` gains `photo: Option<String>` (base64url, from /sync/state `cashiers` `photo`).
//! - The Tauri command `update_profile` takes `{ name, photo, pin }` (Profile.test.tsx).
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{Cashier, Error};
use serde_json::{json, Value};
use support::*;

/// A photo as base64url (the bytes are not looked at by the shell).
const PHOTO: &str =
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ_pLvAAAAAElFTkSuQmCC";

fn profile_requests(rig: &Rig) -> Vec<Value> {
    rig.server
        .requests()
        .iter()
        .filter(|r| r.path.ends_with("/users/profile"))
        .map(|r| {
            assert_eq!(r.method, "POST");
            assert!(r.bearer.is_some(), "sent with the device token");
            serde_json::from_slice(r.body.as_deref().expect("a body")).expect("a JSON body")
        })
        .collect()
}

fn me(rig: &mut Rig) -> Cashier {
    rig.pos()
        .cashiers()
        .expect("cashiers")
        .into_iter()
        .find(|c| c.user_id == CASHIER_USER_ID)
        .expect("the signed-in cashier is kept")
}

#[test]
fn test_PRM_1_my_profile_save_asks_for_pin_and_sends_name_and_photo() {
    let mut rig = Rig::ready();
    assert_eq!(me(&mut rig).photo, None);

    // Saved with the PIN: the signed-in user's id, the PIN as typed, the name and the photo.
    let saved = rig
        .pos()
        .update_profile("Sana Khan", Some(PHOTO), "2468")
        .expect("saved online");
    assert_eq!(
        profile_requests(&rig),
        vec![
            json!({ "user_id": CASHIER_USER_ID, "pin": "2468", "name": "Sana Khan", "photo": PHOTO })
        ]
    );
    assert_eq!(saved.user_id, CASHIER_USER_ID);
    assert_eq!(saved.name, "Sana Khan");
    assert_eq!(saved.photo.as_deref(), Some(PHOTO));
    let kept = me(&mut rig);
    assert_eq!(
        (kept.name.as_str(), kept.photo.as_deref()),
        ("Sana Khan", Some(PHOTO))
    );

    // No photo: sent as null.
    rig.pos()
        .update_profile("Sana Khan", None, "2468")
        .expect("photo removed");
    assert_eq!(profile_requests(&rig)[1]["photo"], Value::Null);
    assert_eq!(me(&mut rig).photo, None);

    // A wrong PIN: the server's refusal, nothing changes on the device.
    rig.server.with(|s| {
        s.profile_status = 403;
        s.profile_error = "wrong_pin".to_string();
    });
    match rig
        .pos()
        .update_profile("Someone Else", Some(PHOTO), "1111")
    {
        Err(Error::Server { status: 403, error }) => assert_eq!(error, "wrong_pin"),
        other => panic!("wrong PIN: expected the server's 403, got {other:?}"),
    }
    assert_eq!(me(&mut rig).name, "Sana Khan");

    // Offline: it needs a connection, and nothing is queued for later.
    rig.server.with(|s| {
        s.profile_status = 200;
        s.online = false;
    });
    match rig.pos().update_profile("Offline Name", None, "2468") {
        Err(Error::Offline(_)) => {}
        other => panic!("offline: expected Error::Offline, got {other:?}"),
    }
    assert_eq!(me(&mut rig).name, "Sana Khan");
    let tried = profile_requests(&rig).len();
    rig.server.with(|s| s.online = true);
    // A real server re-sends the saved name (and no photo) with the user's new change_xid.
    serve_cashiers(
        &rig.server,
        vec![
            cashier_item(CASHIER_USER_ID, "Sana Khan", "cashier", PIN_HASH),
            cashier_item(
                MANAGER_USER_ID,
                "manager@acme.example",
                "manager",
                PIN_1357_HASH,
            ),
        ],
    );
    rig.pos().sync().expect("sync");
    assert_eq!(profile_requests(&rig).len(), tried, "not re-sent by a sync");

    // Locked: refused before anything is sent.
    rig.pos().lock().expect("lock");
    match rig.pos().update_profile("Locked Name", None, "2468") {
        Err(Error::Locked) => {}
        other => panic!("locked: expected Error::Locked, got {other:?}"),
    }
    assert_eq!(profile_requests(&rig).len(), tried);

    // The new name is kept across a restart, until /sync/state says otherwise.
    rig.reopen();
    assert_eq!(me(&mut rig).name, "Sana Khan");
}
