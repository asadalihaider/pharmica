//! Test doubles and helpers for the shell's slice-4 tests (SYN-2, SYN-3, SYN-5).
//!
//! The shell under test is used only through this surface (build-log.md, slice 4 plan):
//!
//! - `pharmica_pos::keystore::KeyStore`: secure storage (Windows Credential Manager through
//!   `keyring` in the app). `get(name) -> Result<Option<Vec<u8>>, String>`,
//!   `set(name, secret) -> Result<(), String>`. Here: `MemoryKeyStore`.
//! - `pharmica_pos::printer::Printer`: `print(escpos_bytes) -> Result<(), String>`.
//!   Here: `RecordingPrinter`.
//! - `pharmica_pos::transport::{Transport, HttpRequest, HttpResponse}`: HTTP to the sync API.
//!   `send(HttpRequest) -> Result<HttpResponse, String>`; `path` is relative to `/api/v1`
//!   (for example `/sync/state`), `query` holds query parameters, `bearer` the device token.
//!   An `Err` means the server could not be reached. Here: `FakeServer`, which answers like
//!   sync-api.yaml.
//! - `pharmica_pos::db::{LocalDb, HeldDocument}`: the encrypted SQLite database (SQLCipher,
//!   raw 32-byte key from the key store). `LocalDb::open(path, &dyn KeyStore)`,
//!   `synchronous()` (the connection's `PRAGMA synchronous`), `held_documents()`.
//! - `pharmica_pos::{Pos, Identity, SaleInput, SaleLineInput, CompletedSale, Error}`: the shell.
//!   `Pos::open(db_path, Box<dyn KeyStore>, Box<dyn Printer>, Box<dyn Transport>)`,
//!   `register(code)`, `identity()`, `complete_sale(&SaleInput)`, `sync()`,
//!   `purge_acknowledged(now: SystemTime)`, `held_documents()` (ordered by install epoch, then
//!   device sequence), `stock(product_id)` (saleable base units).
//!   `complete_sale` never calls the transport; `sync` does.
//!
//! Slice 6 (ACC-1, ACC-4, SYN-6; build-log.md slice 6 plan; Q-063, Q-064, Q-066) adds:
//!
//! - `SaleInput` derives `Default` and gains `tenders: Vec<TenderInput>` (empty: the whole
//!   total in cash, none for a zero total, as in slice 4), `customer: Option<CustomerInput>` and
//!   `cash_rounding_paisa: i64` (as entered; `total_paisa` = sum of lines + rounding).
//! - `TenderInput { method: String, amount_paisa: i64, reference: Option<String> }`, method one
//!   of cash, card, jazzcash, easypaisa, raast, udhaar.
//! - `CustomerInput::Existing { customer_id: i64 }` and
//!   `CustomerInput::New { client_uuid: String, name: String, phone: String }`.
//! - `PayoutInput { cashier_user_id: i64, amount_paisa: i64, reason: String, note: Option<String> }`
//!   and `Pos::record_payout(&PayoutInput) -> Result<CompletedPayout, Error>`, with
//!   `CompletedPayout { doc_id, receipt_number, device_sequence, shift_id }`.
//! - `Pos::open_shift(opening_float_paisa: i64) -> Result<Shift, Error>`,
//!   `Pos::current_shift() -> Result<Option<Shift>, Error>`, with
//!   `Shift { shift_id: String, opened_at: String, opening_float_paisa: i64 }`.
//! - `Pos::close_shift(cashier_user_id: i64, counted_cash_paisa: i64) -> Result<ShiftClosing, Error>`,
//!   with `ShiftClosing { doc_id, shift_id, device_sequence, opening_float_paisa,
//!   expected_cash_paisa, counted_cash_paisa, variance_paisa, tender_totals: Vec<TenderTotal>,
//!   sale_count, payout_total_paisa, refund_total_paisa }` and
//!   `TenderTotal { method: String, amount_paisa: i64 }`.
//! - Refusals (udhaar without a customer or beyond the cached credit limit, a non-cash tender
//!   without a reference, a pay-out of 0) are `Error::Invalid` and save nothing.
//!
//! Slice 6b (customer selection; SYN-1, ACC-1; build-log.md slice 6b plan; Q-073, Q-074, Q-075)
//! adds:
//!
//! - `pharmica_pos::CustomerSummary { customer: CustomerInput, name: String,
//!   phone: Option<String>, limit_paisa: i64, balance_paisa: i64, credit_remaining_paisa: i64 }`
//!   (deriving at least `Clone`, `Debug`, `PartialEq`), exported from the crate root. `customer` is the reference to put in a sale:
//!   `CustomerInput::Existing { customer_id }` for a synced customer (or a customer created on
//!   this device once linked), `CustomerInput::New { client_uuid, name, phone }` for a customer
//!   created on this device and not yet linked. `limit_paisa` and `balance_paisa` are the cached
//!   values from `/sync/state` (0 and 0 for an unlinked offline customer);
//!   `credit_remaining_paisa` is limit - cached balance - this device's own udhaar not yet
//!   reflected in the cached balance (the figure slice 6 refuses udhaar by), 0 for an unlinked
//!   offline customer.
//! - `Pos::search_customers(&self, query: &str) -> Result<Vec<CustomerSummary>, Error>`:
//!   case-insensitive match on name or phone over the synced customers and this device's
//!   unlinked offline customers; a linked customer appears once, as `Existing`. Order is not
//!   specified (tests sort).
//! - `Pos::create_customer(&mut self, name: &str, phone: &str) -> Result<CustomerSummary, Error>`:
//!   makes a lowercase `client_uuid`, stores the customer locally (limit 0) and returns its
//!   summary with `CustomerInput::New`. Works offline and never calls the transport. An empty
//!   name or phone is `Error::Invalid` and stores nothing.
//! - `/sync/state` `credit_limits` items carry `name`, `phone` (nullable) and `client_uuid`
//!   (nullable). An item whose `client_uuid` is one this device created links that customer to
//!   `customer_id`; from then on a sale given `CustomerInput::New` with that `client_uuid` is
//!   sent as `{ "kind": "existing", "customer_id": ... }` and checked against the server limit.
//!
//! Slice 7 (offline hardening; SYN-2 journal and key backup, SYN-4, SYN-7, SYN-8, SYN-9 local part;
//! build-log.md slice 7 plan; Q-047, Q-048, Q-077 to Q-082) adds, all exported from the crate root
//! unless a module is named:
//!
//! - Injectable time. `pharmica_pos::Clock` (`Send + Sync`): `wall(&self) -> SystemTime` (the PC
//!   clock, which may be wrong) and `monotonic(&self) -> Duration` (since an arbitrary start; it
//!   starts again from an unknown base whenever the shell is opened, so the shell never compares
//!   monotonic readings across an open). `pharmica_pos::SystemClock` is the real one. Here:
//!   `FakeClock`, which also gives the fake server its time.
//! - Injectable volumes, for "a folder on the same volume as the database is refused" (Q-077).
//!   `pharmica_pos::Volumes` (`Send + Sync`): `volume_of(&self, path: &Path) -> Result<String, String>`,
//!   an identifier of the volume (drive) holding `path`; `pharmica_pos::SystemVolumes` is the real
//!   one. Here: `FakeVolumes`.
//! - `Pos::open_with(db_path, Box<dyn KeyStore>, Box<dyn Printer>, Box<dyn Transport>,
//!   Box<dyn Clock>, Box<dyn Volumes>)`; `Pos::open` is `open_with` with `SystemClock` and
//!   `SystemVolumes`. Every "now" of the shell (documents, shifts, lease, clock check, lock, PIN
//!   back-off, journal status) comes from the clock it was opened with.
//! - `Pos::tick(&mut self) -> Result<(), Error>`: the app calls it at least once a minute. It saves
//!   the "device time used" checkpoint (Q-078) and lets the inactivity lock take effect.
//! - New `Error` variants: `LeaseLapsed` (a new sale or pay-out after the lease lapsed),
//!   `Locked` (a sale while the POS is locked), `ClockConfirmationNeeded { device_time: String }`
//!   (`open_shift` while the clock looks wrong).
//! - Journal (SYN-2, Q-077): `Pos::set_journal_folder(&mut self, folder: &Path) -> Result<(), Error>`
//!   (a folder on the database's volume, by `Volumes`, is accepted since Q-140);
//!   `Pos::journal_status(&self) -> Result<JournalStatus, Error>` with
//!   `JournalStatus { status: String /* ok, missing or failing */, since: String /* RFC 3339, device clock */,
//!   same_volume: bool /* journal folder on the database's volume, Q-140 */ }`.
//!   No folder set is `missing`. Each sale is appended, after the SQLite commit and before
//!   printing, to `<folder>/journal-<business date>.pjl`, one line per entry: base64url (base64 is
//!   accepted by these tests) of a libsodium sealed box, to the tenant `recovery_public_key`, of
//!   the JSON `{doc_id, receipt_number, sha256, bytes, signature}` (sha256 hex of the exact
//!   document bytes, bytes and signature base64url, as in the sync API). A journal failure never
//!   blocks or fails a sale. Every POST /sync/documents carries `journal_status` and
//!   `journal_status_since`.
//! - Key backup (SYN-2, Q-048): `sync()` uploads the database key sealed to
//!   `recovery_public_key` with POST /devices/key-backup (device token, body `{"sealed_key": …}`)
//!   until it gets 200, once per install epoch, surviving restarts. `register()` itself makes
//!   only the registration request (slice 4 checks that).
//! - Lease (SYN-4, Q-078): `Pos::lease(&self) -> Result<Option<Lease>, Error>`, with
//!   `Lease { tenant_id: i64, device_id: i64, install_epoch: i64, issued_at: String, expires_at: String }`
//!   as read from the verified bytes; `Pos::lease_lapsed(&self) -> Result<bool, Error>`. The
//!   lease is checked at `close_shift` against the last server time plus monotonic time (after an
//!   open, from the later of the saved checkpoint and the last server time); once lapsed,
//!   `complete_sale` and `record_payout` return `Error::LeaseLapsed` (saving and printing nothing)
//!   until a sync brings a lease that has not expired. Closing and syncing always work.
//! - Cashiers and the lock (SYN-7, Q-079, Q-085, Q-088): `Pos::cashiers(&self) -> Result<Vec<Cashier>, Error>`
//!   with `Cashier { user_id: i64, name: String, .. }` (the role is stored but not read by the tests) (order not specified; tests sort), from
//!   `/sync/state` `cashiers` (a full pull replaces them). `Pos::touch(&mut self) -> Result<(), Error>`
//!   records input; after 5 minutes on the monotonic clock without input the POS is locked
//!   (`Pos::is_locked(&mut self) -> Result<bool, Error>`), and input does not unlock it; while
//!   locked `complete_sale` returns `Error::Locked`. `Pos::unlock(&mut self, user_id: i64, pin: &str)
//!   -> Result<(), Error>` checks the PIN offline against that cashier's Argon2id hash. After 5
//!   wrong PINs every attempt is refused for 1 minute, and each further wrong PIN doubles the wait;
//!   a refused attempt is not counted, and an unlock resets the count. The shell opens locked,
//!   and the wrong-PIN count and the end of the wait are kept in the device database, measured
//!   in device time like the lease, so a restart or a clock turned back or forward does not
//!   shorten the wait (Q-085). `Rig::reopen`, `Rig::restart`, `Rig::ready` and `Rig::ready_at`
//!   unlock as CASHIER_USER_ID when the shell knows that cashier; `Rig::reopen_locked` does not.
//! - Journal folder by role (Q-088): `set_journal_folder` works only while the POS was last
//!   unlocked by an owner or manager (`/sync/state` `cashiers` `role`); otherwise it returns an
//!   error (a new `Error::Forbidden` is suggested; the tests only require an `Err`) and changes
//!   nothing. CASHIER_USER_ID is a cashier; MANAGER_USER_ID is a manager (`Rig::unlock_as`).
//! - `/sync/state` also carries `lease_public_key` (Q-086): a device that has none stored (one
//!   registered before slice 7) takes it from state and from then on verifies and stores leases.
//! - Clock check (SYN-8, Q-081): `Pos::check_clock(&self) -> Result<ClockCheck, Error>` with
//!   `ClockCheck { looks_wrong: bool, device_time: String, device_date: String }` (local, by the
//!   UTC offset). `open_shift(float)` returns `Error::ClockConfirmationNeeded` and opens nothing
//!   when the clock looks wrong; `Pos::open_shift_confirmed(&mut self, opening_float_paisa: i64,
//!   confirmed_date: &str) -> Result<Shift, Error>` opens it with the confirmed date as the
//!   business date (and on the receipts). Selling never needs a confirmation: a sale with no
//!   open shift still opens one. `close_shift` saves `shift_close` schema_version 2 with
//!   `closed_at` and `clock_confirmation`.
//! - Safe updates (SYN-9, Q-082): opening a database of an older schema version first copies the
//!   file (somewhere under the database's directory) and keeps that copy;
//!   `pharmica_pos::db::LocalDb::rollback(db_path: &Path) -> Result<(), Error>` puts the copy back
//!   (shell closed). `Pos::ready_for_update(&self) -> Result<(), Error>` refuses while a shift is open.
//!
//! The fake server now sends `recovery_public_key` and `lease_public_key` on registration, a
//! `lease` on every documents and state response (signed with `lease_signing_key()`, issued at
//! the server's time), `recovery_public_key` and `lease_public_key` on state (the latter unless
//! `state_lease_key` is false), `cashiers` with `role` in state changes, and answers
//! POST /devices/key-backup.

