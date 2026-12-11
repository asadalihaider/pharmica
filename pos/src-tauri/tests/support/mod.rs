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

#![allow(dead_code)]

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::{SystemTime, UNIX_EPOCH};

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use pharmica_pos::keystore::KeyStore;
use pharmica_pos::printer::Printer;
use pharmica_pos::transport::{HttpRequest, HttpResponse, Transport};
use pharmica_pos::{CustomerInput, Pos, SaleInput, SaleLineInput, TenderInput};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};

pub const PRODUCT_ID: i64 = 11;
pub const PACK_ID: i64 = 21;
pub const DEVICE_ID: i64 = 7;
pub const CASHIER_USER_ID: i64 = 5;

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

/// In-memory secure storage; clones share the same entries.
#[derive(Clone, Default)]
pub struct MemoryKeyStore {
    pub entries: Arc<Mutex<BTreeMap<String, Vec<u8>>>>,
    pub writes: Arc<Mutex<Vec<String>>>,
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
}

impl KeyStore for MemoryKeyStore {
    fn get(&self, name: &str) -> Result<Option<Vec<u8>>, String> {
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
                "device_token": "1.Zm9yLXRlc3RzLW9ubHktbm90LWEtcmVhbC10b2tlbi0xMjM0NTY3OA"
            }),
            documents_reply: DocumentsReply::Ack,
            inbox: BTreeMap::new(),
            changes: catalog_changes(100),
            posted_through: json!([]),
            cursor_counter: 0,
            requests: Vec::new(),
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

    fn meta(state: &FakeState) -> Value {
        json!({ "server_epoch": state.server_epoch, "server_time": rfc3339(SystemTime::now()) })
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
                    return Ok(Self::reply(200, json!({ "results": results }), &state));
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
                            "received_at": rfc3339(SystemTime::now()),
                            "server_epoch": state.server_epoch,
                        });
                        state.inbox.insert(doc_id.clone(), (bytes, ack.clone()));
                        results.push(
                            json!({ "doc_id": doc_id, "status": "acknowledged", "ack": ack }),
                        );
                    }
                    return Ok(Self::reply(200, json!({ "results": results }), &state));
                }
            }
        }

        if request.path.ends_with("/sync/state") {
            state.cursor_counter += 1;
            let full = !request.query.iter().any(|(k, _)| k == "cursor");
            let body = json!({
                "cursor": format!("c{}", state.cursor_counter),
                "full": full,
                "changes": state.changes.clone(),
                "posted_through": state.posted_through.clone(),
            });
            return Ok(Self::reply(200, body, &state));
        }

        Ok(Self::reply(404, json!({ "error": "not_found" }), &state))
    }
}

/// StateChanges with one product and pack (pack of 10 at Rs 10) and saleable stock.
pub fn catalog_changes(saleable: i64) -> Value {
    json!({
        "products": [{ "id": PRODUCT_ID, "name": "Panadol 500mg", "linked": true, "capture_level": "none", "controlled": false }],
        "packs": [{ "id": PACK_ID, "product_id": PRODUCT_ID, "gtin": "08901234567890", "pack_units": 10, "conversion_version": 1, "reference_mrp_paisa": 1000 }],
        "pack_prices": [],
        "batches": [],
        "stock_snapshot": [{ "product_id": PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": saleable }],
        "credit_limits": [],
        "deletions": []
    })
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
        }
    }

    /// Opened, registered (B2, W3, epoch 2 unless the reply is changed first) and synced once.
    pub fn ready() -> Self {
        let mut rig = Self::fresh();
        rig.pos().register("ABCD2345").expect("register");
        rig.pos().sync().expect("first sync");
        rig
    }

    pub fn pos(&mut self) -> &mut Pos {
        self.pos.as_mut().expect("shell open")
    }

    /// Closes and reopens the shell on the same database and key store.
    pub fn reopen(&mut self) {
        self.pos = None;
        self.pos = Some(
            Pos::open(
                &self.db_path,
                Box::new(self.keys.clone()),
                Box::new(self.printer.clone()),
                Box::new(self.server.clone()),
            )
            .expect("reopen the shell"),
        );
    }

    pub fn sale_of(quantity: i64) -> SaleInput {
        SaleInput {
            cashier_user_id: CASHIER_USER_ID,
            lines: vec![SaleLineInput {
                pack_id: PACK_ID,
                quantity_base_units: quantity,
            }],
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
