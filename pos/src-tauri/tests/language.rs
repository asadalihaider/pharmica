//! Slice 10: the counter's language, kept by the shell (LOC-1; Q-130, Q-148, Q-150).
//!
//! API under test (new):
//! - `Pos::language(&self) -> Result<String, Error>`: "en" or "ur"; "en" until one is set.
//! - `Pos::set_language(&mut self, language: &str) -> Result<(), Error>`: "en" or "ur", anything
//!   else `Error::Invalid` and nothing changes. Any user at the counter may choose it.
//! - It is this counter's setting, kept in the device database: it survives a restart and a
//!   full state pull, and is never sent to the server.
//! - The Tauri commands `language` and `set_language` with `{ language }` (Language.test.tsx).
#![allow(non_snake_case)]

mod support;

use pharmica_pos::Error;
use support::*;

#[test]
fn test_LOC_1_language_kept_in_local_settings_per_counter() {
    let mut rig = Rig::ready();
    assert_eq!(rig.pos().language().expect("language"), "en");
    let requests = rig.server.request_count();

    // A cashier chooses Urdu; nothing goes to the server.
    rig.pos().set_language("ur").expect("Urdu");
    assert_eq!(rig.pos().language().unwrap(), "ur");
    assert_eq!(rig.server.request_count(), requests);

    // Anything else is refused and changes nothing.
    for bad in ["fr", "UR", "", "urdu"] {
        match rig.pos().set_language(bad) {
            Err(Error::Invalid(_)) => {}
            other => panic!("{bad:?}: expected Error::Invalid, got {other:?}"),
        }
        assert_eq!(rig.pos().language().unwrap(), "ur");
    }

    // Kept across a restart and a full pull.
    rig.reopen();
    assert_eq!(rig.pos().language().unwrap(), "ur");
    rig.server.with(|s| s.server_epoch = 2);
    rig.pos().sync().expect("full pull");
    assert_eq!(rig.pos().language().unwrap(), "ur");
    let sent: Vec<String> = rig
        .server
        .requests()
        .iter()
        .filter_map(|r| {
            r.body
                .as_ref()
                .map(|b| String::from_utf8_lossy(b).into_owned())
        })
        .collect();
    assert!(
        sent.iter().all(|b| !b.contains("\"language\"")),
        "the language is never sent"
    );

    // Another user at the same counter sees the counter's choice, and may change it back.
    rig.pos().lock().expect("lock");
    rig.pos()
        .unlock(MANAGER_USER_ID, MANAGER_PIN)
        .expect("the manager unlocks");
    assert_eq!(rig.pos().language().unwrap(), "ur");
    rig.pos().set_language("en").expect("English");
    rig.reopen();
    assert_eq!(rig.pos().language().unwrap(), "en");
}