#![allow(dead_code)]

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use base64::engine::general_purpose::{STANDARD, STANDARD_NO_PAD, URL_SAFE, URL_SAFE_NO_PAD};
use base64::Engine;
use ed25519_dalek::{Signer, SigningKey};
use pharmica_pos::keystore::KeyStore;
use pharmica_pos::printer::Printer;
use pharmica_pos::transport::{HttpRequest, HttpResponse, Transport};
use pharmica_pos::{Clock, CustomerInput, Pos, SaleInput, SaleLineInput, TenderInput, Volumes};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};

pub const PRODUCT_ID: i64 = 11;
pub const PACK_ID: i64 = 21;
pub const DEVICE_ID: i64 = 7;
pub const CASHIER_USER_ID: i64 = 5;
pub const TENANT_ID: i64 = 1;

/// 2026-12-10T04:00:00Z, 09:00 in Karachi: the start time of the slice-7 clock rigs.
pub const T0_UNIX: u64 = 1_796_875_200;
/// Asia/Karachi, UTC+5, for the clock rigs.
pub const KARACHI_MINUTES: i32 = 300;

/// The PIN of CASHIER_USER_ID and its Argon2id hash as PHP's password_hash makes it (low cost).
pub const PIN: &str = "2468";
pub const PIN_HASH: &str =
    "$argon2id$v=19$m=1024,t=1,p=1$AFldqmTqd8UbY2rUhFug5g$/qa4wvPrMPpdAHeLwIxqavIbFi1/lRGELChmmsfGrms";
