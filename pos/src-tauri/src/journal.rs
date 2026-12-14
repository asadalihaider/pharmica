//! The journal on a second drive or USB stick (SYN-2, Q-047, Q-077), and sealed boxes to the
//! tenant recovery key (also used for the database key backup, Q-048).
//!
//! One append-only file per business date, `journal-<business date>.pjl`. Each line is the
//! base64url of a libsodium sealed box, to the tenant `recovery_public_key`, of the JSON
//! `{doc_id, receipt_number, sha256, bytes, signature}` with the exact document bytes. The counter
//! can write the journal but not read it back; reading it is the restore (REC).

use std::fs::OpenOptions;
use std::io::Write;
use std::path::Path;

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use serde::Serialize;
use serde_json::json;
use sha2::{Digest, Sha256};

/// The journal's state: `ok`, `missing` (no folder set, or the folder is gone) or `failing`
/// (the last write failed), and since when, by the device clock (RFC 3339).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct JournalStatus {
    pub status: String,
    pub since: String,
    /// The journal folder is on the database's own volume, so it does not survive that disk
    /// failing (Q-140); false when no folder is set.
    pub same_volume: bool,
}

/// A libsodium sealed box of `plaintext` to a 32-byte X25519 public key.
pub(crate) fn seal(recovery_public_key: &[u8], plaintext: &[u8]) -> Result<Vec<u8>, String> {
    let key: [u8; 32] = recovery_public_key
        .try_into()
        .map_err(|_| "the recovery public key is not 32 bytes".to_string())?;
    crypto_box::PublicKey::from(key)
        .seal(&mut crypto_box::aead::OsRng, plaintext)
        .map_err(|_| "sealing failed".to_string())
}

/// One document as it goes into the journal.
pub(crate) struct Entry<'a> {
    pub doc_id: &'a str,
    pub receipt_number: &'a str,
    pub business_date: &'a str,
    pub bytes: &'a [u8],
    pub signature: &'a [u8],
}

/// Where a journal write ended.
pub(crate) enum Outcome {
    Written,
    /// The folder is not there (the stick was pulled out).
    Missing,
    Failed,
}

/// Appends the entry to the business date's file in `folder` and syncs it to disk.
pub(crate) fn append(folder: &Path, recovery_public_key: &[u8], entry: &Entry<'_>) -> Outcome {
    if !folder.is_dir() {
        return Outcome::Missing;
    }
    let plain = json!({
        "doc_id": entry.doc_id,
        "receipt_number": entry.receipt_number,
        "sha256": hex(&Sha256::digest(entry.bytes)),
        "bytes": URL_SAFE_NO_PAD.encode(entry.bytes),
        "signature": URL_SAFE_NO_PAD.encode(entry.signature),
    });
    let Ok(plain) = serde_json::to_vec(&plain) else {
        return Outcome::Failed;
    };
    let Ok(sealed) = seal(recovery_public_key, &plain) else {
        return Outcome::Failed;
    };
    let mut line = URL_SAFE_NO_PAD.encode(sealed);
    line.push('\n');

    let file = folder.join(format!("journal-{}.pjl", entry.business_date));
    let written = OpenOptions::new()
        .create(true)
        .append(true)
        .open(file)
        .and_then(|mut f| {
            f.write_all(line.as_bytes())?;
            f.sync_all()
        });
    match written {
        Ok(()) => Outcome::Written,
        Err(_) => Outcome::Failed,
    }
}

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}