/// A second cashier, with a PIN that starts with 0.
pub const OTHER_CASHIER_ID: i64 = 6;
pub const OTHER_PIN: &str = "0421";
pub const OTHER_PIN_HASH: &str =
    "$argon2id$v=19$m=1024,t=1,p=1$swAV9iC34mSJ37rgKRavLA$WHXrERpWrpEjyD+3Hnh61mc8PeJRQUU4skh+bRxGwWk";
/// The manager in the default cashiers, with PIN "1357" (PIN_1357_HASH).
pub const MANAGER_USER_ID: i64 = 8;
/// The approval_id the fake server's POST /approvals answers with by default (slice 12).
pub const APPROVAL_ID: &str = "0192f3a1-7b2c-7d3e-8f40-123456789abc";
pub const MANAGER_PIN: &str = "1357";
/// Another hash, of "1357".
pub const PIN_1357_HASH: &str =
    "$argon2id$v=19$m=1024,t=1,p=1$U2uySJ6waerpe8jbJCDTLQ$8KI4Mkz8gj4dCBcpF6hHeKgJevsMF3kfIg6xL4nKc14";

pub fn t0() -> SystemTime {
    UNIX_EPOCH + Duration::from_secs(T0_UNIX)
}

pub const MINUTE: Duration = Duration::from_secs(60);
pub const HOUR: Duration = Duration::from_secs(3600);
pub const DAY: Duration = Duration::from_secs(86_400);

/// The tenant recovery key pair the fake server hands out (X25519; SYN-2, Q-047).
pub fn recovery_secret() -> crypto_box::SecretKey {
    crypto_box::SecretKey::from([0x5a; 32])
}

pub fn recovery_public_key() -> [u8; 32] {
    recovery_secret().public_key().to_bytes()
}

/// Opens a sealed box to the recovery public key; None if it does not open.
pub fn unseal(sealed: &[u8]) -> Option<Vec<u8>> {
    recovery_secret().unseal(sealed).ok()
}

/// The server's lease signing key (Ed25519; SYN-4, Q-078).
pub fn lease_signing_key() -> SigningKey {
    SigningKey::from_bytes(&[0x4c; 32])
}

/// base64 in any of its usual forms (url-safe or standard, padded or not).
pub fn decode_b64_any(text: &str) -> Vec<u8> {
    let text = text.trim();
    URL_SAFE_NO_PAD
        .decode(text)
        .or_else(|_| URL_SAFE.decode(text))
        .or_else(|_| STANDARD_NO_PAD.decode(text))
        .or_else(|_| STANDARD.decode(text))
        .unwrap_or_else(|e| panic!("not base64 ({e}): {text}"))
}

pub fn b64url(bytes: &[u8]) -> String {
    URL_SAFE_NO_PAD.encode(bytes)
}

pub fn unb64url(text: &str) -> Vec<u8> {
    URL_SAFE_NO_PAD
        .decode(text)
        .expect("valid base64url without padding")
}

pub fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}

/// RFC 3339 UTC time, for server_time and received_at.
pub fn rfc3339(at: SystemTime) -> String {
    let secs = at.duration_since(UNIX_EPOCH).unwrap().as_secs() as i64;
    let (days, rem) = (secs.div_euclid(86_400), secs.rem_euclid(86_400));
    // Civil date from days since 1970-01-01 (Howard Hinnant's algorithm).
    let z = days + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z - era * 146_097;
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = doy - (153 * mp + 2) / 5 + 1;
    let m = if mp < 10 { mp + 3 } else { mp - 9 };
    let y = yoe + era * 400 + i64::from(m <= 2);
    format!(
        "{y:04}-{m:02}-{d:02}T{:02}:{:02}:{:02}Z",
        rem / 3600,
        (rem % 3600) / 60,
        rem % 60
    )
}

/// A fresh directory under the system temp directory, removed on drop.
pub struct TempDir(pub PathBuf);

impl TempDir {
    pub fn new() -> Self {
        let dir = std::env::temp_dir().join(format!("pharmica-pos-test-{}", uuid::Uuid::new_v4()));
        std::fs::create_dir_all(&dir).unwrap();
        TempDir(dir)
    }

    /// Every byte of every file in the directory, to check what is on disk.
    pub fn all_bytes(&self) -> Vec<u8> {
        let mut all = Vec::new();
        for entry in std::fs::read_dir(&self.0).unwrap() {
            let path = entry.unwrap().path();
            if path.is_file() {
                all.extend(std::fs::read(path).unwrap());
            }
        }
        all
    }
}

impl Drop for TempDir {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.0);
    }
}

pub fn contains(haystack: &[u8], needle: &[u8]) -> bool {
    !needle.is_empty() && haystack.windows(needle.len()).any(|w| w == needle)
}

// ---------------------------------------------------------------- key store

/// In-memory secure storage; clones share the same entries. Counts reads and writes by name.
#[derive(Clone, Default)]
pub struct MemoryKeyStore {
    pub entries: Arc<Mutex<BTreeMap<String, Vec<u8>>>>,
    pub writes: Arc<Mutex<Vec<String>>>,
    pub reads: Arc<Mutex<Vec<String>>>,
}

impl MemoryKeyStore {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn snapshot(&self) -> BTreeMap<String, Vec<u8>> {
        self.entries.lock().unwrap().clone()
    }

    pub fn write_count(&self) -> usize {
        self.writes.lock().unwrap().len()
    }

    /// How many times `name` was read since the last `forget_reads`.
    pub fn read_count(&self, name: &str) -> usize {
        self.reads
            .lock()
            .unwrap()
            .iter()
            .filter(|n| *n == name)
            .count()
    }

    pub fn forget_reads(&self) {
        self.reads.lock().unwrap().clear();
    }
}

impl KeyStore for MemoryKeyStore {
    fn get(&self, name: &str) -> Result<Option<Vec<u8>>, String> {
        self.reads.lock().unwrap().push(name.to_string());
        Ok(self.entries.lock().unwrap().get(name).cloned())
    }

    fn set(&self, name: &str, secret: &[u8]) -> Result<(), String> {
        self.writes.lock().unwrap().push(name.to_string());
        self.entries
            .lock()
            .unwrap()
            .insert(name.to_string(), secret.to_vec());
        Ok(())
    }
}

// ---------------------------------------------------------------- printer

type PrintHook = Box<dyn FnMut(&[u8]) + Send>;

/// Records every receipt; can fail on demand and run a hook at the moment of printing.
#[derive(Clone, Default)]
pub struct RecordingPrinter {
    pub prints: Arc<Mutex<Vec<Vec<u8>>>>,
    pub failure: Arc<Mutex<Option<String>>>,
    pub hook: Arc<Mutex<Option<PrintHook>>>,
}

impl RecordingPrinter {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn fail_with(&self, reason: Option<&str>) {
        *self.failure.lock().unwrap() = reason.map(str::to_string);
    }

    pub fn on_print(&self, hook: impl FnMut(&[u8]) + Send + 'static) {
        *self.hook.lock().unwrap() = Some(Box::new(hook));
    }

    pub fn printed(&self) -> Vec<Vec<u8>> {
        self.prints.lock().unwrap().clone()
    }
}

impl Printer for RecordingPrinter {
    fn print(&self, escpos: &[u8]) -> Result<(), String> {
        if let Some(hook) = self.hook.lock().unwrap().as_mut() {
            hook(escpos);
        }
        if let Some(reason) = self.failure.lock().unwrap().clone() {
            return Err(reason);
        }
        self.prints.lock().unwrap().push(escpos.to_vec());
        Ok(())
    }
}

// ---------------------------------------------------------------- fake sync server

#[derive(Clone, Debug, PartialEq)]
pub enum DocumentsReply {
    /// Store and acknowledge (duplicate for a doc_id already stored), as the inbox does.
    Ack,
    /// The whole request fails with this HTTP status.
    HttpStatus(u16),
    /// Every document gets this per-document status and no ack.
    Status(&'static str),
}

pub struct FakeState {
    pub online: bool,
    pub server_epoch: i64,
    pub register_reply: Value,
    pub documents_reply: DocumentsReply,
    /// doc_id -> (exact bytes, ack) for stored documents.
    pub inbox: BTreeMap<String, (Vec<u8>, Value)>,
    pub changes: Value,
    pub posted_through: Value,
    pub cursor_counter: u64,
    pub requests: Vec<HttpRequest>,
    /// The server's time; the real time when None.
    pub clock: Option<FakeClock>,
    /// The lease sent with every documents and state response.
    pub lease: LeaseReply,
    /// Status POST /devices/key-backup answers with.
    pub key_backup_status: u16,
    /// Whether /sync/state carries `lease_public_key` (Q-086).
    pub state_lease_key: bool,
    /// The store's bill discount limit sent as `max_discount_percent` on every /sync/state
    /// response (whole percent, 0 to 100; PRM-2, Q-127); not sent when None.
    pub max_discount_percent: Option<i64>,
    /// The store's name sent as `store_name` on every /sync/state response (Q-146); not sent
    /// when None.
    pub store_name: Option<String>,
    /// Status POST /users/profile answers with (slice 10, PRM-1, Q-131): 200 echoes the request
    /// as `{cashier: CashierItem}` (role "cashier", pin_hash PIN_HASH); any other status answers
    /// `{error: profile_error}` (403 `wrong_pin`, 422 `photo_too_large` and so on).
    pub profile_status: u16,
    pub profile_error: String,
    /// The store's offline refund cap sent as `offline_refund_cap_paisa` on every /sync/state
    /// response (RET-1, Q-162); not sent when None.
    pub offline_refund_cap_paisa: Option<i64>,
    /// The store's return window sent as `return_window_days` (RET-1, Q-163); not sent when None.
    pub return_window_days: Option<i64>,
    /// The branch code sent as `branch_code` (SYN-3, Q-164); not sent when None.
    pub branch_code: Option<String>,
    /// Status POST /approvals answers with (slice 12, PRM-2, Q-162): 201 answers
    /// `{approval_id: approval_id, approver_user_id}` with the request's approver; any other
    /// status answers `{error: approval_error}` (403 `wrong_pin` or `not_permitted`, 429).
    pub approval_status: u16,
    pub approval_error: String,
    pub approval_id: String,
    /// The store's sell-through switch sent as `sell_through` on every /sync/state response
    /// (STK-5, Q-194); not sent when None.
    pub sell_through: Option<bool>,
    /// The store's expiry margin sent as `expiry_margin_days` on every /sync/state response
    /// (SAF-1, Q-200); not sent when None.
    pub expiry_margin_days: Option<i64>,
    /// The recalled numbers sent as `recalls` on every /sync/state response (SAF-1, RX-5, Q-223);
    /// not sent when None.
    pub recalls: Option<Value>,
    /// Sent as `store_unpaid` on every /sync/state and /sync/documents response (PRM-6, Q-219);
    /// not sent when None.
    pub store_unpaid: Option<bool>,
}

/// What the fake server puts in `lease` (sync-api.yaml Lease).
#[derive(Clone, Debug, PartialEq)]
pub enum LeaseReply {
    /// Issued now, expiring after this many seconds (negative: already expired), signed with
    /// `lease_signing_key()`.
    Valid { ttl_secs: i64 },
    /// Expiring after `ttl_secs`, but signed by another key.
    BadSignature { ttl_secs: i64 },
    /// Signed, then one byte of the lease changed.
    Tampered { ttl_secs: i64 },
}

/// The exact lease bytes the fake server signs.
pub fn lease_bytes(
    device_id: i64,
    install_epoch: i64,
    issued: SystemTime,
    ttl_secs: i64,
) -> Vec<u8> {
    let expires = if ttl_secs >= 0 {
        issued + Duration::from_secs(ttl_secs as u64)
    } else {
        issued - Duration::from_secs(ttl_secs.unsigned_abs())
    };
    format!(
        "{{\"tenant_id\":{TENANT_ID},\"device_id\":{device_id},\"install_epoch\":{install_epoch},\"issued_at\":\"{}\",\"expires_at\":\"{}\"}}",
        rfc3339(issued),
        rfc3339(expires)
    )
    .into_bytes()
}

/// Answers like sync-api.yaml; clones share state, so a test keeps a handle after
/// giving the shell its transport.
#[derive(Clone)]
pub struct FakeServer(pub Arc<Mutex<FakeState>>);

impl FakeServer {
    pub fn new() -> Self {
        FakeServer(Arc::new(Mutex::new(FakeState {
            online: true,
            server_epoch: 1,
            register_reply: json!({
                "device_id": DEVICE_ID,
                "branch_code": "B2",
                "device_code": "W3",
                "install_epoch": 2,
                "device_token": "1.Zm9yLXRlc3RzLW9ubHktbm90LWEtcmVhbC10b2tlbi0xMjM0NTY3OA",
                "recovery_public_key": b64url(&recovery_public_key()),
                "lease_public_key": b64url(&lease_signing_key().verifying_key().to_bytes())
            }),
            documents_reply: DocumentsReply::Ack,
            inbox: BTreeMap::new(),
            changes: catalog_changes(100),
            posted_through: json!([]),
            cursor_counter: 0,
            requests: Vec::new(),
            clock: None,
            lease: LeaseReply::Valid {
                ttl_secs: 14 * 86_400,
            },
            key_backup_status: 200,
            state_lease_key: true,
            max_discount_percent: None,
            sell_through: None,
            expiry_margin_days: None,
            recalls: None,
            store_unpaid: None,
            store_name: None,
            profile_status: 200,
            profile_error: "wrong_pin".to_string(),
            offline_refund_cap_paisa: None,
            return_window_days: None,
            branch_code: None,
            approval_status: 201,
            approval_error: "wrong_pin".to_string(),
            approval_id: APPROVAL_ID.to_string(),
        })))
    }

    pub fn with<R>(&self, f: impl FnOnce(&mut FakeState) -> R) -> R {
        f(&mut self.0.lock().unwrap())
    }

    pub fn requests(&self) -> Vec<HttpRequest> {
        self.with(|s| s.requests.clone())
    }

    pub fn request_count(&self) -> usize {
        self.with(|s| s.requests.len())
    }

    /// The server's time.
    pub fn now(state: &FakeState) -> SystemTime {
        state
            .clock
            .as_ref()
            .map_or_else(SystemTime::now, FakeClock::now)
    }

    fn meta(state: &FakeState) -> Value {
        json!({ "server_epoch": state.server_epoch, "server_time": rfc3339(Self::now(state)) })
    }

    /// A lease for the registered device and epoch, as `state.lease` says.
    pub fn lease_json(state: &FakeState) -> Value {
        let device_id = state.register_reply["device_id"].as_i64().unwrap();
        let epoch = state.register_reply["install_epoch"].as_i64().unwrap();
        let (ttl, signer, tamper) = match state.lease {
            LeaseReply::Valid { ttl_secs } => (ttl_secs, lease_signing_key(), false),
            LeaseReply::BadSignature { ttl_secs } => {
                (ttl_secs, SigningKey::from_bytes(&[0x13; 32]), false)
            }
            LeaseReply::Tampered { ttl_secs } => (ttl_secs, lease_signing_key(), true),
        };
        let mut bytes = lease_bytes(device_id, epoch, Self::now(state), ttl);
        let signature = signer.sign(&bytes).to_bytes();
        if tamper {
            // "install_epoch":2 becomes "install_epoch":3 and so on: same length, other bytes.
            let at = bytes
                .windows(15)
                .position(|w| w == b"install_epoch\":")
                .unwrap()
                + 15;
            bytes[at] = if bytes[at] == b'9' {
                b'8'
            } else {
                bytes[at] + 1
            };
        }
        json!({ "bytes": b64url(&bytes), "signature": b64url(&signature) })
    }

    fn reply(status: u16, mut body: Value, state: &FakeState) -> HttpResponse {
        let meta = Self::meta(state);
        for (k, v) in meta.as_object().unwrap() {
            body[k] = v.clone();
        }
        HttpResponse {
            status,
            body: serde_json::to_vec(&body).unwrap(),
        }
    }
}

impl Transport for FakeServer {
    fn send(&self, request: HttpRequest) -> Result<HttpResponse, String> {
        let mut state = self.0.lock().unwrap();
        state.requests.push(request.clone());
        if !state.online {
            return Err("offline".to_string());
        }

        if request.path.ends_with("/devices/register") {
            let reply = state.register_reply.clone();
            return Ok(Self::reply(200, reply, &state));
        }

        if request.path.ends_with("/sync/documents") {
            match state.documents_reply.clone() {
                DocumentsReply::HttpStatus(status) => {
                    return Ok(Self::reply(
                        status,
                        json!({ "error": "server_error" }),
                        &state,
                    ));
                }
                DocumentsReply::Status(status) => {
                    let batch: Value =
                        serde_json::from_slice(request.body.as_deref().unwrap()).unwrap();
                    let results: Vec<Value> = batch["documents"]
                        .as_array()
                        .unwrap()
                        .iter()
                        .map(|d| json!({ "doc_id": d["doc_id"], "status": status }))
                        .collect();
                    let lease = Self::lease_json(&state);
                    let mut body = json!({ "results": results, "lease": lease });
                    if let Some(unpaid) = state.store_unpaid {
                        body["store_unpaid"] = json!(unpaid);
                    }
                    return Ok(Self::reply(200, body, &state));
                }
                DocumentsReply::Ack => {
                    let batch: Value =
                        serde_json::from_slice(request.body.as_deref().unwrap()).unwrap();
                    let mut results = Vec::new();
                    for d in batch["documents"].as_array().unwrap() {
                        let doc_id = d["doc_id"].as_str().unwrap().to_string();
                        let bytes = unb64url(d["bytes"].as_str().unwrap());
                        if let Some((_, ack)) = state.inbox.get(&doc_id) {
                            results.push(
                                json!({ "doc_id": doc_id, "status": "duplicate", "ack": ack }),
                            );
                            continue;
                        }
                        let ack = json!({
                            "doc_id": doc_id,
                            "sha256": hex(&Sha256::digest(&bytes)),
                            "inbox_id": state.inbox.len() + 1,
                            "received_at": rfc3339(Self::now(&state)),
                            "server_epoch": state.server_epoch,
                        });
                        state.inbox.insert(doc_id.clone(), (bytes, ack.clone()));
                        results.push(
                            json!({ "doc_id": doc_id, "status": "acknowledged", "ack": ack }),
                        );
                    }
                    let lease = Self::lease_json(&state);
                    let mut body = json!({ "results": results, "lease": lease });
                    if let Some(unpaid) = state.store_unpaid {
                        body["store_unpaid"] = json!(unpaid);
                    }
                    return Ok(Self::reply(200, body, &state));
                }
            }
        }

        if request.path.ends_with("/devices/key-backup") {
            let status = state.key_backup_status;
            let body = if status == 200 {
                json!({})
            } else {
                json!({ "error": "server_error" })
            };
            return Ok(Self::reply(status, body, &state));
        }

        if request.path.ends_with("/users/profile") {
            let status = state.profile_status;
            if status != 200 {
                let error = state.profile_error.clone();
                return Ok(Self::reply(status, json!({ "error": error }), &state));
            }
            let sent: Value = serde_json::from_slice(request.body.as_deref().unwrap_or(b"{}"))
                .unwrap_or(Value::Null);
            let cashier = json!({
                "user_id": sent["user_id"],
                "name": sent["name"],
                "role": "cashier",
                "pin_hash": PIN_HASH,
                "photo": sent["photo"],
            });
            return Ok(Self::reply(200, json!({ "cashier": cashier }), &state));
        }

        if request.path.ends_with("/approvals") {
            let status = state.approval_status;
            if status != 201 {
                let error = state.approval_error.clone();
                return Ok(Self::reply(status, json!({ "error": error }), &state));
            }
            let sent: Value = serde_json::from_slice(request.body.as_deref().unwrap_or(b"{}"))
                .unwrap_or(Value::Null);
            let reply = json!({
                "approval_id": state.approval_id,
                "approver_user_id": sent["approver_user_id"],
            });
            return Ok(Self::reply(201, reply, &state));
        }

        if request.path.ends_with("/sync/state") {
            state.cursor_counter += 1;
            let full = !request.query.iter().any(|(k, _)| k == "cursor");
            let mut body = json!({
                "cursor": format!("c{}", state.cursor_counter),
                "full": full,
                "changes": state.changes.clone(),
                "posted_through": state.posted_through.clone(),
                "recovery_public_key": b64url(&recovery_public_key()),
                "lease": Self::lease_json(&state),
            });
            if state.state_lease_key {
                body["lease_public_key"] =
                    json!(b64url(&lease_signing_key().verifying_key().to_bytes()));
            }
            if let Some(percent) = state.max_discount_percent {
                body["max_discount_percent"] = json!(percent);
            }
            if let Some(name) = &state.store_name {
                body["store_name"] = json!(name);
            }
            if let Some(days) = state.return_window_days {
                body["return_window_days"] = json!(days);
            }
            if let Some(code) = &state.branch_code {
                body["branch_code"] = json!(code);
            }
            if let Some(cap) = state.offline_refund_cap_paisa {
                body["offline_refund_cap_paisa"] = json!(cap);
            }
            if let Some(on) = state.sell_through {
                body["sell_through"] = json!(on);
            }
            if let Some(days) = state.expiry_margin_days {
                body["expiry_margin_days"] = json!(days);
            }
            if let Some(recalls) = &state.recalls {
                body["recalls"] = recalls.clone();
            }
            if let Some(unpaid) = state.store_unpaid {
                body["store_unpaid"] = json!(unpaid);
            }
            return Ok(Self::reply(200, body, &state));
        }

        Ok(Self::reply(404, json!({ "error": "not_found" }), &state))
    }
}

/// StateChanges with one product and pack (pack of 10 at Rs 10) and saleable stock.
pub fn catalog_changes(saleable: i64) -> Value {
    json!({
        "products": [{ "id": PRODUCT_ID, "name": "Panadol 500mg", "linked": true, "capture_level": "none", "controlled": false }],
        "packs": [{ "id": PACK_ID, "product_id": PRODUCT_ID, "gtin": "08901234567890", "pack_units": 10, "conversion_version": 1, "reference_mrp_paisa": 1000, "pack_name": null }],
        "pack_prices": [],
        "batches": [],
        "stock_snapshot": [{ "product_id": PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": saleable }],
        "credit_limits": [],
        "cashiers": default_cashiers(),
        "promo_codes": [],
        "bills": [],
        "deletions": []
    })
}

/// One sync-api.yaml CashierItem (Q-079, Q-088): role is owner, manager, qp or cashier; no
/// photo (slice 10, Q-131).
pub fn cashier_item(user_id: i64, name: &str, role: &str, pin_hash: &str) -> Value {
    json!({ "user_id": user_id, "name": name, "role": role, "pin_hash": pin_hash, "photo": null })
}

/// The cashiers the fake server sends by default: CASHIER_USER_ID (a cashier, PIN) and
/// MANAGER_USER_ID (a manager, MANAGER_PIN).
pub fn default_cashiers() -> Value {
    json!([
        cashier_item(CASHIER_USER_ID, "cashier@acme.example", "cashier", PIN_HASH),
        cashier_item(
            MANAGER_USER_ID,
            "manager@acme.example",
            "manager",
            PIN_1357_HASH
        )
    ])
}

/// Sets the cashiers the fake server returns from /sync/state.
pub fn serve_cashiers(server: &FakeServer, items: Vec<Value>) {
    server.with(|s| s.changes["cashiers"] = json!(items));
}

/// One sent document: (doc_id, exact bytes, signature).
pub type SentItem = (String, Vec<u8>, Vec<u8>);

/// Documents sent in each POST /sync/documents request.
pub fn sent_batches(requests: &[HttpRequest]) -> Vec<Vec<SentItem>> {
    requests
        .iter()
        .filter(|r| r.path.ends_with("/sync/documents"))
        .map(|r| {
            let batch: Value =
                serde_json::from_slice(r.body.as_deref().expect("documents body")).unwrap();
            batch["documents"]
                .as_array()
                .unwrap()
                .iter()
                .map(|d| {
                    (
                        d["doc_id"].as_str().unwrap().to_string(),
                        unb64url(d["bytes"].as_str().unwrap()),
                        unb64url(d["signature"].as_str().unwrap()),
                    )
                })
                .collect()
        })
        .collect()
}

pub fn state_requests(requests: &[HttpRequest]) -> Vec<HttpRequest> {
    requests
        .iter()
        .filter(|r| r.path.ends_with("/sync/state"))
        .cloned()
        .collect()
}

pub fn cursor_of(request: &HttpRequest) -> Option<String> {
    request
        .query
        .iter()
        .find(|(k, _)| k == "cursor")
        .map(|(_, v)| v.clone())
}

/// The Ed25519 public key the shell sent in its latest registration.
pub fn registered_public_key(server: &FakeServer) -> Vec<u8> {
    let request = server
        .requests()
        .into_iter()
        .rev()
        .find(|r| r.path.ends_with("/devices/register"))
        .expect("a registration request");
    let body: Value = serde_json::from_slice(request.body.as_deref().unwrap()).unwrap();
    unb64url(body["public_key"].as_str().unwrap())
}

// ---------------------------------------------------------------- raw database access

/// Opens the database file directly with a raw SQLCipher key, bypassing the shell.
pub fn raw_connection(path: &Path, key: &[u8]) -> rusqlite::Connection {
    let conn = rusqlite::Connection::open(path).unwrap();
    conn.execute_batch(&format!("PRAGMA key = \"x'{}'\";", hex(key)))
        .unwrap();
    conn
}

// ---------------------------------------------------------------- rig

/// A shell on a fresh database with test doubles; `db_key` is the database key the shell
/// put in the key store when it first opened (the only entry before registration).
pub struct Rig {
    pub dir: TempDir,
    pub db_path: PathBuf,
    pub keys: MemoryKeyStore,
    pub printer: RecordingPrinter,
    pub server: FakeServer,
    pub db_key: Vec<u8>,
    pub pos: Option<Pos>,
    /// Set for the slice-7 clock rigs (`fresh_at`, `ready_at`): the shell runs on it and on
    /// `volumes`, with the Karachi UTC offset.
    pub clock: Option<FakeClock>,
    pub volumes: FakeVolumes,
}

impl Rig {
    /// Opened, not registered.
    pub fn fresh() -> Self {
        let dir = TempDir::new();
        let db_path = dir.0.join("pos.db");
        let keys = MemoryKeyStore::new();
        let printer = RecordingPrinter::new();
        let server = FakeServer::new();
        let pos = Pos::open(
            &db_path,
            Box::new(keys.clone()),
            Box::new(printer.clone()),
            Box::new(server.clone()),
        )
        .expect("open the shell");
        let entries = keys.snapshot();
        assert_eq!(
            entries.len(),
            1,
            "after first open the key store holds only the database key"
        );
        let db_key = entries.values().next().unwrap().clone();
        Rig {
            dir,
            db_path,
            keys,
            printer,
            server,
            db_key,
            pos: Some(pos),
            clock: None,
            volumes: FakeVolumes::default(),
        }
    }

    /// Opened on `clock` and fake volumes (everything on volume "C:"), not registered; the
    /// fake server's time is the clock's true time.
    pub fn fresh_at(clock: FakeClock) -> Self {
        let dir = TempDir::new();
        let db_path = dir.0.join("pos.db");
        let keys = MemoryKeyStore::new();
        let printer = RecordingPrinter::new();
        let server = FakeServer::new();
        server.with(|s| s.clock = Some(clock.clone()));
        let volumes = FakeVolumes::default();
        let mut pos = Pos::open_with(
            &db_path,
            Box::new(keys.clone()),
            Box::new(printer.clone()),
            Box::new(server.clone()),
            Box::new(clock.clone()),
            Box::new(volumes.clone()),
        )
        .expect("open the shell");
        pos.set_utc_offset_minutes(KARACHI_MINUTES);
        let db_key = keys
            .get(pharmica_pos::db::DATABASE_KEY)
            .unwrap()
            .expect("the database key is in the key store");
        Rig {
            dir,
            db_path,
            keys,
            printer,
            server,
            db_key,
            pos: Some(pos),
            clock: Some(clock),
            volumes,
        }
    }

    /// `fresh_at`, registered (B2, W3, epoch 2) and synced once, so it holds a lease and the
    /// last server time.
    pub fn ready_at(clock: FakeClock) -> Self {
        let mut rig = Self::fresh_at(clock);
        rig.pos().register("ABCD2345").expect("register");
        rig.pos().sync().expect("first sync");
        rig.unlock_if_possible();
        rig
    }

    /// `ready_at` a fake clock at T0 (2026-12-10 09:00 in Karachi).
    pub fn at_t0() -> Self {
        Self::ready_at(FakeClock::at(t0()))
    }

    pub fn clock(&self) -> FakeClock {
        self.clock.clone().expect("a clock rig")
    }

    /// Moves true time, the PC clock and the monotonic clock forward together.
    pub fn advance(&self, by: Duration) {
        self.clock().advance(by);
    }

    /// A power cut or reboot: the monotonic clock starts again and the shell is reopened
    /// (and unlocked as `reopen` does).
    pub fn restart(&mut self) {
        self.clock().reboot();
        self.reopen();
    }

    /// `restart`, leaving the shell as it opens (locked, Q-085).
    pub fn restart_locked(&mut self) {
        self.clock().reboot();
        self.reopen_locked();
    }

    /// Unlocks as CASHIER_USER_ID if the shell is locked and knows that cashier; otherwise
    /// leaves it as it is (a shell that has not synced cashiers yet cannot be unlocked).
    pub fn unlock_if_possible(&mut self) {
        let pos = self.pos();
        if pos.is_locked().expect("lock state")
            && pos
                .cashiers()
                .expect("cashiers")
                .iter()
                .any(|c| c.user_id == CASHIER_USER_ID)
        {
            pos.unlock(CASHIER_USER_ID, PIN).expect("unlock");
        }
    }

    /// Locks the POS (by 6 idle minutes, if it is not locked) and unlocks it as `user_id`, so
    /// that user is the one using it (Q-088).
    pub fn unlock_as(&mut self, user_id: i64, pin: &str) {
        if !self.pos().is_locked().expect("lock state") {
            self.advance(Duration::from_secs(6 * 60));
            assert!(
                self.pos().is_locked().unwrap(),
                "locked after 6 idle minutes"
            );
        }
        self.pos().unlock(user_id, pin).expect("unlock");
        self.pos().touch().expect("touch");
    }

    /// Unlocks the POS with CASHIER_USER_ID's PIN if it is locked, and records input.
    pub fn wake(&mut self) {
        if self.pos().is_locked().expect("lock state") {
            self.pos().unlock(CASHIER_USER_ID, PIN).expect("unlock");
        }
        self.pos().touch().expect("touch");
    }

    /// A folder on another volume ("E:"), like a USB stick, created empty.
    pub fn plug_stick(&self) -> PathBuf {
        let stick = self.dir.0.join("stick");
        std::fs::create_dir_all(&stick).unwrap();
        self.volumes.mount(&stick, "E:");
        stick
    }

    /// Opened, registered (B2, W3, epoch 2 unless the reply is changed first) and synced once.
    pub fn ready() -> Self {
        let mut rig = Self::fresh();
        rig.pos().register("ABCD2345").expect("register");
        rig.pos().sync().expect("first sync");
        rig.unlock_if_possible();
        rig
    }

    pub fn pos(&mut self) -> &mut Pos {
        self.pos.as_mut().expect("shell open")
    }

    /// Closes and reopens the shell on the same database and key store, then unlocks it as
    /// CASHIER_USER_ID if it can (the shell opens locked, Q-085).
    pub fn reopen(&mut self) {
        self.reopen_locked();
        self.unlock_if_possible();
    }

    /// Closes and reopens the shell, leaving it as it opens.
    pub fn reopen_locked(&mut self) {
        self.pos = None;
        let pos = match &self.clock {
            None => Pos::open(
                &self.db_path,
                Box::new(self.keys.clone()),
                Box::new(self.printer.clone()),
                Box::new(self.server.clone()),
            ),
            Some(clock) => Pos::open_with(
                &self.db_path,
                Box::new(self.keys.clone()),
                Box::new(self.printer.clone()),
                Box::new(self.server.clone()),
                Box::new(clock.clone()),
                Box::new(self.volumes.clone()),
            )
            .map(|mut pos| {
                pos.set_utc_offset_minutes(KARACHI_MINUTES);
                pos
            }),
        };
        self.pos = Some(pos.expect("reopen the shell"));
    }

    pub fn sale_of(quantity: i64) -> SaleInput {
        SaleInput {
            cashier_user_id: CASHIER_USER_ID,
            lines: vec![SaleLineInput {
                pack_id: PACK_ID,
                quantity_base_units: quantity,
                batch: None,
                ..Default::default()
            }],
            // The one tap for lines that need an acknowledgement (RX-1, Q-234).
            medicines_checked: true,
            // No tenders: the whole total in cash, as in slice 4 (ACC-4 tenders are optional input).
            ..SaleInput::default()
        }
    }

    pub fn sell(&mut self, quantity: i64) -> pharmica_pos::CompletedSale {
        self.pos()
            .complete_sale(&Self::sale_of(quantity))
            .expect("complete the sale")
    }
}

// ---------------------------------------------------------------- slice 6: tenders, khata, shifts

pub fn tender(method: &str, amount_paisa: i64, reference: Option<&str>) -> TenderInput {
    TenderInput {
        method: method.to_string(),
        amount_paisa,
        reference: reference.map(str::to_string),
    }
}

/// A sale of `quantity` base units of the test pack (100 paisa a unit) with these tenders.
pub fn tendered_sale(
    quantity: i64,
    tenders: Vec<TenderInput>,
    customer: Option<CustomerInput>,
) -> SaleInput {
    SaleInput {
        tenders,
        customer,
        ..Rig::sale_of(quantity)
    }
}

/// The held document with this doc_id, decoded.
pub fn held_document(pos: &Pos, doc_id: &str) -> Value {
    let held = pos.held_documents().unwrap();
    let doc = held
        .iter()
        .find(|d| d.doc_id == doc_id)
        .unwrap_or_else(|| panic!("document {doc_id} is held"));
    serde_json::from_slice(&doc.bytes).expect("document bytes are JSON")
}

/// Every held document, decoded, in device order.
pub fn held_documents_json(pos: &Pos) -> Vec<Value> {
    pos.held_documents()
        .unwrap()
        .iter()
        .map(|d| serde_json::from_slice(&d.bytes).expect("document bytes are JSON"))
        .collect()
}

/// Sets the credit_limits the fake server returns from /sync/state (sync-api.yaml CreditLimitItem):
/// customers named "Customer <id>" with no phone, not created offline.
pub fn serve_credit_limits(server: &FakeServer, limits: &[(i64, i64, i64)]) {
    let items: Vec<Value> = limits
        .iter()
        .map(|(customer_id, limit_paisa, balance_paisa)| {
            credit_limit_item(
                *customer_id,
                &format!("Customer {customer_id}"),
                None,
                None,
                *limit_paisa,
                *balance_paisa,
            )
        })
        .collect();
    serve_customers(server, items);
}

/// One sync-api.yaml CreditLimitItem (Q-066, Q-074, Q-075).
pub fn credit_limit_item(
    customer_id: i64,
    name: &str,
    phone: Option<&str>,
    client_uuid: Option<&str>,
    limit_paisa: i64,
    balance_paisa: i64,
) -> Value {
    json!({
        "customer_id": customer_id,
        "name": name,
        "phone": phone,
        "client_uuid": client_uuid,
        "limit_paisa": limit_paisa,
        "balance_paisa": balance_paisa
    })
}

/// Sets the credit_limits items the fake server returns from /sync/state.
pub fn serve_customers(server: &FakeServer, items: Vec<Value>) {
    server.with(|s| s.changes["credit_limits"] = json!(items));
}

/// The clear-text doc_type of each item sent in POST /sync/documents, by doc_id.
pub fn sent_doc_types(requests: &[HttpRequest]) -> BTreeMap<String, String> {
    let mut types = BTreeMap::new();
    for r in requests
        .iter()
        .filter(|r| r.path.ends_with("/sync/documents"))
    {
        let batch: Value = serde_json::from_slice(r.body.as_deref().unwrap()).unwrap();
        for d in batch["documents"].as_array().unwrap() {
            types.insert(
                d["doc_id"].as_str().unwrap().to_string(),
                d["doc_type"].as_str().unwrap().to_string(),
            );
        }
    }
    types
}

// ---------------------------------------------------------------- slice 7: clocks, volumes, journal

pub struct ClockState {
    /// True time (the server's).
    pub now: SystemTime,
    /// The PC clock is true time plus this many seconds.
    pub skew_secs: i64,
    /// Monotonic time since the last (re)boot.
    pub mono: Duration,
}

/// A clock the test moves; clones share it.
#[derive(Clone)]
pub struct FakeClock(pub Arc<Mutex<ClockState>>);

impl FakeClock {
    pub fn at(now: SystemTime) -> Self {
        FakeClock(Arc::new(Mutex::new(ClockState {
            now,
            skew_secs: 0,
            mono: Duration::from_secs(1000),
        })))
    }

    pub fn now(&self) -> SystemTime {
        self.0.lock().unwrap().now
    }

    pub fn advance(&self, by: Duration) {
        let mut c = self.0.lock().unwrap();
        c.now += by;
        c.mono += by;
    }

    /// Sets the PC clock to true time plus `secs` (negative: behind).
    pub fn set_skew(&self, secs: i64) {
        self.0.lock().unwrap().skew_secs = secs;
    }

    pub fn reboot(&self) {
        self.0.lock().unwrap().mono = Duration::ZERO;
    }
}

impl Clock for FakeClock {
    fn wall(&self) -> SystemTime {
        let c = self.0.lock().unwrap();
        if c.skew_secs >= 0 {
            c.now + Duration::from_secs(c.skew_secs as u64)
        } else {
            c.now - Duration::from_secs(c.skew_secs.unsigned_abs())
        }
    }

    fn monotonic(&self) -> Duration {
        self.0.lock().unwrap().mono
    }
}

/// Volumes by folder: a path is on the volume of the longest mounted folder containing it, and
/// on "C:" otherwise (where the database is). Clones share the mounts.
#[derive(Clone, Default)]
pub struct FakeVolumes(pub Arc<Mutex<Vec<(PathBuf, String)>>>);

impl FakeVolumes {
    pub fn mount(&self, folder: &Path, volume: &str) {
        let mut mounts = self.0.lock().unwrap();
        mounts.push((folder.to_path_buf(), volume.to_string()));
        if let Ok(canonical) = folder.canonicalize() {
            mounts.push((canonical, volume.to_string()));
        }
    }
}

impl Volumes for FakeVolumes {
    fn volume_of(&self, path: &Path) -> Result<String, String> {
        let mut candidates = vec![path.to_path_buf()];
        if let Ok(canonical) = path.canonicalize() {
            candidates.push(canonical);
        }
        let mounts = self.0.lock().unwrap();
        let best = mounts
            .iter()
            .filter(|(folder, _)| candidates.iter().any(|c| c.starts_with(folder)))
            .max_by_key(|(folder, _)| folder.components().count());
        Ok(best.map_or_else(|| "C:".to_string(), |(_, v)| v.clone()))
    }
}

/// The journal file of a business date in a journal folder (Q-077).
pub fn journal_file(folder: &Path, business_date: &str) -> PathBuf {
    folder.join(format!("journal-{business_date}.pjl"))
}

/// The non-empty lines of a journal file; none if it does not exist.
pub fn journal_lines(folder: &Path, business_date: &str) -> Vec<String> {
    match std::fs::read_to_string(journal_file(folder, business_date)) {
        Ok(text) => text
            .lines()
            .map(|l| l.trim().to_string())
            .filter(|l| !l.is_empty())
            .collect(),
        Err(_) => Vec::new(),
    }
}

/// A journal line opened with the recovery secret, as JSON.
pub fn open_journal_line(line: &str) -> Value {
    let plain =
        unseal(&decode_b64_any(line)).expect("the journal entry opens with the recovery secret");
    serde_json::from_slice(&plain).expect("the journal entry is JSON")
}

/// The JSON body of every POST /sync/documents request.
pub fn document_batch_bodies(requests: &[HttpRequest]) -> Vec<Value> {
    requests
        .iter()
        .filter(|r| r.path.ends_with("/sync/documents"))
        .map(|r| serde_json::from_slice(r.body.as_deref().expect("documents body")).unwrap())
        .collect()
}

/// Every POST /devices/key-backup request.
pub fn key_backup_requests(requests: &[HttpRequest]) -> Vec<HttpRequest> {
    requests
        .iter()
        .filter(|r| r.path.ends_with("/devices/key-backup"))
        .cloned()
        .collect()
}
