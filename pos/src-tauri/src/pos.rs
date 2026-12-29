//! The shell: registration, sales with tenders, pay-outs, shifts and cash closing, printing
//! and sync (SYN-2, SYN-3, SYN-5, SYN-6, ACC-1, ACC-4; envelope.md, sale.schema.json,
//! payout.schema.json, shift_close.schema.json, sync-api.yaml), and offline hardening (slice 7):
//! the journal and the database key backup (SYN-2), the licence lease (SYN-4), the PIN lock
//! (SYN-7), the clock check and shift_close schema_version 2 (SYN-8) and safe updates (SYN-9).

use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::{Duration, SystemTime};

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signer, SigningKey};
use rusqlite::{params, OptionalExtension, TransactionBehavior};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};

use crate::clock::{self, Clock, SystemClock};
use crate::db::{HeldDocument, LocalDb, DATABASE_KEY};
use crate::journal::{self, JournalStatus};
use crate::keystore::KeyStore;
use crate::lease::Lease;
use crate::lock::{self, BackOff, Cashier, LockState};
use std::collections::hash_map::Entry;
use std::collections::HashMap;

use crate::printer::{self, Printer, Receipt, ReceiptLine, ShiftSummary as PrintedShiftSummary};
use crate::transport::{HttpRequest, HttpResponse, Transport};
use crate::volumes::{SystemVolumes, Volumes};
use crate::Error;

mod prescriptions;
mod returns;
mod substitutes;
pub use prescriptions::{Prescriber, PrescriptionInput};
pub use returns::{
    CompletedRefund, ExchangeCredit, FoundBill, FoundBillLine, NoBillReturnInput, ReturnInput,
    ReturnLineInput,
};
pub use substitutes::Substitute;

/// Name of the device's Ed25519 private key in secure storage (SYN-7).
pub const SIGNING_KEY: &str = "pharmica-pos-device-signing-key";

/// A batch holds at most 100 documents (Q-045).
const BATCH_SIZE: usize = 100;

/// Acknowledged documents are kept for 14 days (SYN-5).
const RETENTION_SECONDS: i64 = 14 * 86_400;

const MAX_QUANTITY: i64 = 1_000_000;

/// The largest amount of money in the schemas: 10^12 paisa.
const MAX_MONEY: i64 = 1_000_000_000_000;

/// A sale has at most 20 tenders (sale.schema.json).
const MAX_TENDERS: usize = 20;

/// Tender methods in schema order (sale.schema.json, shift_close.schema.json; ACC-4).
const TENDER_METHODS: [&str; 6] = ["cash", "card", "jazzcash", "easypaisa", "raast", "udhaar"];

/// A clock more than this far from the last server time plus the monotonic time since looks
/// wrong at shift open (SYN-8, Q-081).
const CLOCK_TOLERANCE_MS: i64 = 10 * 60 * 1000;

/// After a restart, a clock more than this far after the last server time looks wrong (Q-081).
const CLOCK_AFTER_RESTART_MS: i64 = 14 * 86_400 * 1000;

/// Shift closings are sent at shift_close schema_version 4 (shift_close.v4.schema.json; version 2
/// from slice 7, Q-081; 3 from slice 11, Q-158; 4 from slice 12, Q-162).
const SHIFT_CLOSE_SCHEMA_VERSION: i64 = 4;

/// Sales are sent at sale schema_version 3 (sale.v3.schema.json, Q-252).
const SALE_SCHEMA_VERSION: i64 = 3;

/// The store's expiry margin while the server has not sent one (SAF-1, Q-200).
const DEFAULT_EXPIRY_MARGIN_DAYS: i64 = 90;

/// Bills of the store are kept this many days for returns (RET-1, Q-162).
const BILL_DAYS: i64 = 90;

/// How a khata is paid (khata_payment.schema.json, Q-158): never udhaar.
const KHATA_PAYMENT_METHODS: [&str; 5] = ["cash", "card", "jazzcash", "easypaisa", "raast"];

/// Medicines shown on the counter before a search, until the setting is changed (Q-136).
const DEFAULT_MEDICINES_ON_SCREEN: i64 = 24;

/// Journal states (sync-api.yaml DocumentBatch journal_status, Q-077).
const JOURNAL_OK: &str = "ok";
const JOURNAL_MISSING: &str = "missing";
const JOURNAL_FAILING: &str = "failing";

/// Pay-out reasons (payout.schema.json, Q-063).
const PAYOUT_REASONS: [&str; 4] = ["supplier", "expense", "owner_drawing", "other"];

/// The inputs for the pack MRP of an unconfirmed batch (STK-2 pricing, SAF-2; Q-060, Q-061,
/// Q-175, Q-176), from the server's estimate in `shelf_mrps`, never from `batches` alone: the
/// lowest MRP that may be on the shelf, for the largest pack (NULL when none), the product's
/// largest pack_units, and the pack's reference MRP when it takes part (NULL when the server has
/// said it does not and gave a lowest MRP). With no `shelf_mrps` row the reference MRP takes part.
/// Expects the pack as `k`; yields three columns.
const MRP_SQL: &str =
    "(SELECT s.lowest_mrp_paisa FROM shelf_mrps s WHERE s.product_id = k.product_id),
        (SELECT max(k2.pack_units) FROM packs k2 WHERE k2.product_id = k.product_id),
        CASE WHEN EXISTS (SELECT 1 FROM shelf_mrps s WHERE s.product_id = k.product_id
                          AND s.reference_counts = 0 AND s.lowest_mrp_paisa IS NOT NULL)
             THEN NULL ELSE k.reference_mrp_paisa END";

/// The pack MRP: the lowest of the shelf MRP, which is for the product's largest pack and is
/// prorated to a smaller pack as `intdiv(MRP x pack_units, largest pack_units)`, rounded down
/// (Q-061), and the pack's reference MRP when it takes part (Q-060, Q-175, Q-176). With neither,
/// the reference MRP.
fn pack_mrp(
    shelf_mrp_paisa: Option<i64>,
    pack_units: i64,
    largest_pack_units: i64,
    reference_mrp_paisa: Option<i64>,
    pack_reference_mrp_paisa: i64,
) -> Result<i64, Error> {
    let Some(shelf_mrp) = shelf_mrp_paisa else {
        return Ok(pack_reference_mrp_paisa);
    };
    if pack_units < 1 || largest_pack_units < pack_units {
        return Err(Error::Invalid("pack_units out of range".into()));
    }
    let prorated = i128::from(shelf_mrp) * i128::from(pack_units) / i128::from(largest_pack_units);
    let prorated =
        i64::try_from(prorated).map_err(|_| Error::Invalid("pack MRP too large".into()))?;
    Ok(reference_mrp_paisa.map_or(prorated, |reference| reference.min(prorated)))
}

/// The pack price: the branch price when there is one, never above the pack MRP (SAF-2).
fn pack_price(branch_price_paisa: Option<i64>, pack_mrp_paisa: i64) -> i64 {
    branch_price_paisa.map_or(pack_mrp_paisa, |p| p.min(pack_mrp_paisa))
}

/// `intdiv(quantity_base_units x pack_price_paisa, pack_units)` in integers: rounded down once
/// for the line, never above the exact amount (SAF-2, Q-059).
fn line_amount_paisa(quantity: i64, pack_price_paisa: i64, pack_units: i64) -> Result<i64, Error> {
    if pack_units < 1 {
        return Err(Error::Invalid("pack_units must be at least 1".into()));
    }
    let amount = i128::from(quantity) * i128::from(pack_price_paisa) / i128::from(pack_units);
    i64::try_from(amount).map_err(|_| Error::Invalid("line amount too large".into()))
}

/// The bill discount in paisa, refused when negative, above the bill, or above the store's limit
/// (`discount x 100 > subtotal x limit`; a limit of 0 allows none) (PRM-2, Q-127).
fn bill_discount_paisa(
    discount: Option<&BillDiscount>,
    subtotal: i64,
    max_percent: i64,
) -> Result<i64, Error> {
    let paisa = match discount {
        None => 0,
        Some(BillDiscount::Amount { amount_paisa }) => *amount_paisa,
        Some(BillDiscount::Percent { percent }) => {
            if !(0..=100).contains(percent) {
                return Err(Error::Invalid("a discount percent is 0 to 100".into()));
            }
            i64::try_from(i128::from(subtotal) * i128::from(*percent) / 100)
                .map_err(|_| Error::Invalid("discount out of range".into()))?
        }
    };
    if paisa < 0 {
        return Err(Error::Invalid("a discount cannot be negative".into()));
    }
    if paisa > subtotal {
        return Err(Error::Invalid("the discount is more than the bill".into()));
    }
    if i128::from(paisa) * 100 > i128::from(subtotal) * i128::from(max_percent) {
        return Err(Error::Invalid(format!(
            "the discount is above the store's limit of {max_percent}%"
        )));
    }
    Ok(paisa)
}

/// Spreads a bill discount over the lines: each gets `floor(discount x line / subtotal)`, and the
/// paisa left over go one each to the largest lines, the earlier line first on a tie (Q-127).
fn spread_discount(amounts: &[i64], discount: i64) -> Vec<i64> {
    let subtotal: i128 = amounts.iter().map(|a| i128::from(*a)).sum();
    if discount == 0 || subtotal == 0 {
        return vec![0; amounts.len()];
    }
    let mut shares: Vec<i64> = amounts
        .iter()
        .map(|a| (i128::from(discount) * i128::from(*a) / subtotal) as i64)
        .collect();
    let left = usize::try_from(discount - shares.iter().sum::<i64>()).unwrap_or(0);
    let mut by_size: Vec<usize> = (0..amounts.len()).collect();
    by_size.sort_by(|a, b| amounts[*b].cmp(&amounts[*a]).then(a.cmp(b)));
    for index in by_size.into_iter().take(left) {
        shares[index] += 1;
    }
    shares
}

/// The device identity issued at registration (sync-api.yaml RegisterResponse).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Identity {
    pub device_id: i64,
    pub branch_code: String,
    pub device_code: String,
    pub install_epoch: i64,
    pub device_token: String,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct SaleLineInput {
    pub pack_id: i64,
    pub quantity_base_units: i64,
    /// The batch scanned or picked, or "not in this list"; None when the counter did not ask
    /// (SAF-1, STK-2, Q-190, Q-203, Q-204).
    #[serde(default)]
    pub batch: Option<LineBatch>,
    /// This line's own prescription, instead of the bill's (RX-1, Q-235).
    #[serde(default)]
    pub prescription: Option<PrescriptionInput>,
    /// A qualified person's confirmation that this product is sold in place of another brand
    /// (`confirm_substitute`; SAF-3, Q-251).
    #[serde(default)]
    pub substitution: Option<String>,
}

/// An item not in the catalog, sold as a provisional item (CAT-3, Q-214): scanned (a barcode no
/// synced pack has) or typed by name, at the MRP entered per piece.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct ProvisionalLineInput {
    #[serde(default)]
    pub scan_code: Option<String>,
    #[serde(default)]
    pub name: Option<String>,
    pub quantity_base_units: i64,
    pub mrp_paisa: i64,
}

/// A product sold only with a batch and a full record: controlled, or classified so (SAF-4, RX-1).
const CONTROLLED_SQL: &str = "(p.controlled = 1 OR p.capture_level = 'full_record')";

/// Name-only provisional lines a shift may sell (CAT-3, Q-214).
pub const NAME_ONLY_PER_SHIFT: i64 = 5;

/// How a line's batch was settled at the counter (SAF-1, STK-2, Q-190, Q-203, Q-204).
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum LineBatch {
    /// Chosen from the pick list: a synced batch of the line's product.
    Picked { batch_id: i64 },
    /// Read from a GS1 DataMatrix: its batch number and expiry (YYYY-MM-DD).
    Scanned { number: String, expiry: String },
    /// Typed from the pack of a controlled product whose batch is not on the list: its number and
    /// expiry (YYYY-MM-DD), sent as `picked` (SAF-4, Q-239).
    Typed { number: String, expiry: String },
    /// "Not in this list": sold without a batch; the server flags it (Q-202). Never for a
    /// controlled product.
    NotListed,
}

/// A batch on the counter's pick list (SAF-1, Q-204).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct PickBatch {
    pub batch_id: i64,
    pub number: String,
    pub expiry: String,
    pub printed_mrp_paisa: i64,
    /// Expiry before the trusted date: shown, never sold (SAF-1).
    pub expired: bool,
    /// Not expired, but within the store's expiry margin.
    pub expiring: bool,
    /// Under a recall: shown, never sold (SAF-1, RX-5, Q-224).
    pub recalled: bool,
}

/// A batch number of a product under a recall, on record or not (RX-5, Q-223).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct RecalledNumber {
    pub number: String,
    /// The shelf has not been checked for it yet: the counter warns when the product is added.
    pub to_pull: bool,
}

/// The form in which batch numbers are compared with a recall's: capitals and outer spaces do not
/// matter (Q-222).
fn recall_key(number: &str) -> String {
    number.trim().to_uppercase()
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct SaleInput {
    pub cashier_user_id: i64,
    /// A `stock_override` approval (`request_approval`) for lines beyond counted stock: they
    /// carry it as `approval_ref` (STK-5, Q-194, Q-198).
    #[serde(default)]
    pub stock_override_approval_id: Option<String>,
    pub lines: Vec<SaleLineInput>,
    /// Items not in the catalog, sent after `lines` (CAT-3, Q-214).
    #[serde(default)]
    pub provisional_lines: Vec<ProvisionalLineInput>,
    /// As entered; empty means the whole total in cash (none for a zero total), as in slice 4.
    #[serde(default)]
    pub tenders: Vec<TenderInput>,
    #[serde(default)]
    pub customer: Option<CustomerInput>,
    /// Cash rounding on this bill as entered; the total is the lines plus this (ACC-4).
    #[serde(default)]
    pub cash_rounding_paisa: i64,
    /// A discount typed once for the whole bill, spread over the lines' `discount_paisa`
    /// (PRM-2, Q-127).
    #[serde(default)]
    pub bill_discount: Option<BillDiscount>,
    /// The name printed on this bill, such as a family member buying on the customer's khata:
    /// 1 to 80 characters, sent as `bill_name` and printed on the receipt (ACC-1, Q-128).
    #[serde(default)]
    pub bill_name: Option<String>,
    /// A promo code as stored (upper case), applied offline: its amount is added to the bill
    /// discount and spread with it, and it does not count against the store's limit (PRM-2,
    /// Q-129, Q-150).
    #[serde(default)]
    pub promo_code: Option<String>,
    /// An exchange (RET-1, Q-162): items given back from a bill, credited against these lines.
    /// The sale is then saved as one `return` document with `returned_lines` and `new_lines`,
    /// and its total is signed.
    #[serde(default)]
    pub exchange: Option<ExchangeCredit>,
    /// The one "Medicines checked" tap, for every line that needs an acknowledgement (RX-1, Q-234).
    #[serde(default)]
    pub medicines_checked: bool,
    /// The prescription, for every line that needs one and has none of its own (RX-1, Q-235).
    #[serde(default)]
    pub prescription: Option<PrescriptionInput>,
    /// Who dispensed the controlled and substituted lines: the cashier when None, or a user who entered their PIN
    /// (`confirm_dispenser`; PRM-3, Q-238).
    #[serde(default)]
    pub dispensed_by_user_id: Option<i64>,
}

/// A promo code of the store from `/sync/state` (sync-api.yaml PromoCodeItem; PRM-2, Q-129):
/// dates are inclusive business dates, "YYYY-MM-DD".
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct PromoCode {
    pub id: i64,
    pub code: String,
    pub percent_off: i64,
    pub cap_paisa: i64,
    pub valid_from: String,
    pub valid_to: String,
    pub active: bool,
}

/// Longest bill name (sale.schema.json bill_name, Q-128).
const MAX_BILL_NAME_CHARS: usize = 80;

/// The counter languages (LOC-1, Q-130).
const LANGUAGES: [&str; 2] = ["en", "ur"];

/// The promo on a bill: `min(cap, floor((subtotal - bill discount) x percent / 100))` (Q-150).
fn promo_paisa(code: &PromoCode, after_discount: i64) -> i64 {
    let share =
        i128::from(after_discount.max(0)) * i128::from(code.percent_off.clamp(0, 100)) / 100;
    i64::try_from(share)
        .unwrap_or(i64::MAX)
        .min(code.cap_paisa.max(0))
}

/// The digits of a phone number, everything else dropped (Q-128, Q-150); +92, 0092 or 92 before
/// a mobile number is its 0 (Q-269).
fn phone_digits(phone: &str) -> String {
    let digits: String = phone.chars().filter(char::is_ascii_digit).collect();
    let abroad = phone.trim_start().starts_with("+92") || digits.starts_with("0092");
    let local = digits
        .strip_prefix("0092")
        .or_else(|| digits.strip_prefix("92"))
        .filter(|rest| rest.starts_with('3') && (abroad || rest.len() == 10));
    match local {
        Some(rest) => format!("0{rest}"),
        None => digits,
    }
}

/// A bill discount as the cashier types it: paisa, or a whole percent of the subtotal (Q-127).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum BillDiscount {
    Amount { amount_paisa: i64 },
    Percent { percent: i64 },
}

/// One tender (sale.schema.json tender): cash, card, jazzcash, easypaisa, raast or udhaar.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct TenderInput {
    pub method: String,
    pub amount_paisa: i64,
    #[serde(default)]
    pub reference: Option<String>,
}

/// The sale's customer: an existing one, or one created offline that travels inline (Q-008).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum CustomerInput {
    Existing {
        customer_id: i64,
    },
    New {
        client_uuid: String,
        name: String,
        phone: String,
    },
}

/// A customer as the sale screen shows it (SYN-1, Q-073): the reference to put in a sale, the
/// cached limit and balance from `/sync/state` (0 and 0 for a customer created on this device
/// and not yet linked), and the credit remaining that udhaar is checked against.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct CustomerSummary {
    pub customer: CustomerInput,
    pub name: String,
    pub phone: Option<String>,
    pub limit_paisa: i64,
    pub balance_paisa: i64,
    pub credit_remaining_paisa: i64,
}

/// Cash paid out of the till (payout.schema.json, Q-063).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct PayoutInput {
    pub cashier_user_id: i64,
    pub amount_paisa: i64,
    /// supplier, expense, owner_drawing or other.
    pub reason: String,
    #[serde(default)]
    pub note: Option<String>,
}

/// A khata payment taken at the counter (khata_payment.schema.json; ACC-1, ACC-4, Q-158): cash,
/// card or a transfer, with a reference for non-cash.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct KhataPaymentInput {
    pub cashier_user_id: i64,
    pub customer_id: i64,
    pub amount_paisa: i64,
    pub method: String,
    #[serde(default)]
    pub reference: Option<String>,
}

/// A saved khata payment, with the balance the counter shows after it; `printed` is false when
/// the receipt did not print (the payment stays saved).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CompletedKhataPayment {
    pub doc_id: String,
    pub receipt_number: String,
    pub device_sequence: i64,
    pub balance_after_paisa: i64,
    pub printed: bool,
}

/// One customer on the counter's Customers screen (Customers.dc.html, Q-158): a customer the
/// server sent, with the balance the counter shows (posted, plus its own unposted udhaar, less its
/// own unposted khata payments), its latest bill on this counter and the latest other name it was
/// billed as here. A customer created here that the server has not sent yet has no customer_id,
/// its client_uuid, `waiting_to_sync` and a limit and balance of 0 (Q-160).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CustomerRow {
    pub customer_id: Option<i64>,
    pub client_uuid: Option<String>,
    pub waiting_to_sync: bool,
    pub name: String,
    pub phone: Option<String>,
    pub limit_paisa: i64,
    pub balance_paisa: i64,
    /// Business date (YYYY-MM-DD) of this counter's latest bill for the customer.
    pub last_bill: Option<String>,
    pub alias: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CompletedPayout {
    pub doc_id: String,
    pub receipt_number: String,
    pub device_sequence: i64,
    pub shift_id: String,
}

/// The device's open shift (SYN-6, Q-064).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Shift {
    pub shift_id: String,
    pub opened_at: String,
    pub opening_float_paisa: i64,
    /// The shift's business date (YYYY-MM-DD), for the Shift screen's subtitle (slice 9).
    pub business_date: String,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct TenderTotal {
    pub method: String,
    pub amount_paisa: i64,
}

/// A saved shift closing (shift_close.schema.json), computed from the device's own documents.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct ShiftClosing {
    pub doc_id: String,
    pub shift_id: String,
    pub device_sequence: i64,
    pub opening_float_paisa: i64,
    pub expected_cash_paisa: i64,
    pub counted_cash_paisa: i64,
    pub variance_paisa: i64,
    pub tender_totals: Vec<TenderTotal>,
    pub sale_count: i64,
    pub payout_total_paisa: i64,
    pub refund_total_paisa: i64,
    /// The shift's khata payments (version 3, Q-158).
    pub khata_payment_count: i64,
    pub khata_payment_totals: Vec<TenderTotal>,
    /// The shift's returns and exchanges, voids and cancellations, and what refunds took off
    /// khata (version 4, Q-162); `refund_total_paisa` is the cash they paid back.
    pub return_count: i64,
    pub void_count: i64,
    pub cancel_count: i64,
    pub khata_refund_total_paisa: i64,
    /// False when the shift summary did not print; the closing stays saved (Q-146).
    pub printed: bool,
}

/// A saved sale; `printed` is false when the printer failed (the sale stays saved).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CompletedSale {
    pub doc_id: String,
    pub receipt_number: String,
    pub install_epoch: i64,
    pub device_sequence: i64,
    pub total_paisa: i64,
    pub printed: bool,
    /// No shift was open, so the sale opened one with a float of 0 (SYN-6, Q-064).
    pub shift_opened: bool,
}

/// A sale this counter holds, for the bills list (SYN-5, Q-126): `synced` once the server's inbox
/// has acknowledged it.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Bill {
    pub doc_id: String,
    pub receipt_number: String,
    pub device_sequence: i64,
    pub occurred_at: String,
    pub business_date: String,
    pub total_paisa: i64,
    pub synced: bool,
    /// The bill's customer by name, from the document or the cached customers; None for a
    /// walk-in customer (slice 9, Bills screen).
    pub customer_name: Option<String>,
    /// How many lines the bill has.
    pub item_count: i64,
    /// The tender methods in the order they were paid, each once.
    pub methods: Vec<String>,
    /// The cashier's name from the cached cashiers, when known.
    pub cashier_name: Option<String>,
    /// The bill's customer by server ID (a customer created here once linked); None for a
    /// walk-in or an unlinked customer. For "See this customer's bills" (Q-158).
    pub customer_id: Option<i64>,
    /// "sale", "return", "exchange", "cancel" or "void" (Q-165).
    pub kind: String,
    /// The original bill of a return, exchange, cancellation or void (Q-165, Q-169).
    pub against_receipt_number: Option<String>,
}

/// One entry of a bill's history: this counter's return, exchange, cancellation or void against
/// it, or ("elsewhere") the units other counters took back (Q-165).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct BillEvent {
    pub kind: String,
    pub doc_id: Option<String>,
    pub receipt_number: Option<String>,
    pub occurred_at: Option<String>,
    pub units: i64,
    /// Minus what was paid back for this bill; 0 for "elsewhere".
    pub amount_paisa: i64,
}

/// One line of a held bill, for the Bills screen's detail (Q-137).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct BillDetailLine {
    pub name: String,
    pub quantity_base_units: i64,
    pub pack_units: i64,
    pub amount_paisa: i64,
    pub discount_paisa: i64,
}

/// A held bill read from its stored document: lines, discount, tenders and total (Q-137).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct BillDetail {
    pub doc_id: String,
    pub receipt_number: String,
    pub occurred_at: String,
    pub business_date: String,
    pub lines: Vec<BillDetailLine>,
    pub discount_paisa: i64,
    pub cash_rounding_paisa: i64,
    pub tenders: Vec<TenderTotal>,
    pub total_paisa: i64,
    /// As `Bill::kind` (Q-165).
    pub kind: String,
    pub against_receipt_number: Option<String>,
    /// Units given back on a return or exchange, each amount minus its refund (Q-165).
    pub returned_lines: Vec<BillDetailLine>,
    /// This counter's returns, exchanges, cancellations and voids against the bill, oldest
    /// first, then the units other counters took back (Q-165).
    pub history: Vec<BillEvent>,
}

/// The open shift's figures so far, from the device's own documents (Q-137).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct ShiftSummary {
    pub opening_float_paisa: i64,
    pub sale_count: i64,
    pub tender_totals: Vec<TenderTotal>,
    pub payout_total_paisa: i64,
    /// Khata payments taken in the shift (Q-158); cash ones count in expected cash.
    pub khata_payment_count: i64,
    pub khata_payment_totals: Vec<TenderTotal>,
    /// Cash paid back by returns, voids and cancellations, and what refunds took off khata
    /// (Q-162); refunds count against expected cash.
    pub refund_total_paisa: i64,
    pub khata_refund_total_paisa: i64,
    pub expected_cash_paisa: i64,
}

/// The sales made on this counter today, by tender (ACC-4, Q-126).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct TodaySales {
    /// The counter's business date: the open shift's, else the last shift's, else the local date
    /// (Q-145); the Bills screen's Today, Yesterday and This week go by it.
    pub business_date: String,
    /// Sales and exchanges (Q-165).
    pub bill_count: i64,
    /// Sales and exchanges less refunds (Q-165).
    pub total_paisa: i64,
    /// What returns, cancellations and voids paid back, cash and khata (Q-165).
    pub refund_paisa: i64,
    /// Net per method.
    pub tenders: Vec<TenderTotal>,
}

/// A sellable pack from synced state, priced at the branch price or the MRP.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CatalogPack {
    pub pack_id: i64,
    pub product_id: i64,
    pub name: String,
    pub gtin: Option<String>,
    pub pack_units: i64,
    pub pack_price_paisa: i64,
    /// The product's dosage form; None for a product with no concept (Q-136).
    pub form: Option<String>,
    /// The pack's catalogue name ("Strip", "Box", "Bottle"); None shows "Pack of N" (CAT-1, Q-147).
    pub pack_name: Option<String>,
    /// The counter must ask for a batch scan or pick: the product has a synced batch, not
    /// confirmed gone, that is recalled or expires on or before the trusted date plus the store's
    /// margin (SAF-1, Q-190, Q-224).
    pub batch_question: bool,
    /// The product's batch numbers under a recall: never sold, and a warning while still to pull
    /// (SAF-1, RX-5, Q-223, Q-224).
    pub recalls: Vec<RecalledNumber>,
    /// What the counter must capture: `none`, `acknowledgement`, `prescription_reference` or
    /// `full_record` (RX-1).
    pub capture_level: String,
    /// Always sold with a batch and a full record (SAF-4).
    pub controlled: bool,
    /// The ingredients and strength, for the search ("paracetamol 500mg"); None for a product with
    /// no concept (SAF-3, Q-250).
    pub salt: Option<String>,
    /// Products with the same value may be sold in place of one another once a qualified person
    /// confirms; None while the pharmacist has not classified the medicine (SAF-3, Q-249).
    pub substitute_concept_id: Option<i64>,
}

/// The batch a priced line is sent with (sale.v3.schema.json line `batch`, `batch_source`).
struct SentBatch {
    /// `{batch_id}` or `{number, expiry}`.
    json: Value,
    /// `picked` or `scanned`.
    source: &'static str,
    number: String,
    expiry: String,
}

struct PricedLine {
    line_id: String,
    product_id: i64,
    pack_id: i64,
    name: String,
    conversion_version: i64,
    quantity: i64,
    pack_units: i64,
    pack_mrp_paisa: i64,
    pack_price_paisa: i64,
    amount_paisa: i64,
    /// This line's share of the bill discount (Q-127).
    discount_paisa: i64,
    batch: Option<SentBatch>,
    /// The product's capture level, and whether it is controlled (RX-1, SAF-4).
    capture_level: String,
    controlled: bool,
    /// What was captured, as sent (sale.v3.schema.json `rx`), and who dispensed a controlled or
    /// substituted line.
    rx: Value,
    dispensed_by_user_id: Option<i64>,
    /// The brand asked for and the QP who confirmed this one in its place (SAF-3).
    substitution: Option<substitutes::Confirmed>,
    /// A provisional item (CAT-3): product_id and pack_id are 0.
    provisional: Option<ProvisionalItem>,
}

/// A provisional line's item as sent (sale.v3.schema.json provisional_item).
struct ProvisionalItem {
    client_uuid: String,
    scan_code: Option<String>,
    name: Option<String>,
}

impl PricedLine {
    /// The batch printed under the line on the receipt (SAF-1, Q-190).
    fn printed_batch(&self) -> Option<(String, String)> {
        self.batch
            .as_ref()
            .map(|b| (b.number.clone(), b.expiry.clone()))
    }
}

/// The result of the clock check at shift open (SYN-8, Q-081): whether the PC clock looks wrong,
/// and its reading as local time and date (by the UTC offset).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ClockCheck {
    pub looks_wrong: bool,
    pub device_time: String,
    pub device_date: String,
}

pub struct Pos {
    db: LocalDb,
    db_path: PathBuf,
    keys: Box<dyn KeyStore>,
    printer: Box<dyn Printer>,
    transport: Arc<dyn Transport>,
    /// Held while a sync runs, so that two never overlap (SYN-4, Q-143).
    sync_running: Arc<Mutex<()>>,
    clock: Box<dyn Clock>,
    volumes: Box<dyn Volumes>,
    utc_offset_minutes: i32,
    /// The last server time seen since the shell was opened, with the monotonic reading then
    /// (unix ms, monotonic): the clock check's reference (Q-081).
    server_seen: Option<(i64, Duration)>,
    /// Trusted time for the lease (unix ms, monotonic): the last server time seen, or at open the
    /// later of the saved checkpoint and the last server time (Q-078).
    trusted: Option<(i64, Duration)>,
    lock: LockState,
    /// The device signing key, read from the key store once per app start and kept in memory so
    /// a sale does not ask the key store each time (SYN-7, Q-143).
    signing: std::sync::OnceLock<SigningKey>,
    /// Substitutes confirmed for the bill in progress, by confirmation ID. Kept while the counter is
    /// locked, as the bill is; forgotten once a bill is saved (SAF-3, Q-251).
    confirmed_substitutes: HashMap<String, substitutes::Confirmed>,
}

/// Who holds the shell while the counter talks to the server: `with` takes it for one step, and it
/// is free for everyone else between steps (SYN-4).
trait Shell {
    fn with<T>(&mut self, step: impl FnOnce(&mut Pos) -> Result<T, Error>) -> Result<T, Error>;
}

struct Owned<'a>(&'a mut Pos);

impl Shell for Owned<'_> {
    fn with<T>(&mut self, step: impl FnOnce(&mut Pos) -> Result<T, Error>) -> Result<T, Error> {
        step(self.0)
    }
}

struct Shared<'a>(&'a Mutex<Pos>);

impl Shell for Shared<'_> {
    fn with<T>(&mut self, step: impl FnOnce(&mut Pos) -> Result<T, Error>) -> Result<T, Error> {
        let mut pos = self
            .0
            .lock()
            .map_err(|_| Error::Invalid("the shell is unavailable".into()))?;
        step(&mut pos)
    }
}

/// Sends a request while the shell is free, so a slow server never holds up a sale (SYN-4).
fn exchange(shell: &mut impl Shell, request: HttpRequest) -> Result<(u16, Vec<u8>), Error> {
    let transport = shell.with(|pos| Ok(Arc::clone(&pos.transport)))?;
    let sent = transport.send(request);
    shell.with(|pos| pos.received(sent))
}

/// Sends every unacknowledged document (batches of at most 100, the exact bytes first
/// saved), then pulls state from the stored cursor. If the server epoch changed, every held
/// document is sent again and full state is pulled (SYN-5).
///
/// First, until the server has stored it for this install epoch, the database key sealed to
/// the tenant recovery key is uploaded (SYN-2, Q-048); a failed upload does not stop the
/// rest of the sync and is tried again next time. Every batch carries the journal status
/// (Q-077), and every documents and state response brings a lease (SYN-4, Q-078).
///
/// The shell is held only to read and write the local database, never while waiting for the
/// server: a sale saves at once however slow the connection (SYN-4). A sync asked for while one is
/// running does nothing.
pub fn sync_shared(shell: &Mutex<Pos>) -> Result<(), Error> {
    sync_through(&mut Shared(shell))
}

fn sync_through(shell: &mut impl Shell) -> Result<(), Error> {
    let (identity, running) =
        shell.with(|pos| Ok((pos.require_identity()?, Arc::clone(&pos.sync_running))))?;
    let Ok(_running) = running.try_lock() else {
        return Ok(());
    };
    let mut epoch_changed = false;

    let backup = back_up_database_key(shell, &identity);
    let result = match &backup {
        Err(Error::Offline(e)) => Err(Error::Offline(e.clone())),
        _ => send_and_pull(shell, &identity, &mut epoch_changed),
    };
    let result = match result {
        Ok(()) if epoch_changed => send_and_pull(shell, &identity, &mut epoch_changed),
        result => result,
    };

    let reached = !matches!(result, Err(Error::Offline(_)));
    let result = result.and(backup);
    shell.with(|pos| {
        pos.db.set_meta("online", if reached { "1" } else { "0" })?;
        if result.is_ok() {
            // When the counter last synced in full, for the sync status (slice 9, Q-143).
            let (at, _) = clock::local(pos.clock.wall(), pos.utc_offset_minutes);
            pos.db.set_meta("last_sync_at", &at)?;
        }
        result
    })
}

fn back_up_database_key(shell: &mut impl Shell, identity: &Identity) -> Result<(), Error> {
    let Some(request) = shell.with(|pos| pos.key_backup_request(identity))? else {
        return Ok(());
    };
    let (status, raw) = exchange(shell, request)?;
    Pos::ok_json(status, &raw)?;
    shell.with(|pos| {
        pos.db
            .set_meta("key_backup_epoch", &identity.install_epoch.to_string())
    })
}

fn send_and_pull(
    shell: &mut impl Shell,
    identity: &Identity,
    epoch_changed: &mut bool,
) -> Result<(), Error> {
    let held: Vec<HeldDocument> = shell.with(|pos| {
        let mut held = pos.db.held_documents()?;
        held.retain(|d| !d.acknowledged);
        Ok(held)
    })?;
    for batch in held.chunks(BATCH_SIZE) {
        let request = shell.with(|pos| pos.documents_request(identity, batch))?;
        let answer = exchange(shell, request)?;
        shell.with(|pos| pos.keep_acknowledged(identity, batch, answer, epoch_changed))?;
    }

    let cursor = shell.with(|pos| pos.db.meta("cursor"))?;
    let request = request(
        "GET",
        "/sync/state",
        cursor
            .iter()
            .map(|c| ("cursor".to_string(), c.clone()))
            .collect(),
        Some(identity.device_token.clone()),
        None,
    );
    let answer = exchange(shell, request)?;
    shell.with(|pos| pos.keep_state(identity, cursor, answer, epoch_changed))
}

/// `Pos::update_profile`, with the shell free while the server answers.
pub fn update_profile_shared(
    shell: &Mutex<Pos>,
    name: &str,
    photo: Option<&str>,
    pin: &str,
) -> Result<Cashier, Error> {
    update_profile_through(&mut Shared(shell), name, photo, pin)
}

fn update_profile_through(
    shell: &mut impl Shell,
    name: &str,
    photo: Option<&str>,
    pin: &str,
) -> Result<Cashier, Error> {
    let request = shell.with(|pos| pos.profile_request(name, photo, pin))?;
    let answer = exchange(shell, request)?;
    shell.with(|pos| pos.keep_profile(answer))
}

/// `Pos::request_approval`, with the shell free while the server answers.
pub fn request_approval_shared(
    shell: &Mutex<Pos>,
    action: &str,
    approver_user_id: i64,
    pin: &str,
) -> Result<String, Error> {
    request_approval_through(&mut Shared(shell), action, approver_user_id, pin)
}

fn request_approval_through(
    shell: &mut impl Shell,
    action: &str,
    approver_user_id: i64,
    pin: &str,
) -> Result<String, Error> {
    let request = shell.with(|pos| pos.approval_request(action, approver_user_id, pin))?;
    let (status, raw) = exchange(shell, request)?;
    returns::approval_id(status, &raw)
}

/// A request with what the server needs to know before it sends batch prices (Q-176).
fn request(
    method: &str,
    path: &str,
    query: Vec<(String, String)>,
    bearer: Option<String>,
    body: Option<Vec<u8>>,
) -> HttpRequest {
    HttpRequest {
        method: method.to_string(),
        path: path.to_string(),
        query,
        bearer,
        body,
        headers: vec![
            ("X-Shell-Version".into(), env!("CARGO_PKG_VERSION").into()),
            ("X-Shell-Capabilities".into(), "shelf-mrp".into()),
        ],
    }
}

impl Pos {
    /// `open_with` the system clock and volumes.
    pub fn open(
        db_path: &Path,
        keys: Box<dyn KeyStore>,
        printer: Box<dyn Printer>,
        transport: Box<dyn Transport>,
    ) -> Result<Pos, Error> {
        Self::open_with(
            db_path,
            keys,
            printer,
            transport,
            Box::new(SystemClock),
            Box::new(SystemVolumes),
        )
    }

    /// Opens the shell on its database with injectable time and volumes. The POS opens locked
    /// (Q-085); time for the lease restarts from the later of the saved "time used"
    /// checkpoint and the last server time (Q-078).
    pub fn open_with(
        db_path: &Path,
        keys: Box<dyn KeyStore>,
        printer: Box<dyn Printer>,
        transport: Box<dyn Transport>,
        clock: Box<dyn Clock>,
        volumes: Box<dyn Volumes>,
    ) -> Result<Pos, Error> {
        let db = LocalDb::open(db_path, keys.as_ref())?;
        let now = clock.monotonic();
        let mut pos = Pos {
            db,
            db_path: db_path.to_path_buf(),
            keys,
            printer,
            transport: Arc::from(transport),
            sync_running: Arc::default(),
            clock,
            volumes,
            utc_offset_minutes: 0,
            server_seen: None,
            trusted: None,
            lock: LockState::new(now),
            signing: std::sync::OnceLock::new(),
            confirmed_substitutes: HashMap::new(),
        };
        let last_server = pos.meta_i64("last_server_time")?;
        let checkpoint = pos.meta_i64("time_used")?;
        pos.trusted = last_server.max(checkpoint).map(|base| (base, now));
        if pos.db.meta("journal_status")?.is_none() {
            // No journal folder chosen yet (Q-077).
            pos.set_journal_status(JOURNAL_MISSING)?;
        }
        Ok(pos)
    }

    /// The counter's UTC offset, for `occurred_at` and the business date (from the front end).
    pub fn set_utc_offset_minutes(&mut self, minutes: i32) {
        self.utc_offset_minutes = minutes.clamp(-14 * 60, 14 * 60);
    }

    pub fn identity(&self) -> Result<Option<Identity>, Error> {
        match self.db.meta("identity")? {
            Some(json) => Ok(Some(serde_json::from_str(&json)?)),
            None => Ok(None),
        }
    }

    fn require_identity(&self) -> Result<Identity, Error> {
        self.identity()?.ok_or(Error::NotRegistered)
    }

    pub fn held_documents(&self) -> Result<Vec<HeldDocument>, Error> {
        self.db.held_documents()
    }

    /// Registers with a one-time enrolment code: a new Ed25519 key for this install, the
    /// identity and epoch from the server (SYN-3, SYN-7), and the tenant recovery public key and
    /// the lease public key (SYN-2, SYN-4). Earlier epochs' documents stay held. The database key
    /// backup for the new epoch is uploaded by the next `sync` (Q-048).
    pub fn register(&mut self, code: &str) -> Result<Identity, Error> {
        let signing = SigningKey::generate(&mut rand::rngs::OsRng);
        let body = json!({
            "enrolment_code": code,
            "public_key": URL_SAFE_NO_PAD.encode(signing.verifying_key().to_bytes()),
        });
        let response = self.call(
            "POST",
            "/devices/register",
            vec![],
            None,
            Some(serde_json::to_vec(&body)?),
        )?;
        let reply = Self::ok_json(response.0, &response.1)?;
        let identity = Identity {
            device_id: int(&reply, "device_id")?,
            branch_code: string(&reply, "branch_code")?,
            device_code: string(&reply, "device_code")?,
            install_epoch: int(&reply, "install_epoch")?,
            device_token: string(&reply, "device_token")?,
        };

        self.keys
            .set(SIGNING_KEY, &signing.to_bytes())
            .map_err(Error::KeyStore)?;
        self.signing = std::sync::OnceLock::from(signing);
        self.db
            .set_meta("identity", &serde_json::to_string(&identity)?)?;
        for key in ["recovery_public_key", "lease_public_key"] {
            if let Some(public_key) = reply.get(key).and_then(Value::as_str) {
                self.db.set_meta(key, &b64_key(public_key, key)?)?;
            }
        }
        // A new install pulls full state on its next sync.
        self.db.delete_meta("cursor")?;
        self.observe_server_epoch(&reply)?;
        Ok(identity)
    }

    /// Packs that can be sold, from synced state.
    pub fn catalog(&self) -> Result<Vec<CatalogPack>, Error> {
        let sql = format!(
            "SELECT k.id, k.product_id, p.name, k.gtin, k.pack_units, {MRP_SQL}, pp.selling_price_paisa, p.form, k.pack_name, k.reference_mrp_paisa, p.capture_level, {CONTROLLED_SQL},
                    nullif(trim(coalesce(p.ingredients, '') || ' ' || coalesce(p.strength, '')), ''), p.substitute_concept_id
             FROM packs k JOIN products p ON p.id = k.product_id
             LEFT JOIN pack_prices pp ON pp.pack_id = k.id
             ORDER BY p.pinned_at_ms IS NULL, p.pinned_at_ms, p.name, k.product_id, k.id"
        );
        let mut stmt = self.db.conn.prepare(&sql)?;
        let rows = stmt.query_map([], |r| {
            Ok((
                r.get::<_, i64>(0)?,
                r.get::<_, i64>(1)?,
                r.get::<_, String>(2)?,
                r.get::<_, Option<String>>(3)?,
                r.get::<_, i64>(4)?,
                r.get::<_, Option<i64>>(5)?,
                r.get::<_, i64>(6)?,
                r.get::<_, Option<i64>>(7)?,
                r.get::<_, Option<i64>>(8)?,
                r.get::<_, Option<String>>(9)?,
                r.get::<_, Option<String>>(10)?,
                r.get::<_, i64>(11)?,
                r.get::<_, String>(12)?,
                r.get::<_, bool>(13)?,
                (
                    r.get::<_, Option<String>>(14)?,
                    r.get::<_, Option<i64>>(15)?,
                ),
            ))
        })?;
        let (_, soon) = self.expiry_dates()?;
        let recalls = self.recalls()?;
        let mut packs = Vec::new();
        for row in rows {
            let (
                pack_id,
                product_id,
                name,
                gtin,
                pack_units,
                shelf_mrp,
                largest,
                reference,
                branch,
                form,
                pack_name,
                pack_reference,
                capture_level,
                controlled,
                (salt, substitute_concept_id),
            ) = row?;
            let mrp = pack_mrp(shelf_mrp, pack_units, largest, reference, pack_reference)?;
            packs.push(CatalogPack {
                pack_id,
                product_id,
                name,
                gtin,
                pack_units,
                pack_price_paisa: pack_price(branch, mrp),
                form,
                pack_name,
                batch_question: controlled || self.batch_question(product_id, &soon)?,
                recalls: recalls.get(&product_id).cloned().unwrap_or_default(),
                capture_level,
                controlled,
                salt,
                substitute_concept_id,
            });
        }
        Ok(packs)
    }

    /// The batch numbers under a recall, by product (RX-5, Q-223).
    fn recalls(&self) -> Result<HashMap<i64, Vec<RecalledNumber>>, Error> {
        let mut stmt = self
            .db
            .conn
            .prepare("SELECT product_id, number, to_pull FROM recalls ORDER BY rowid")?;
        let rows = stmt.query_map([], |r| {
            Ok((
                r.get::<_, i64>(0)?,
                RecalledNumber {
                    number: r.get(1)?,
                    to_pull: r.get(2)?,
                },
            ))
        })?;
        let mut by_product: HashMap<i64, Vec<RecalledNumber>> = HashMap::new();
        for row in rows {
            let (product_id, recalled) = row?;
            by_product.entry(product_id).or_default().push(recalled);
        }
        Ok(by_product)
    }

    /// Whether a recall of the product names this batch number (SAF-1, Q-222).
    fn is_recalled(&self, product_id: i64, number: &str) -> Result<bool, Error> {
        Ok(self.db.conn.query_row(
            "SELECT EXISTS (SELECT 1 FROM recalls WHERE product_id = ?1 AND number_key = ?2)",
            params![product_id, recall_key(number)],
            |r| r.get(0),
        )?)
    }

    /// The trusted date and the last date within the store's expiry margin, local: the later of
    /// the PC clock and the trusted time (the last server time or checkpoint plus monotonic time
    /// since) decides (SAF-1).
    fn expiry_dates(&self) -> Result<(String, String), Error> {
        let wall = clock::unix_millis(self.clock.wall());
        let now = self.trusted_now_ms().map_or(wall, |t| t.max(wall));
        let margin = self
            .meta_i64("expiry_margin_days")?
            .unwrap_or(DEFAULT_EXPIRY_MARGIN_DAYS)
            .clamp(0, 365);
        let at = |ms: i64| {
            std::time::UNIX_EPOCH + Duration::from_millis(u64::try_from(ms.max(0)).unwrap_or(0))
        };
        let (_, today) = clock::local(at(now), self.utc_offset_minutes);
        let (_, soon) = clock::local(at(now + margin * 86_400_000), self.utc_offset_minutes);
        Ok((today, soon))
    }

    /// Whether the product has a synced batch, not confirmed gone, recalled or expiring on or
    /// before `soon`; the estimate (`presumed_gone`) is ignored (SAF-1, Q-190, Q-224).
    fn batch_question(&self, product_id: i64, soon: &str) -> Result<bool, Error> {
        Ok(self.db.conn.query_row(
            "SELECT EXISTS (SELECT 1 FROM batches WHERE product_id = ?1 AND confirmed_gone = 0 AND (recalled = 1 OR expiry <= ?2))",
            params![product_id, soon],
            |r| r.get(0),
        )?)
    }

    /// The product's batches not confirmed gone, soonest expiry first, for the counter's pick
    /// (SAF-1, Q-204). Expired and recalled ones are listed but cannot be sold.
    pub fn batches_for_pick(&self, product_id: i64) -> Result<Vec<PickBatch>, Error> {
        let (today, soon) = self.expiry_dates()?;
        let mut stmt = self.db.conn.prepare(
            "SELECT batch_id, number, expiry, printed_mrp_paisa FROM batches
             WHERE product_id = ?1 AND confirmed_gone = 0 ORDER BY expiry, batch_id",
        )?;
        let rows = stmt.query_map(params![product_id], |r| {
            Ok((
                r.get::<_, i64>(0)?,
                r.get::<_, String>(1)?,
                r.get::<_, String>(2)?,
                r.get::<_, i64>(3)?,
            ))
        })?;
        let mut list = Vec::new();
        for row in rows {
            let (batch_id, number, expiry, printed_mrp_paisa) = row?;
            let expired = expiry.as_str() < today.as_str();
            list.push(PickBatch {
                recalled: self.is_recalled(product_id, &number)?,
                batch_id,
                expiring: !expired && expiry.as_str() <= soon.as_str(),
                expired,
                number,
                expiry,
                printed_mrp_paisa,
            });
        }
        Ok(list)
    }

    /// The batch a line is sold with, and its printed MRP when the counter knows the batch.
    /// Refuses a missing answer to the batch question, and a recalled or expired batch (SAF-1,
    /// Q-190, Q-224).
    fn line_batch(
        &self,
        product_id: i64,
        batch: Option<&LineBatch>,
    ) -> Result<Option<(SentBatch, Option<i64>)>, Error> {
        let (today, soon) = self.expiry_dates()?;
        let known = |sql: &str, p: &[&dyn rusqlite::ToSql]| {
            self.db
                .conn
                .query_row(sql, p, |r| {
                    Ok((
                        r.get::<_, i64>(0)?,
                        r.get::<_, String>(1)?,
                        r.get::<_, String>(2)?,
                        r.get::<_, i64>(3)?,
                    ))
                })
                .optional()
        };
        let sent = match batch {
            None => {
                if self.batch_question(product_id, &soon)? {
                    return Err(Error::BatchRequired {
                        product_ids: vec![product_id],
                    });
                }
                return Ok(None);
            }
            Some(LineBatch::NotListed) => return Ok(None),
            Some(LineBatch::Picked { batch_id }) => {
                let (id, number, expiry, mrp) = known(
                    "SELECT batch_id, number, expiry, printed_mrp_paisa FROM batches WHERE batch_id = ?1 AND product_id = ?2",
                    &[batch_id, &product_id],
                )?
                .ok_or_else(|| Error::Invalid(format!("batch {batch_id} is not a batch of this product")))?;
                (
                    SentBatch {
                        json: json!({ "batch_id": id }),
                        source: "picked",
                        number,
                        expiry,
                    },
                    Some(mrp),
                )
            }
            Some(LineBatch::Scanned { number, expiry } | LineBatch::Typed { number, expiry }) => {
                let source = if matches!(batch, Some(LineBatch::Typed { .. })) {
                    "picked"
                } else {
                    "scanned"
                };
                let number = number.trim();
                if number.is_empty() || clock::parse_date(expiry).is_none() {
                    return Err(Error::Invalid(
                        "a batch needs a number and an expiry date".into(),
                    ));
                }
                match known(
                    "SELECT batch_id, number, expiry, printed_mrp_paisa FROM batches
                     WHERE product_id = ?1 AND number = ?2 AND expiry = ?3 ORDER BY batch_id LIMIT 1",
                    &[&product_id, &number, expiry],
                )? {
                    Some((id, number, expiry, mrp)) => (
                        SentBatch { json: json!({ "batch_id": id }), source, number, expiry },
                        Some(mrp),
                    ),
                    None => (
                        SentBatch {
                            json: json!({ "number": number, "expiry": expiry }),
                            source,
                            number: number.to_string(),
                            expiry: expiry.clone(),
                        },
                        None,
                    ),
                }
            }
        };
        if self.is_recalled(product_id, &sent.0.number)? {
            return Err(Error::RecalledBatch {
                product_ids: vec![product_id],
            });
        }
        if sent.0.expiry.as_str() < today.as_str() {
            return Err(Error::ExpiredBatch {
                product_ids: vec![product_id],
            });
        }
        Ok(Some(sent))
    }

    /// The lines of a bill that take a counted product's saleable stock below zero, in bill
    /// order (STK-5, Q-194). An uncounted product's quantity is unknown: never beyond (STK-7).
    fn lines_beyond_stock(&self, lines: &[PricedLine]) -> Result<Vec<usize>, Error> {
        let mut left: HashMap<i64, Option<i64>> = HashMap::new();
        let mut beyond = Vec::new();
        for (i, l) in lines.iter().enumerate() {
            let units = match left.entry(l.product_id) {
                Entry::Occupied(known) => known.into_mut(),
                Entry::Vacant(slot) => {
                    let counted: bool = self
                        .db
                        .conn
                        .query_row(
                            "SELECT counted FROM stock WHERE product_id = ?1 AND stock_state = 'saleable'",
                            params![l.product_id],
                            |r| r.get(0),
                        )
                        .optional()?
                        .unwrap_or(false);
                    slot.insert(if counted {
                        Some(self.stock(l.product_id)?)
                    } else {
                        None
                    })
                }
            };
            if let Some(units) = units {
                *units -= l.quantity;
                if *units < 0 {
                    beyond.push(i);
                }
            }
        }
        Ok(beyond)
    }

    /// Whether a sale beyond counted stock is refused: only online, with the store's
    /// sell-through off (STK-5, Q-194). Offline the counter cannot know, so the server flags it.
    fn refuses_beyond_stock(&self) -> Result<bool, Error> {
        Ok(self.db.meta("online")?.as_deref() == Some("1")
            && self.db.meta("sell_through")?.as_deref() != Some("1"))
    }

    /// Saved saleable stock in base units: the server's snapshot, less this device's own
    /// sales above its posted-through mark for their epoch (sync-api.yaml getState).
    pub fn stock(&self, product_id: i64) -> Result<i64, Error> {
        let device_id = self.identity()?.map(|i| i.device_id).unwrap_or(0);
        let snapshot: i64 = self
            .db
            .conn
            .query_row(
                "SELECT quantity_base_units FROM stock WHERE product_id = ?1 AND stock_state = 'saleable'",
                params![product_id],
                |r| r.get(0),
            )
            .optional()?
            .unwrap_or(0);
        let unposted: i64 = self.db.conn.query_row(
            "SELECT coalesce(sum(l.quantity_base_units), 0)
             FROM document_lines l
             JOIN documents d ON d.doc_id = l.doc_id
             LEFT JOIN posted_through t ON t.device_id = ?2 AND t.install_epoch = d.install_epoch
             WHERE l.product_id = ?1 AND d.device_sequence > coalesce(t.device_sequence, 0)",
            params![product_id, device_id],
            |r| r.get(0),
        )?;
        Ok(snapshot - unposted)
    }

    /// Builds, signs and saves the sale in one committed, fully synced transaction, then prints
    /// it (SYN-2). A sale that cannot be saved is not completed and prints nothing; a print
    /// failure leaves the saved sale in place. Never calls the transport.
    ///
    /// Tenders are recorded as entered, a reference required for card and wallets (ACC-4).
    /// Udhaar needs a customer and is refused beyond the cached credit limit, counting the
    /// device's own unposted udhaar; a customer created offline has a limit of 0 (SYN-1, Q-008,
    /// Q-021). Refusals save nothing.
    ///
    /// Refused while the POS is locked (SYN-7) or after the lease lapsed (SYN-4). The saved bill
    /// is appended to the journal before it prints; a journal failure never blocks it (SYN-2).
    pub fn complete_sale(&mut self, sale: &SaleInput) -> Result<CompletedSale, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;
        self.admit_new_document()?;

        if sale.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        let line_count = sale.lines.len() + sale.provisional_lines.len();
        if line_count == 0 || line_count > 500 {
            return Err(Error::Invalid("a sale has 1 to 500 lines".into()));
        }
        // Cash is rounded down to the whole rupee, so a bill never goes above its MRP (ACC-4, Q-268).
        if !(-99..=0).contains(&sale.cash_rounding_paisa) {
            return Err(Error::Invalid("cash rounding out of range".into()));
        }
        if sale.exchange.is_some() {
            if !sale.provisional_lines.is_empty() {
                return Err(Error::Invalid(
                    "an exchange has no items outside the catalog".into(),
                ));
            }
            return self.complete_exchange(&identity, &signing, sale);
        }
        let name_only = sale
            .provisional_lines
            .iter()
            .filter(|l| l.scan_code.is_none())
            .count() as i64;
        let bill_name = match sale.bill_name.as_deref().map(str::trim) {
            None | Some("") => None,
            Some(name) if name.chars().count() > MAX_BILL_NAME_CHARS => {
                return Err(Error::Invalid(format!(
                    "a name on the bill is at most {MAX_BILL_NAME_CHARS} characters"
                )))
            }
            Some(name) => Some(name.to_string()),
        };
        let (lines, discount, promo) = self.priced_bill(sale)?;
        let total_paisa = lines
            .iter()
            .try_fold(0i64, |sum, l| {
                sum.checked_add(l.amount_paisa - l.discount_paisa)
            })
            .and_then(|sum| sum.checked_add(sale.cash_rounding_paisa))
            .filter(|t| (0..=MAX_MONEY).contains(t))
            .ok_or_else(|| Error::Invalid("bill total out of range".into()))?;

        let tenders = tenders_for(&sale.tenders, total_paisa)?;
        check_rounding(sale.cash_rounding_paisa, &tenders)?;
        let sale_customer = sale.customer.as_ref().map(|c| self.linked(c)).transpose()?;
        let customer = sale_customer.as_ref().map(customer_json).transpose()?;
        let udhaar: i64 = tenders
            .iter()
            .filter(|t| t.method == "udhaar")
            .map(|t| t.amount_paisa)
            .sum();
        let udhaar_customer = if udhaar > 0 {
            match &sale_customer {
                None => return Err(Error::Invalid("udhaar needs a customer".into())),
                Some(CustomerInput::New { .. }) => {
                    return Err(Error::Invalid(
                        "a new customer has a credit limit of 0".into(),
                    ))
                }
                Some(CustomerInput::Existing { customer_id }) => {
                    self.check_credit(&identity, *customer_id, udhaar)?;
                    Some(*customer_id)
                }
            }
        } else {
            None
        };

        let beyond = self.lines_beyond_stock(&lines)?;
        let override_id = sale.stock_override_approval_id.as_deref();
        if !beyond.is_empty() && override_id.is_none() && self.refuses_beyond_stock()? {
            let mut product_ids: Vec<i64> = beyond.iter().map(|&i| lines[i].product_id).collect();
            product_ids.dedup();
            let products = product_ids
                .into_iter()
                .map(|id| Ok((id, self.stock(id)?)))
                .collect::<Result<_, Error>>()?;
            return Err(Error::NotEnoughStock { products });
        }
        // Since schema version 2 a line beyond stock names the override approval (Q-198).
        let body_lines: Vec<Value> = lines
            .iter()
            .enumerate()
            .map(|(i, l)| {
                let mut line = sale_line_json(l);
                line["approval_ref"] = match override_id {
                    Some(id) if beyond.contains(&i) => json!(id),
                    _ => Value::Null,
                };
                line
            })
            .collect();
        let tender_json: Vec<Value> = tenders.iter().map(tender_json).collect();
        let mut body = json!({
            "cashier_user_id": sale.cashier_user_id,
            "lines": body_lines,
            "tenders": tender_json,
            "cash_rounding_paisa": sale.cash_rounding_paisa,
            "total_paisa": total_paisa,
        });
        if let Some(customer) = customer {
            body["customer"] = customer;
        }
        if let Some(name) = &bill_name {
            body["bill_name"] = json!(name);
        }
        if let Some(code) = &promo {
            body["promo_code"] = json!(code.code);
        }

        let saved = self.save_document(
            &identity,
            &signing,
            ("sale", SALE_SCHEMA_VERSION),
            true,
            |_, _| Ok(body),
            |tx, doc_id, shift| {
                // Name-only items: at most 5 a shift, checked in the save's transaction (CAT-3, Q-214).
                if name_only > 0 {
                    let sold: i64 = tx.query_row(
                        "SELECT name_only_count FROM shifts WHERE shift_id = ?1",
                        params![shift.shift_id],
                        |r| r.get(0),
                    )?;
                    if sold + name_only > NAME_ONLY_PER_SHIFT {
                        return Err(Error::NameOnlyCapReached {
                            left: (NAME_ONLY_PER_SHIFT - sold).max(0),
                        });
                    }
                    tx.execute(
                        "UPDATE shifts SET name_only_count = name_only_count + ?2 WHERE shift_id = ?1",
                        params![shift.shift_id, name_only],
                    )?;
                }
                // A provisional line has no product: it moves no local stock (CAT-3).
                for l in lines.iter().filter(|l| l.provisional.is_none()) {
                    tx.execute(
                        "INSERT INTO document_lines (doc_id, line_id, product_id, quantity_base_units) VALUES (?1, ?2, ?3, ?4)",
                        params![doc_id, l.line_id, l.product_id, l.quantity],
                    )?;
                }
                if let Some(customer_id) = udhaar_customer {
                    tx.execute(
                        "INSERT INTO document_udhaar (doc_id, customer_id, amount_paisa) VALUES (?1, ?2, ?3)",
                        params![doc_id, customer_id, udhaar],
                    )?;
                }
                // The bill can be returned against at once, before it syncs (RET-1, Q-162).
                let bill_customer = match &sale_customer {
                    Some(CustomerInput::Existing { customer_id }) => Some(*customer_id),
                    _ => None,
                };
                record_own_bill(tx, identity.device_id, doc_id, (bill_customer, total_paisa, udhaar), &lines)?;
                tx.execute(
                    "UPDATE shifts SET sale_count = sale_count + 1 WHERE shift_id = ?1",
                    params![shift.shift_id],
                )?;
                for t in &tenders {
                    tx.execute(
                        "INSERT INTO shift_tenders (shift_id, method, amount_paisa) VALUES (?1, ?2, ?3)
                         ON CONFLICT (shift_id, method) DO UPDATE SET amount_paisa = amount_paisa + excluded.amount_paisa",
                        params![shift.shift_id, t.method, t.amount_paisa],
                    )?;
                }
                Ok(())
            },
        )?;

        self.lock.set_dispenser(None);
        self.confirmed_substitutes.clear();
        // Written after the commit and before printing (SYN-2, Q-077).
        self.journal(&journal::Entry {
            doc_id: &saved.doc_id,
            receipt_number: &saved.receipt_number,
            business_date: &saved.shift.business_date,
            bytes: &saved.bytes,
            signature: &saved.signature,
        })?;

        // The receipt carries the shift's business date (the confirmed date, SYN-8).
        let receipt = Receipt {
            receipt_number: saved.receipt_number.clone(),
            business_date: saved.shift.business_date.clone(),
            time: saved
                .occurred_at
                .get(11..16)
                .unwrap_or_default()
                .to_string(),
            lines: lines
                .iter()
                .map(|l| ReceiptLine {
                    name: l.name.clone(),
                    quantity_base_units: l.quantity,
                    amount_paisa: l.amount_paisa,
                    batch: l.printed_batch(),
                })
                .collect(),
            discount_paisa: discount,
            rounding_paisa: sale.cash_rounding_paisa,
            total_paisa,
            bill_name,
            promo_code: promo.map(|code| code.code),
        };
        let printed = self.printer.print(&printer::escpos(&receipt, true)).is_ok();

        Ok(CompletedSale {
            doc_id: saved.doc_id,
            receipt_number: saved.receipt_number,
            install_epoch: saved.install_epoch,
            device_sequence: saved.device_sequence,
            total_paisa,
            printed,
            shift_opened: saved.shift_opened,
        })
    }

    /// The sale documents held on this device, newest first by device sequence (SYN-5, SYN-8).
    pub fn bills(&self) -> Result<Vec<Bill>, Error> {
        let mut bills = Vec::new();
        for doc in self.db.held_documents()?.into_iter().rev() {
            let Some(kind) = document_kind(&doc) else {
                continue;
            };
            let json: Value = serde_json::from_slice(&doc.bytes)?;
            let body = &json["body"];
            let mut methods: Vec<String> = Vec::new();
            for t in list(body, "tenders") {
                let method = string(t, "method")?;
                if !methods.contains(&method) {
                    methods.push(method);
                }
            }
            let cashier_name = match body.get("cashier_user_id").and_then(Value::as_i64) {
                Some(user_id) => self
                    .db
                    .conn
                    .query_row(
                        "SELECT name FROM cashiers WHERE user_id = ?1",
                        params![user_id],
                        |r| r.get(0),
                    )
                    .optional()?,
                None => None,
            };
            bills.push(Bill {
                doc_id: doc.doc_id,
                receipt_number: doc.receipt_number,
                device_sequence: doc.device_sequence,
                occurred_at: string(&json, "occurred_at")?,
                business_date: string(&json, "business_date")?,
                total_paisa: int(body, "total_paisa")?,
                synced: doc.acknowledged,
                customer_name: self.bill_customer_name(&body["customer"])?,
                item_count: (list(body, "lines").count()
                    + list(body, "returned_lines").count()
                    + list(body, "new_lines").count()) as i64,
                methods,
                cashier_name,
                customer_id: self.bill_customer_id(&body["customer"])?,
                against_receipt_number: original_receipt(body),
                kind,
            });
        }
        Ok(bills)
    }

    /// A sale document's customer by server ID: the existing customer, or a customer created
    /// here once linked; None for a walk-in or a customer not yet linked.
    fn bill_customer_id(&self, customer: &Value) -> Result<Option<i64>, Error> {
        if let Some(customer_id) = customer.get("customer_id").and_then(Value::as_i64) {
            return Ok(Some(customer_id));
        }
        let Some(client_uuid) = customer.get("client_uuid").and_then(Value::as_str) else {
            return Ok(None);
        };
        Ok(self
            .db
            .conn
            .query_row(
                "SELECT customer_id FROM local_customers WHERE client_uuid = ?1",
                params![client_uuid],
                |r| r.get::<_, Option<i64>>(0),
            )
            .optional()?
            .flatten())
    }

    /// The name of a sale document's customer: inline for one created on a device, else the
    /// cached customer's (synced, or created here and since linked). None for a walk-in.
    fn bill_customer_name(&self, customer: &Value) -> Result<Option<String>, Error> {
        if let Some(name) = customer.get("name").and_then(Value::as_str) {
            return Ok(Some(name.to_string()));
        }
        let Some(customer_id) = customer.get("customer_id").and_then(Value::as_i64) else {
            return Ok(None);
        };
        let synced: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT name FROM credit_limits WHERE customer_id = ?1 AND name <> ''",
                params![customer_id],
                |r| r.get(0),
            )
            .optional()?;
        if synced.is_some() {
            return Ok(synced);
        }
        Ok(self
            .db
            .conn
            .query_row(
                "SELECT name FROM local_customers WHERE customer_id = ?1",
                params![customer_id],
                |r| r.get(0),
            )
            .optional()?)
    }

    /// One held bill from its stored document, for the Bills screen (Q-137). Never calls the
    /// transport.
    pub fn bill_detail(&self, doc_id: &str) -> Result<BillDetail, Error> {
        let doc = self
            .db
            .held_documents()?
            .into_iter()
            .find(|d| d.doc_id == doc_id && document_kind(d).is_some())
            .ok_or_else(|| Error::Invalid(format!("this counter holds no bill {doc_id}")))?;
        let kind = document_kind(&doc).unwrap_or_default();
        let json: Value = serde_json::from_slice(&doc.bytes)?;
        let body = &json["body"];
        let mut lines = Vec::new();
        let mut discount_paisa = 0;
        // A sale's lines, or the new lines of an exchange.
        for l in list(body, "lines").chain(list(body, "new_lines")) {
            let line_discount = int(l, "discount_paisa")?;
            discount_paisa += line_discount;
            lines.push(BillDetailLine {
                name: self.sold_item_name(&l["item"])?,
                quantity_base_units: int(l, "quantity_base_units")?,
                pack_units: int(l, "pack_units")?,
                amount_paisa: int(l, "line_amount_paisa")?,
                discount_paisa: line_discount,
            });
        }
        let mut tenders = Vec::new();
        for t in list(body, "tenders") {
            tenders.push(TenderTotal {
                method: string(t, "method")?,
                amount_paisa: int(t, "amount_paisa")?,
            });
        }
        let mut returned_lines = Vec::new();
        for l in list(body, "returned_lines") {
            let product_id = int(l, "product_id")?;
            returned_lines.push(BillDetailLine {
                name: self.product_name(product_id)?,
                quantity_base_units: int(l, "quantity_base_units")?,
                pack_units: 1,
                amount_paisa: -int(l, "refund_paisa")?,
                discount_paisa: 0,
            });
        }
        let history = self.bill_history(&doc.doc_id, &doc.receipt_number)?;
        Ok(BillDetail {
            doc_id: doc.doc_id,
            receipt_number: doc.receipt_number,
            occurred_at: string(&json, "occurred_at")?,
            business_date: string(&json, "business_date")?,
            lines,
            discount_paisa,
            cash_rounding_paisa: body
                .get("cash_rounding_paisa")
                .and_then(Value::as_i64)
                .unwrap_or(0),
            tenders,
            total_paisa: int(body, "total_paisa")?,
            against_receipt_number: original_receipt(body),
            kind,
            returned_lines,
            history,
        })
    }

    /// The name of a sale line's item as sent: the catalog product's, or for a provisional item
    /// the name entered, else its scan code, as the first receipt shows it (CAT-3).
    fn sold_item_name(&self, item: &Value) -> Result<String, Error> {
        if item.get("kind").and_then(Value::as_str) == Some("provisional") {
            return if item.get("name").is_some() {
                string(item, "name")
            } else {
                string(item, "scan_code")
            };
        }
        self.product_name(int(item, "product_id")?)
    }

    fn product_name(&self, product_id: i64) -> Result<String, Error> {
        let name: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT name FROM products WHERE id = ?1",
                params![product_id],
                |r| r.get(0),
            )
            .optional()?;
        Ok(name.unwrap_or_else(|| format!("Product {product_id}")))
    }

    /// This counter's returns, exchanges, cancellations and voids against a bill it holds, oldest
    /// first, then one "elsewhere" entry with the units the server says other counters took back
    /// (Q-165, Q-169).
    fn bill_history(&self, doc_id: &str, receipt_number: &str) -> Result<Vec<BillEvent>, Error> {
        let mut history = Vec::new();
        let mut own_units = 0;
        for doc in self.db.held_documents()? {
            let Some(kind) = document_kind(&doc) else {
                continue;
            };
            if kind == "sale" {
                continue;
            }
            let json: Value = serde_json::from_slice(&doc.bytes)?;
            let body = &json["body"];
            let original = &body["original"];
            if original.get("sale_doc_id").and_then(Value::as_str) != Some(doc_id)
                || original.get("receipt_number").and_then(Value::as_str) != Some(receipt_number)
            {
                continue;
            }
            let (units, amount) = if doc.doc_type == "return" {
                let units = list(body, "returned_lines")
                    .map(|l| int(l, "quantity_base_units"))
                    .sum::<Result<i64, Error>>()?;
                let refund = list(body, "returned_lines")
                    .map(|l| int(l, "refund_paisa"))
                    .sum::<Result<i64, Error>>()?;
                own_units += units;
                (units, -refund)
            } else {
                let units: i64 = self.db.conn.query_row(
                    "SELECT coalesce(-sum(quantity_base_units), 0) FROM document_lines WHERE doc_id = ?1",
                    params![doc.doc_id],
                    |r| r.get(0),
                )?;
                (units, int(body, "total_paisa")?)
            };
            history.push(BillEvent {
                kind,
                doc_id: Some(doc.doc_id.clone()),
                receipt_number: Some(doc.receipt_number.clone()),
                occurred_at: Some(string(&json, "occurred_at")?),
                units,
                amount_paisa: amount,
            });
        }
        // Units back on the server or here, less this counter's own returns.
        let reversed = history
            .iter()
            .any(|h| h.kind == "cancel" || h.kind == "void");
        if let (false, Some(found)) = (reversed, self.find_bill(receipt_number)?) {
            let back: i64 = found
                .lines
                .iter()
                .map(|l| l.quantity_base_units - l.remaining_base_units)
                .sum();
            let elsewhere = back - own_units;
            if elsewhere > 0 {
                history.push(BillEvent {
                    kind: "elsewhere".into(),
                    doc_id: None,
                    receipt_number: None,
                    occurred_at: None,
                    units: elsewhere,
                    amount_paisa: 0,
                });
            }
        }
        Ok(history)
    }

    /// The open shift's sales by method, pay-outs and the cash expected in the drawer so far
    /// (float + cash tenders - pay-outs, as the closing computes it); None with no open shift
    /// (Q-137).
    pub fn shift_summary(&self) -> Result<Option<ShiftSummary>, Error> {
        let tx = self.db.conn.unchecked_transaction()?;
        let Some(shift) = open_shift_in(&tx)? else {
            return Ok(None);
        };
        let tender_totals = shift_tender_totals(&tx, &shift.shift_id)?;
        let khata_payment_totals = shift_khata_payment_totals(&tx, &shift.shift_id)?;
        tx.commit()?;
        let expected_cash_paisa = expected_cash(
            &shift,
            &tender_totals,
            &khata_payment_totals,
            shift.refund_total_paisa,
        )?;
        Ok(Some(ShiftSummary {
            opening_float_paisa: shift.opening_float_paisa,
            sale_count: shift.sale_count,
            tender_totals,
            payout_total_paisa: shift.payout_total_paisa,
            khata_payment_count: shift.khata_payment_count,
            khata_payment_totals,
            refund_total_paisa: shift.refund_total_paisa,
            khata_refund_total_paisa: shift.khata_refund_total_paisa,
            expected_cash_paisa,
        }))
    }

    /// The store's bill discount limit from the last sync, a whole percent; 0 until one is synced
    /// (PRM-2, Q-127).
    pub fn max_discount_percent(&self) -> Result<i64, Error> {
        Ok(self.meta_i64("max_discount_percent")?.unwrap_or(0))
    }

    /// How many sales this counter holds that the server has not acknowledged (SYN-5).
    pub fn documents_waiting(&self) -> Result<i64, Error> {
        Ok(self
            .db
            .held_documents()?
            .iter()
            .filter(|d| d.doc_type == "sale" && !d.acknowledged)
            .count() as i64)
    }

    /// Prints a held bill again from its stored document: its own receipt number, date, time,
    /// lines and total; a return, exchange, cancellation or void prints its slip again. Saves nothing, uses no sequence and never calls the transport (SYN-5).
    pub fn reprint(&mut self, doc_id: &str) -> Result<(), Error> {
        if self.lock.is_locked(self.clock.monotonic()) {
            return Err(Error::Locked);
        }
        let doc = self
            .db
            .held_documents()?
            .into_iter()
            .find(|d| d.doc_id == doc_id && document_kind(d).is_some())
            .ok_or_else(|| Error::Invalid(format!("this counter holds no bill {doc_id}")))?;
        if doc.doc_type != "sale" {
            return self.reprint_slip(&doc);
        }
        let json: Value = serde_json::from_slice(&doc.bytes)?;
        let body = &json["body"];
        let mut lines = Vec::new();
        let mut discount_paisa = 0;
        for l in list(body, "lines") {
            discount_paisa += int(l, "discount_paisa")?;
            lines.push(ReceiptLine {
                name: self.sold_item_name(&l["item"])?,
                quantity_base_units: int(l, "quantity_base_units")?,
                amount_paisa: int(l, "line_amount_paisa")?,
                batch: self.sold_batch(l)?,
            });
        }
        let receipt = Receipt {
            receipt_number: doc.receipt_number,
            business_date: string(&json, "business_date")?,
            time: string(&json, "occurred_at")?
                .get(11..16)
                .unwrap_or_default()
                .to_string(),
            lines,
            discount_paisa,
            rounding_paisa: int(body, "cash_rounding_paisa")?,
            total_paisa: int(body, "total_paisa")?,
            bill_name: body
                .get("bill_name")
                .and_then(Value::as_str)
                .map(str::to_string),
            promo_code: body
                .get("promo_code")
                .and_then(Value::as_str)
                .map(str::to_string),
        };
        self.printer
            .print(&printer::escpos(&receipt, false))
            .map_err(Error::Printer)
    }

    /// The batch of a stored line as sold: a synced batch by id, or the scanned number and
    /// expiry (SAF-1).
    fn sold_batch(&self, line: &Value) -> Result<Option<(String, String)>, Error> {
        Ok(match line.get("batch") {
            Some(b) if b.get("batch_id").is_some() => self
                .db
                .conn
                .query_row(
                    "SELECT number, expiry FROM batches WHERE batch_id = ?1",
                    params![int(b, "batch_id")?],
                    |r| Ok((r.get::<_, String>(0)?, r.get::<_, String>(1)?)),
                )
                .optional()?,
            Some(b) => Some((string(b, "number")?, string(b, "expiry")?)),
            None => None,
        })
    }

    /// Today's sales on this counter, from its own documents whether acknowledged or not: the
    /// bills of the counter's business date (Q-145), with their tenders by method (ACC-4).
    pub fn today_sales(&self) -> Result<TodaySales, Error> {
        let (_, today) = clock::local(self.clock.wall(), self.utc_offset_minutes);
        // The counter's business date: the open shift's, else the last shift's, else the local
        // date (Q-145). Bills count by their own business date, as the Bills screen does.
        let business_date: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT business_date FROM shifts ORDER BY closing_doc_id IS NULL DESC, opened_at DESC LIMIT 1",
                [],
                |r| r.get(0),
            )
            .optional()?;
        let business_date = business_date.unwrap_or(today);
        let mut bill_count = 0;
        let mut total_paisa = 0;
        let mut refund_paisa = 0;
        let mut by_method: Vec<TenderTotal> = Vec::new();
        for doc in self.db.held_documents()? {
            let Some(kind) = document_kind(&doc) else {
                continue;
            };
            let json: Value = serde_json::from_slice(&doc.bytes)?;
            if string(&json, "business_date")? != business_date {
                continue;
            }
            let body = &json["body"];
            let total = int(body, "total_paisa")?;
            // Sales and exchanges are bills; returns, cancellations and voids pay back (Q-165).
            if kind == "sale" || kind == "exchange" {
                bill_count += 1;
            } else {
                refund_paisa -= total;
            }
            total_paisa += total;
            for t in list(body, "tenders") {
                let method = string(t, "method")?;
                let amount = int(t, "amount_paisa")?;
                match by_method.iter_mut().find(|m| m.method == method) {
                    Some(m) => m.amount_paisa += amount,
                    None => by_method.push(TenderTotal {
                        method,
                        amount_paisa: amount,
                    }),
                }
            }
        }
        Ok(TodaySales {
            business_date,
            bill_count,
            total_paisa,
            refund_paisa,
            tenders: by_method,
        })
    }

    /// Records a pay-out from the till as a signed document, offline like a sale; no approval
    /// in R1 (ACC-4, SYN-1, Q-063). Never calls the transport.
    pub fn record_payout(&mut self, payout: &PayoutInput) -> Result<CompletedPayout, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;
        self.admit_new_document()?;

        if payout.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        if !(1..=MAX_MONEY).contains(&payout.amount_paisa) {
            return Err(Error::Invalid("a pay-out is at least 1 paisa".into()));
        }
        if !PAYOUT_REASONS.contains(&payout.reason.as_str()) {
            return Err(Error::Invalid(format!(
                "unknown pay-out reason {}",
                payout.reason
            )));
        }
        let note = payout.note.as_deref().filter(|n| !n.is_empty());
        if note.is_some_and(|n| n.chars().count() > 500) {
            return Err(Error::Invalid("a note is at most 500 characters".into()));
        }

        let mut body = json!({
            "cashier_user_id": payout.cashier_user_id,
            "amount_paisa": payout.amount_paisa,
            "reason": payout.reason,
            "approval_id": null,
        });
        if let Some(note) = note {
            body["note"] = json!(note);
        }
        let amount = payout.amount_paisa;

        let saved = self.save_document(
            &identity,
            &signing,
            ("payout", 1),
            true,
            |_, _| Ok(body),
            |tx, _, shift| {
                tx.execute(
                    "UPDATE shifts SET payout_total_paisa = payout_total_paisa + ?2 WHERE shift_id = ?1",
                    params![shift.shift_id, amount],
                )?;
                Ok(())
            },
        )?;

        Ok(CompletedPayout {
            doc_id: saved.doc_id,
            receipt_number: saved.receipt_number,
            device_sequence: saved.device_sequence,
            shift_id: saved.shift.shift_id,
        })
    }

    /// Records a customer paying off their khata, as a signed document, offline like a sale
    /// (ACC-1, ACC-4, SYN-1; khata_payment.schema.json; Q-158), then prints its receipt. Only a
    /// customer the server sent can pay, and never more than the balance the counter shows. Cash
    /// goes into the drawer and counts in the shift's expected cash. Never calls the transport.
    pub fn record_khata_payment(
        &mut self,
        input: &KhataPaymentInput,
    ) -> Result<CompletedKhataPayment, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;
        self.admit_new_document()?;

        if input.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        if !(1..=MAX_MONEY).contains(&input.amount_paisa) {
            return Err(Error::Invalid("Enter the payment in whole rupees.".into()));
        }
        let method = input.method.as_str();
        if !KHATA_PAYMENT_METHODS.contains(&method) {
            return Err(Error::Invalid(format!("unknown payment method {method}")));
        }
        let reference = if method == "cash" {
            None
        } else {
            match input.reference.as_deref().map(str::trim) {
                Some(r) if !r.is_empty() => Some(r.to_string()),
                _ => {
                    return Err(Error::Invalid(
                        "A card or transfer needs its payment reference.".into(),
                    ))
                }
            }
        };
        let customer: Option<(String, Option<String>)> = self
            .db
            .conn
            .query_row(
                "SELECT name, phone FROM credit_limits WHERE customer_id = ?1",
                params![input.customer_id],
                |r| Ok((r.get(0)?, r.get(1)?)),
            )
            .optional()?;
        let Some((customer_name, phone)) = customer else {
            return Err(Error::Invalid(format!(
                "customer {} is not known to this counter yet",
                input.customer_id
            )));
        };
        let shown = self.shown_balance(input.customer_id)?.unwrap_or(0);
        if input.amount_paisa > shown {
            return Err(Error::Invalid(format!(
                "The payment is more than the khata balance ({}).",
                printer::rupees(shown.max(0))
            )));
        }

        let mut tender = json!({ "method": method });
        if let Some(reference) = &reference {
            tender["reference"] = json!(reference);
        }
        let body = json!({
            "cashier_user_id": input.cashier_user_id,
            "customer_id": input.customer_id,
            "amount_paisa": input.amount_paisa,
            "tender": tender,
        });
        let (customer_id, amount) = (input.customer_id, input.amount_paisa);

        let saved = self.save_document(
            &identity,
            &signing,
            ("khata_payment", 1),
            true,
            |_, _| Ok(body),
            |tx, doc_id, shift| {
                tx.execute(
                    "INSERT INTO document_khata_payments (doc_id, customer_id, amount_paisa) VALUES (?1, ?2, ?3)",
                    params![doc_id, customer_id, amount],
                )?;
                tx.execute(
                    "UPDATE shifts SET khata_payment_count = khata_payment_count + 1 WHERE shift_id = ?1",
                    params![shift.shift_id],
                )?;
                tx.execute(
                    "INSERT INTO shift_khata_payments (shift_id, method, amount_paisa) VALUES (?1, ?2, ?3)
                     ON CONFLICT (shift_id, method) DO UPDATE SET amount_paisa = amount_paisa + excluded.amount_paisa",
                    params![shift.shift_id, method, amount],
                )?;
                Ok(())
            },
        )?;

        // Written after the commit and before printing (SYN-2, Q-077).
        self.journal(&journal::Entry {
            doc_id: &saved.doc_id,
            receipt_number: &saved.receipt_number,
            business_date: &saved.shift.business_date,
            bytes: &saved.bytes,
            signature: &saved.signature,
        })?;

        let balance_after_paisa = self.shown_balance(customer_id)?.unwrap_or(0);
        let cashier_name: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT name FROM cashiers WHERE user_id = ?1",
                params![input.cashier_user_id],
                |r| r.get(0),
            )
            .optional()?;
        let receipt = printer::KhataPaymentReceipt {
            store_name: self.store_name()?,
            receipt_number: saved.receipt_number.clone(),
            business_date: saved.shift.business_date.clone(),
            time: saved
                .occurred_at
                .get(11..16)
                .unwrap_or_default()
                .to_string(),
            customer_name,
            phone,
            amount_paisa: amount,
            method: method.to_string(),
            reference,
            balance_after_paisa,
            cashier_name,
        };
        // Cash goes into the drawer.
        let printed = self
            .printer
            .print(&printer::khata_payment_escpos(&receipt, method == "cash"))
            .is_ok();

        Ok(CompletedKhataPayment {
            doc_id: saved.doc_id,
            receipt_number: saved.receipt_number,
            device_sequence: saved.device_sequence,
            balance_after_paisa,
            printed,
        })
    }

    /// The customers the server sent, by name, for the counter's Customers screen (Q-158), with
    /// the balance the counter shows, their latest bill on this counter and the latest other name
    /// they were billed as here; with them, customers created here that no `credit_limits` item
    /// has linked yet, waiting to sync, with nothing on khata (Q-160). Never calls the transport.
    pub fn customer_rows(&self) -> Result<Vec<CustomerRow>, Error> {
        let cached: Vec<(i64, String, Option<String>, i64)> = {
            let mut stmt = self.db.conn.prepare(
                "SELECT customer_id, name, phone, limit_paisa FROM credit_limits ORDER BY name COLLATE NOCASE, customer_id",
            )?;
            let rows = stmt.query_map([], |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?, r.get(3)?)))?;
            rows.collect::<Result<_, _>>()?
        };

        // This counter's bills, newest first: the latest date and other bill name per customer.
        let mut last_bill: HashMap<i64, String> = HashMap::new();
        let mut alias: HashMap<i64, String> = HashMap::new();
        let mut waiting_last_bill: HashMap<String, String> = HashMap::new();
        for doc in self.db.held_documents()?.into_iter().rev() {
            if doc.doc_type != "sale" {
                continue;
            }
            let json: Value = serde_json::from_slice(&doc.bytes)?;
            let body = &json["body"];
            let Some(customer_id) = self.bill_customer_id(&body["customer"])? else {
                if let Some(client_uuid) =
                    body["customer"].get("client_uuid").and_then(Value::as_str)
                {
                    waiting_last_bill
                        .entry(client_uuid.to_string())
                        .or_insert_with(|| string(&json, "business_date").unwrap_or_default());
                }
                continue;
            };
            last_bill
                .entry(customer_id)
                .or_insert_with(|| string(&json, "business_date").unwrap_or_default());
            let own = cached
                .iter()
                .find(|c| c.0 == customer_id)
                .map(|c| c.1.as_str());
            if let (Some(name), Entry::Vacant(slot)) = (
                body.get("bill_name")
                    .and_then(Value::as_str)
                    .filter(|n| Some(*n) != own),
                alias.entry(customer_id),
            ) {
                slot.insert(name.to_string());
            }
        }

        let cached_phones: Vec<String> = cached
            .iter()
            .filter_map(|c| c.2.as_deref().map(phone_digits))
            .collect();
        let mut rows = Vec::with_capacity(cached.len());
        for (customer_id, name, phone, limit_paisa) in cached {
            rows.push(CustomerRow {
                customer_id: Some(customer_id),
                client_uuid: None,
                waiting_to_sync: false,
                balance_paisa: self.shown_balance(customer_id)?.unwrap_or(0),
                name,
                phone,
                limit_paisa,
                last_bill: last_bill.remove(&customer_id),
                alias: alias.remove(&customer_id),
            });
        }

        // Created here, not linked yet; one whose phone the server already sent shows only once.
        let local: Vec<(String, String, String)> = {
            let mut stmt = self.db.conn.prepare(
                "SELECT client_uuid, name, phone FROM local_customers WHERE customer_id IS NULL",
            )?;
            let rows = stmt.query_map([], |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?)))?;
            rows.collect::<Result<_, _>>()?
        };
        for (client_uuid, name, phone) in local {
            if cached_phones.contains(&phone_digits(&phone)) {
                continue;
            }
            rows.push(CustomerRow {
                customer_id: None,
                last_bill: waiting_last_bill.remove(&client_uuid),
                client_uuid: Some(client_uuid),
                waiting_to_sync: true,
                name,
                phone: Some(phone_digits(&phone)),
                limit_paisa: 0,
                balance_paisa: 0,
                alias: None,
            });
        }
        rows.sort_by(|a, b| {
            a.name
                .to_lowercase()
                .cmp(&b.name.to_lowercase())
                .then(a.customer_id.cmp(&b.customer_id))
        });
        Ok(rows)
    }

    /// Opens a shift with its opening float. At most one shift is open (SYN-6, Q-064). When the
    /// PC clock looks wrong nothing opens: `ClockConfirmationNeeded`, and the cashier confirms
    /// today's date with `open_shift_confirmed` (SYN-8, Q-081).
    pub fn open_shift(&mut self, opening_float_paisa: i64) -> Result<Shift, Error> {
        let check = self.check_clock()?;
        if check.looks_wrong {
            return Err(Error::ClockConfirmationNeeded {
                device_time: check.device_time,
            });
        }
        self.start_shift(opening_float_paisa, None)
    }

    /// Opens a shift whose business date is the date the cashier confirmed (`YYYY-MM-DD`). The
    /// date is on its documents and receipts, and the closing records the confirmation
    /// (SYN-8, Q-081).
    pub fn open_shift_confirmed(
        &mut self,
        opening_float_paisa: i64,
        confirmed_date: &str,
    ) -> Result<Shift, Error> {
        if clock::parse_date(confirmed_date).is_none() {
            return Err(Error::Invalid(
                "the confirmed date must be a date as YYYY-MM-DD".into(),
            ));
        }
        self.start_shift(opening_float_paisa, Some(confirmed_date))
    }

    fn start_shift(
        &mut self,
        opening_float_paisa: i64,
        confirmed_date: Option<&str>,
    ) -> Result<Shift, Error> {
        if !(0..=MAX_MONEY).contains(&opening_float_paisa) {
            return Err(Error::Invalid("opening float out of range".into()));
        }
        let now = self.clock.wall();
        let tx = self
            .db
            .conn
            .transaction_with_behavior(TransactionBehavior::Immediate)?;
        if open_shift_in(&tx)?.is_some() {
            return Err(Error::Invalid("a shift is already open".into()));
        }
        let shift = new_shift_in(
            &tx,
            opening_float_paisa,
            now,
            self.utc_offset_minutes,
            confirmed_date,
        )?;
        tx.commit()?;
        Ok(shift.public())
    }

    /// Whether the PC clock looks wrong (SYN-8, Q-081): earlier than the last server time; or,
    /// when a server time was seen since the shell opened, more than 10 minutes from that time
    /// plus the monotonic time since; or, after a restart, more than 14 days after the last
    /// server time. Never calls the transport; a wrong clock never blocks a sale.
    pub fn check_clock(&self) -> Result<ClockCheck, Error> {
        let wall = self.clock.wall();
        let wall_ms = clock::unix_millis(wall);
        let (device_time, device_date) = clock::local(wall, self.utc_offset_minutes);
        let looks_wrong = match self.meta_i64("last_server_time")? {
            None => false,
            Some(last) if wall_ms < last => true,
            Some(last) => match self.server_seen {
                Some((server_ms, at)) => {
                    let expected = server_ms + self.elapsed_ms(at);
                    (wall_ms - expected).abs() > CLOCK_TOLERANCE_MS
                }
                None => wall_ms - last > CLOCK_AFTER_RESTART_MS,
            },
        };
        Ok(ClockCheck {
            looks_wrong,
            device_time,
            device_date,
        })
    }

    /// The open shift, if any.
    pub fn current_shift(&self) -> Result<Option<Shift>, Error> {
        let tx = self.db.conn.unchecked_transaction()?;
        let shift = open_shift_in(&tx)?.map(|s| s.public());
        tx.commit()?;
        Ok(shift)
    }

    /// Closes the open shift with the cash counted: the closing is computed from the device's
    /// own documents in the shift (sale count, tender totals per method, pay-outs; refunds 0
    /// until returns, Q-067), signed and saved like a sale, and is final before they sync
    /// (SYN-6). Expected cash = float + cash tenders - pay-outs; variance = counted - expected.
    /// The next document opens a new shift. Never calls the transport.
    ///
    /// Saved as shift_close schema_version 4 (Q-162) with its refunds and counts, `closed_at` and the shift's
    /// `clock_confirmation` (SYN-8, Q-081). Closing always works; it is where the lease is
    /// checked, and a lease found expired lapses here (SYN-4, Q-078).
    pub fn close_shift(
        &mut self,
        cashier_user_id: i64,
        counted_cash_paisa: i64,
    ) -> Result<ShiftClosing, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;

        if cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        if !(0..=MAX_MONEY).contains(&counted_cash_paisa) {
            return Err(Error::Invalid("counted cash out of range".into()));
        }

        let (closed_at, _) = clock::local(self.clock.wall(), self.utc_offset_minutes);
        let mut closing: Option<ShiftClosing> = None;
        let saved = self.save_document(
            &identity,
            &signing,
            ("shift_close", SHIFT_CLOSE_SCHEMA_VERSION),
            false,
            |tx, shift| {
                let tender_totals = shift_tender_totals(tx, &shift.shift_id)?;
                let khata_payment_totals = shift_khata_payment_totals(tx, &shift.shift_id)?;
                let refund_total_paisa = shift.refund_total_paisa;
                let expected_cash_paisa = expected_cash(
                    shift,
                    &tender_totals,
                    &khata_payment_totals,
                    refund_total_paisa,
                )?;
                let variance_paisa = counted_cash_paisa - expected_cash_paisa;
                let body = json!({
                    "cashier_user_id": cashier_user_id,
                    "opened_at": shift.opened_at,
                    "opening_float_paisa": shift.opening_float_paisa,
                    "expected_cash_paisa": expected_cash_paisa,
                    "counted_cash_paisa": counted_cash_paisa,
                    "variance_paisa": variance_paisa,
                    "tender_totals": tender_totals
                        .iter()
                        .map(|t| json!({ "method": t.method, "amount_paisa": t.amount_paisa }))
                        .collect::<Vec<_>>(),
                    "sale_count": shift.sale_count,
                    "payout_total_paisa": shift.payout_total_paisa,
                    "refund_total_paisa": refund_total_paisa,
                    "closed_at": closed_at,
                    "clock_confirmation": match &shift.confirmation {
                        Some((device_time, confirmed_date)) => {
                            json!({ "device_time": device_time, "confirmed_date": confirmed_date })
                        }
                        None => Value::Null,
                    },
                    "khata_payment_count": shift.khata_payment_count,
                    "khata_payment_totals": khata_payment_totals
                        .iter()
                        .map(|t| json!({ "method": t.method, "amount_paisa": t.amount_paisa }))
                        .collect::<Vec<_>>(),
                    "return_count": shift.return_count,
                    "void_count": shift.void_count,
                    "cancel_count": shift.cancel_count,
                    "khata_refund_total_paisa": shift.khata_refund_total_paisa,
                });
                closing = Some(ShiftClosing {
                    doc_id: String::new(),
                    shift_id: shift.shift_id.clone(),
                    device_sequence: 0,
                    opening_float_paisa: shift.opening_float_paisa,
                    expected_cash_paisa,
                    counted_cash_paisa,
                    variance_paisa,
                    tender_totals,
                    sale_count: shift.sale_count,
                    payout_total_paisa: shift.payout_total_paisa,
                    refund_total_paisa,
                    khata_payment_count: shift.khata_payment_count,
                    khata_payment_totals,
                    return_count: shift.return_count,
                    void_count: shift.void_count,
                    cancel_count: shift.cancel_count,
                    khata_refund_total_paisa: shift.khata_refund_total_paisa,
                    printed: false,
                });
                Ok(body)
            },
            |tx, doc_id, shift| {
                tx.execute(
                    "UPDATE shifts SET closing_doc_id = ?2 WHERE shift_id = ?1",
                    params![shift.shift_id, doc_id],
                )?;
                Ok(())
            },
        )?;

        let mut closing =
            closing.ok_or_else(|| Error::Invalid("the closing was not built".into()))?;
        closing.doc_id = saved.doc_id;
        closing.device_sequence = saved.device_sequence;

        // The shift summary on the receipt printer (Q-146); a failure never undoes the closing.
        let summary = PrintedShiftSummary {
            business_date: saved.shift.business_date.clone(),
            time: closed_at.get(11..16).unwrap_or_default().to_string(),
            opening_float_paisa: closing.opening_float_paisa,
            takings: closing
                .tender_totals
                .iter()
                .map(|t| (t.method.clone(), t.amount_paisa))
                .collect(),
            sale_count: closing.sale_count,
            payout_total_paisa: closing.payout_total_paisa,
            khata_payment_count: closing.khata_payment_count,
            khata_payments: closing
                .khata_payment_totals
                .iter()
                .map(|t| (t.method.clone(), t.amount_paisa))
                .collect(),
            refund_total_paisa: closing.refund_total_paisa,
            khata_refund_total_paisa: closing.khata_refund_total_paisa,
            expected_cash_paisa: closing.expected_cash_paisa,
            counted_cash_paisa: closing.counted_cash_paisa,
            variance_paisa: closing.variance_paisa,
        };
        closing.printed = self
            .printer
            .print(&printer::shift_summary_escpos(&summary))
            .is_ok();

        self.check_lease_at_close()?;
        Ok(closing)
    }

    /// Customers whose name or phone contains `query`, ignoring case: the synced customers
    /// and this device's customers not yet linked to a server ID (SYN-1, Q-073, Q-075). A
    /// linked customer appears once, as the existing customer. Never calls the transport.
    ///
    /// A query with digits is a phone search: the customers whose phone holds those digits,
    /// spaces and dashes ignored on both sides. Any other query searches names (Q-150).
    pub fn search_customers(&self, query: &str) -> Result<Vec<CustomerSummary>, Error> {
        let needle = query.trim().to_lowercase();
        let digits = phone_digits(&needle);
        let matches = |name: &str, phone: Option<&str>| {
            if digits.is_empty() {
                name.to_lowercase().contains(&needle)
            } else {
                phone.is_some_and(|p| phone_digits(p).contains(&digits))
            }
        };
        let identity = self.identity()?;
        let mut found = Vec::new();

        let synced: Vec<(i64, String, Option<String>, i64, i64)> = {
            let mut stmt = self.db.conn.prepare(
                "SELECT customer_id, name, phone, limit_paisa, balance_paisa FROM credit_limits ORDER BY customer_id",
            )?;
            let rows = stmt.query_map([], |r| {
                Ok((r.get(0)?, r.get(1)?, r.get(2)?, r.get(3)?, r.get(4)?))
            })?;
            rows.collect::<Result<_, _>>()?
        };
        for (customer_id, name, phone, limit, balance) in synced {
            if !matches(&name, phone.as_deref()) {
                continue;
            }
            let unposted = match &identity {
                Some(identity) => self.own_unposted_udhaar(identity, customer_id)?,
                None => 0,
            };
            found.push(CustomerSummary {
                customer: CustomerInput::Existing { customer_id },
                name,
                phone,
                limit_paisa: limit,
                balance_paisa: balance,
                credit_remaining_paisa: credit_remaining(limit, balance, unposted),
            });
        }

        let local: Vec<(String, String, String)> = {
            let mut stmt = self.db.conn.prepare(
                "SELECT client_uuid, name, phone FROM local_customers WHERE customer_id IS NULL ORDER BY client_uuid",
            )?;
            let rows = stmt.query_map([], |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?)))?;
            rows.collect::<Result<_, _>>()?
        };
        for (client_uuid, name, phone) in local {
            if matches(&name, Some(&phone)) {
                found.push(new_customer_summary(client_uuid, name, phone));
            }
        }
        Ok(found)
    }

    /// Creates a customer on this device with a new client_uuid and a credit limit of 0. It
    /// travels inline with the sales it is put in until a `/sync/state` item links it to its
    /// server ID (SYN-1, ACC-1, Q-008, Q-075). Never calls the transport.
    pub fn create_customer(&mut self, name: &str, phone: &str) -> Result<CustomerSummary, Error> {
        let name = name.trim();
        // A number typed with +92 is kept as 03..., so one person has one account (Q-269).
        let as_dialled = phone_digits(phone);
        let typed: String = phone.chars().filter(char::is_ascii_digit).collect();
        let phone = if as_dialled == typed {
            phone.trim()
        } else {
            &as_dialled
        };
        if name.is_empty() || phone.is_empty() {
            return Err(Error::Invalid(
                "a new customer needs a name and a phone".into(),
            ));
        }
        let client_uuid = uuid::Uuid::now_v7().hyphenated().to_string();
        let tx = self
            .db
            .conn
            .transaction_with_behavior(TransactionBehavior::Immediate)?;
        tx.execute(
            "INSERT INTO local_customers (client_uuid, name, phone) VALUES (?1, ?2, ?3)",
            params![client_uuid, name, phone],
        )?;
        tx.commit()?;
        Ok(new_customer_summary(
            client_uuid,
            name.to_string(),
            phone.to_string(),
        ))
    }

    /// A customer created on this device and since linked to a server ID is the existing
    /// customer from then on (Q-075); any other reference is unchanged.
    fn linked(&self, customer: &CustomerInput) -> Result<CustomerInput, Error> {
        if let CustomerInput::New { client_uuid, .. } = customer {
            let linked: Option<i64> = self
                .db
                .conn
                .query_row(
                    "SELECT customer_id FROM local_customers WHERE client_uuid = ?1 AND customer_id IS NOT NULL",
                    params![client_uuid],
                    |r| r.get(0),
                )
                .optional()?;
            if let Some(customer_id) = linked {
                return Ok(CustomerInput::Existing { customer_id });
            }
        }
        Ok(customer.clone())
    }

    fn signing_key(&self) -> Result<SigningKey, Error> {
        if let Some(key) = self.signing.get() {
            return Ok(key.clone());
        }
        let seed = self
            .keys
            .get(SIGNING_KEY)
            .map_err(Error::KeyStore)?
            .ok_or(Error::NotRegistered)?;
        let seed: [u8; 32] = seed
            .get(..32)
            .and_then(|s| s.try_into().ok())
            .ok_or_else(|| Error::KeyStore("the device key is not 32 bytes".into()))?;
        Ok(self
            .signing
            .get_or_init(|| SigningKey::from_bytes(&seed))
            .clone())
    }

    /// Udhaar is allowed while the cached balance, plus the device's own udhaar not yet posted,
    /// plus this udhaar stays within the cached limit. A customer with no cached limit gets no
    /// credit (SYN-1, Q-021, Q-066).
    fn check_credit(
        &self,
        identity: &Identity,
        customer_id: i64,
        udhaar: i64,
    ) -> Result<(), Error> {
        let cached: Option<(i64, i64)> = self
            .db
            .conn
            .query_row(
                "SELECT limit_paisa, balance_paisa FROM credit_limits WHERE customer_id = ?1",
                params![customer_id],
                |r| Ok((r.get(0)?, r.get(1)?)),
            )
            .optional()?;
        let Some((limit, balance)) = cached else {
            return Err(Error::Invalid(format!(
                "no credit limit is known for customer {customer_id}"
            )));
        };
        let unposted = self.own_unposted_udhaar(identity, customer_id)?;
        if i128::from(udhaar) > credit_remaining_wide(limit, balance, unposted) {
            return Err(Error::Invalid(format!(
                "udhaar beyond the credit limit of customer {customer_id}"
            )));
        }
        Ok(())
    }

    /// The device's own udhaar for the customer in documents above the posted-through mark,
    /// less its own khata payments there, not yet in the cached balance (SYN-1, Q-066, Q-158).
    fn own_unposted_udhaar(&self, identity: &Identity, customer_id: i64) -> Result<i64, Error> {
        Ok(self.db.conn.query_row(
            "SELECT coalesce(sum(u.amount_paisa), 0)
             FROM (SELECT doc_id, amount_paisa FROM document_udhaar WHERE customer_id = ?1
                   UNION ALL
                   SELECT doc_id, -amount_paisa FROM document_khata_payments WHERE customer_id = ?1) u
             JOIN documents d ON d.doc_id = u.doc_id
             LEFT JOIN posted_through t ON t.device_id = ?2 AND t.install_epoch = d.install_epoch
             WHERE d.device_sequence > coalesce(t.device_sequence, 0)",
            params![customer_id, identity.device_id],
            |r| r.get(0),
        )?)
    }

    /// The khata balance the counter shows for a customer the server sent: the cached balance
    /// plus this counter's unposted udhaar, less its unposted khata payments (Q-158). None for a
    /// customer not in `credit_limits`.
    fn shown_balance(&self, customer_id: i64) -> Result<Option<i64>, Error> {
        let cached: Option<i64> = self
            .db
            .conn
            .query_row(
                "SELECT balance_paisa FROM credit_limits WHERE customer_id = ?1",
                params![customer_id],
                |r| r.get(0),
            )
            .optional()?;
        let Some(balance) = cached else {
            return Ok(None);
        };
        let unposted = match self.identity()? {
            Some(identity) => self.own_unposted_udhaar(&identity, customer_id)?,
            None => 0,
        };
        Ok(Some(balance.saturating_add(unposted)))
    }

    /// Builds, signs and saves one document in a single committed, fully synced transaction
    /// (SYN-2): the next device sequence, the open shift (opened with a float of 0 when none is
    /// open and `open_if_none`, Q-064) and its business date, then `after` for the document's
    /// own rows. These bytes are kept and re-sent unchanged forever (TXN-2).
    fn save_document<B, A>(
        &mut self,
        identity: &Identity,
        signing: &SigningKey,
        (doc_type, schema_version): (&str, i64),
        open_if_none: bool,
        body: B,
        after: A,
    ) -> Result<Saved, Error>
    where
        B: FnOnce(&rusqlite::Transaction<'_>, &ShiftRow) -> Result<Value, Error>,
        A: FnOnce(&rusqlite::Transaction<'_>, &str, &ShiftRow) -> Result<(), Error>,
    {
        let now = self.clock.wall();
        let (occurred_at, _) = clock::local(now, self.utc_offset_minutes);
        let captured_offline = self.db.meta("online")?.as_deref() != Some("1");
        let doc_id = uuid::Uuid::now_v7().to_string();
        let epoch = identity.install_epoch;

        let tx = self
            .db
            .conn
            .transaction_with_behavior(TransactionBehavior::Immediate)?;

        let open = open_shift_in(&tx)?;
        let shift_opened = open.is_none();
        let shift = match open {
            Some(shift) => shift,
            // Selling never waits for a clock confirmation (SYN-8).
            None if open_if_none => new_shift_in(&tx, 0, now, self.utc_offset_minutes, None)?,
            None => return Err(Error::Invalid("no shift is open".into())),
        };

        let sequence: i64 = tx
            .query_row(
                "SELECT last_sequence FROM sequences WHERE install_epoch = ?1",
                params![epoch],
                |r| r.get(0),
            )
            .optional()?
            .unwrap_or(0)
            + 1;
        let receipt_number = format!(
            "{}-{}-E{}-{:06}",
            identity.branch_code, identity.device_code, epoch, sequence
        );

        let document = json!({
            "doc_id": doc_id,
            "doc_type": doc_type,
            "schema_version": schema_version,
            "install_epoch": epoch,
            "device_sequence": sequence,
            "receipt_number": receipt_number,
            "captured_offline": captured_offline,
            "occurred_at": occurred_at,
            "business_date": shift.business_date,
            "shift_id": shift.shift_id,
            "body": body(&tx, &shift)?,
        });
        let bytes = serde_json::to_vec(&document)?;
        let signature = signing.sign(&bytes).to_bytes().to_vec();

        tx.execute(
            "INSERT INTO documents (doc_id, install_epoch, device_sequence, receipt_number, doc_type, schema_version, bytes, signature, saved_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9)",
            params![doc_id, epoch, sequence, receipt_number, doc_type, schema_version, bytes, signature, clock::unix_seconds(now)],
        )?;
        after(&tx, &doc_id, &shift)?;
        tx.execute(
            "INSERT INTO sequences (install_epoch, last_sequence) VALUES (?1, ?2)
             ON CONFLICT (install_epoch) DO UPDATE SET last_sequence = excluded.last_sequence",
            params![epoch, sequence],
        )?;
        // The copy from before the last update no longer holds every document (SYN-9).
        crate::db::mark_saved_after_update(&self.db_path)?;
        // synchronous = FULL: the commit is on disk when this returns.
        tx.commit()?;

        Ok(Saved {
            doc_id,
            receipt_number,
            install_epoch: epoch,
            device_sequence: sequence,
            occurred_at,
            shift,
            shift_opened,
            bytes,
            signature,
        })
    }

    /// The bill's lines priced, with the typed bill discount and the promo spread over them;
    /// returns the lines, the whole discount and the promo applied (PRM-2, Q-127, Q-129).
    fn priced_bill(
        &self,
        sale: &SaleInput,
    ) -> Result<(Vec<PricedLine>, i64, Option<PromoCode>), Error> {
        let promo = sale
            .promo_code
            .as_deref()
            .map(|code| self.promo_for(code))
            .transpose()?;
        let mut lines = sale
            .lines
            .iter()
            .map(|l| self.price(l))
            .collect::<Result<Vec<_>, _>>()?;
        for item in &sale.provisional_lines {
            lines.push(self.price_provisional(item)?);
        }
        self.capture(sale, &mut lines)?;
        // A provisional item is sold at the MRP entered: no share of the bill discount or promo
        // (CAT-3, Q-214), so they apply to the catalog lines only.
        let subtotal = lines
            .iter()
            .filter(|l| l.provisional.is_none())
            .try_fold(0i64, |sum, l| sum.checked_add(l.amount_paisa))
            .ok_or_else(|| Error::Invalid("bill total out of range".into()))?;
        let discount = bill_discount_paisa(
            sale.bill_discount.as_ref(),
            subtotal,
            self.max_discount_percent()?,
        )?;
        // The promo comes after the typed discount and is spread with it; the store's limit
        // checks the typed discount only (PRM-2, Q-129, Q-150).
        let promo_off = promo
            .as_ref()
            .map_or(0, |code| promo_paisa(code, subtotal - discount));
        let discount = discount + promo_off;
        let amounts: Vec<i64> = lines
            .iter()
            .map(|l| {
                if l.provisional.is_some() {
                    0
                } else {
                    l.amount_paisa
                }
            })
            .collect();
        for (line, share) in lines.iter_mut().zip(spread_discount(&amounts, discount)) {
            line.discount_paisa = share;
        }
        Ok((lines, discount, promo))
    }

    /// Price of one line. The pack MRP is a known batch's printed MRP, else the lowest MRP that
    /// may be on hand, prorated from the product's largest pack (STK-2, Q-060, Q-061); the pack price is the branch price, never
    /// above that MRP; the amount is rounded down once for the line (SAF-2, Q-059).
    fn price(&self, line: &SaleLineInput) -> Result<PricedLine, Error> {
        if line.quantity_base_units < 1 || line.quantity_base_units > MAX_QUANTITY {
            return Err(Error::Invalid(format!(
                "quantity must be 1 to {MAX_QUANTITY} base units"
            )));
        }
        let sql = format!(
            "SELECT k.product_id, p.name, k.conversion_version, k.pack_units, {MRP_SQL}, pp.selling_price_paisa, k.reference_mrp_paisa, p.capture_level, {CONTROLLED_SQL}
             FROM packs k JOIN products p ON p.id = k.product_id
             LEFT JOIN pack_prices pp ON pp.pack_id = k.id
             WHERE k.id = ?1"
        );
        let row = self
            .db
            .conn
            .query_row(&sql, params![line.pack_id], |r| {
                Ok((
                    r.get::<_, i64>(0)?,
                    r.get::<_, String>(1)?,
                    r.get::<_, i64>(2)?,
                    r.get::<_, i64>(3)?,
                    r.get::<_, Option<i64>>(4)?,
                    r.get::<_, i64>(5)?,
                    r.get::<_, Option<i64>>(6)?,
                    r.get::<_, Option<i64>>(7)?,
                    r.get::<_, i64>(8)?,
                    r.get::<_, String>(9)?,
                    r.get::<_, bool>(10)?,
                ))
            })
            .optional()?
            .ok_or(Error::UnknownPack(line.pack_id))?;
        let (
            product_id,
            name,
            conversion_version,
            pack_units,
            shelf_mrp,
            largest,
            reference,
            branch_price,
            pack_reference,
            capture_level,
            controlled,
        ) = row;
        let chosen = self.line_batch(product_id, line.batch.as_ref())?;
        // A known batch's own printed MRP is authoritative (CAT-1, STK-2), prorated (Q-061).
        let mrp = match chosen.as_ref().and_then(|(_, mrp)| *mrp) {
            Some(batch_mrp) => {
                pack_mrp(Some(batch_mrp), pack_units, largest, None, pack_reference)?
            }
            None => pack_mrp(shelf_mrp, pack_units, largest, reference, pack_reference)?,
        };
        let price = pack_price(branch_price, mrp);
        let amount = line_amount_paisa(line.quantity_base_units, price, pack_units)?;
        Ok(PricedLine {
            line_id: uuid::Uuid::now_v7().to_string(),
            product_id,
            pack_id: line.pack_id,
            name,
            conversion_version,
            quantity: line.quantity_base_units,
            pack_units,
            pack_mrp_paisa: mrp,
            pack_price_paisa: price,
            amount_paisa: amount,
            discount_paisa: 0,
            batch: chosen.map(|(sent, _)| sent),
            capture_level,
            controlled,
            rx: Value::Null,
            dispensed_by_user_id: None,
            substitution: None,
            provisional: None,
        })
    }

    /// A provisional line (CAT-3, Q-214): one piece is one base unit, at the MRP entered. A scan
    /// code a synced pack has is refused: a known scan is always sold as its product.
    fn price_provisional(&self, item: &ProvisionalLineInput) -> Result<PricedLine, Error> {
        let clean = |v: &Option<String>| {
            v.as_deref()
                .map(str::trim)
                .filter(|t| !t.is_empty())
                .map(str::to_string)
        };
        let scan_code = clean(&item.scan_code);
        let name = clean(&item.name);
        if scan_code.is_none() && name.is_none() {
            return Err(Error::Invalid(
                "an item not in the catalog needs a barcode or a name".into(),
            ));
        }
        if name.as_ref().is_some_and(|n| n.chars().count() > 120) {
            return Err(Error::Invalid(
                "an item's name is at most 120 characters".into(),
            ));
        }
        if item.quantity_base_units < 1 || item.quantity_base_units > MAX_QUANTITY {
            return Err(Error::Invalid(format!(
                "quantity must be 1 to {MAX_QUANTITY}"
            )));
        }
        if item.mrp_paisa < 0 || item.mrp_paisa > MAX_MONEY {
            return Err(Error::Invalid("MRP out of range".into()));
        }
        if let Some(code) = &scan_code {
            let known: bool = self.db.conn.query_row(
                "SELECT EXISTS (SELECT 1 FROM packs WHERE gtin = ?1)",
                params![code],
                |r| r.get(0),
            )?;
            if known {
                return Err(Error::Invalid(
                    "this barcode is a product in the catalog: scan it to sell the product".into(),
                ));
            }
        }
        let amount = line_amount_paisa(item.quantity_base_units, item.mrp_paisa, 1)?;
        Ok(PricedLine {
            line_id: uuid::Uuid::now_v7().to_string(),
            product_id: 0,
            pack_id: 0,
            name: name
                .clone()
                .or_else(|| scan_code.clone())
                .unwrap_or_default(),
            conversion_version: 1,
            quantity: item.quantity_base_units,
            pack_units: 1,
            pack_mrp_paisa: item.mrp_paisa,
            pack_price_paisa: item.mrp_paisa,
            amount_paisa: amount,
            discount_paisa: 0,
            batch: None,
            capture_level: prescriptions::ACKNOWLEDGEMENT.into(),
            controlled: false,
            rx: Value::Null,
            dispensed_by_user_id: None,
            substitution: None,
            provisional: Some(ProvisionalItem {
                client_uuid: uuid::Uuid::now_v7().to_string(),
                scan_code,
                name,
            }),
        })
    }

    /// Deletes documents acknowledged more than 14 days before `now`; unacknowledged documents
    /// are never deleted (SYN-5).
    pub fn purge_acknowledged(&mut self, now: SystemTime) -> Result<usize, Error> {
        let cutoff = clock::unix_seconds(now) - RETENTION_SECONDS;
        let tx = self.db.conn.transaction()?;
        tx.execute(
            "DELETE FROM document_lines WHERE doc_id IN
                (SELECT doc_id FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1)",
            params![cutoff],
        )?;
        tx.execute(
            "DELETE FROM document_udhaar WHERE doc_id IN
                (SELECT doc_id FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1)",
            params![cutoff],
        )?;
        for table in [
            "document_khata_payments",
            "document_returns",
            "document_reversals",
        ] {
            tx.execute(
                &format!(
                    "DELETE FROM {table} WHERE doc_id IN
                        (SELECT doc_id FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1)"
                ),
                params![cutoff],
            )?;
        }
        let purged = tx.execute(
            "DELETE FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1",
            params![cutoff],
        )?;
        tx.commit()?;
        Ok(purged)
    }

    /// `sync_shared` for a shell nobody else uses.
    pub fn sync(&mut self) -> Result<(), Error> {
        sync_through(&mut Owned(self))
    }

    /// The upload of the database key sealed to the tenant recovery public key, wanted once per
    /// install epoch, until the server answers 200 (SYN-2, Q-048). None when it is done, or while
    /// the recovery key is not known (it comes with registration and every state pull).
    fn key_backup_request(&self, identity: &Identity) -> Result<Option<HttpRequest>, Error> {
        let epoch = identity.install_epoch.to_string();
        if self.db.meta("key_backup_epoch")?.as_deref() == Some(epoch.as_str()) {
            return Ok(None);
        }
        let Some(recovery) = self.meta_key("recovery_public_key")? else {
            return Ok(None);
        };
        let database_key = self
            .keys
            .get(DATABASE_KEY)
            .map_err(Error::KeyStore)?
            .ok_or_else(|| Error::KeyStore("the database key is missing".into()))?;
        let sealed = journal::seal(&recovery, &database_key).map_err(Error::KeyStore)?;
        let body = serde_json::to_vec(&json!({ "sealed_key": URL_SAFE_NO_PAD.encode(sealed) }))?;
        Ok(Some(request(
            "POST",
            "/devices/key-backup",
            vec![],
            Some(identity.device_token.clone()),
            Some(body),
        )))
    }

    /// One batch of held documents, with the journal status (Q-077).
    fn documents_request(
        &self,
        identity: &Identity,
        batch: &[HeldDocument],
    ) -> Result<HttpRequest, Error> {
        let items: Vec<Value> = batch
            .iter()
            .map(|d| {
                json!({
                    "doc_id": d.doc_id,
                    "doc_type": d.doc_type,
                    "schema_version": d.schema_version,
                    "install_epoch": d.install_epoch,
                    "device_sequence": d.device_sequence,
                    "bytes": URL_SAFE_NO_PAD.encode(&d.bytes),
                    "signature": URL_SAFE_NO_PAD.encode(&d.signature),
                })
            })
            .collect();
        let journal = self.journal_status()?;
        let body = serde_json::to_vec(&json!({
            "documents": items,
            "journal_status": journal.status,
            "journal_status_since": journal.since,
        }))?;
        Ok(request(
            "POST",
            "/sync/documents",
            vec![],
            Some(identity.device_token.clone()),
            Some(body),
        ))
    }

    /// Marks the documents of a batch the server acknowledged.
    fn keep_acknowledged(
        &mut self,
        identity: &Identity,
        batch: &[HeldDocument],
        (status, raw): (u16, Vec<u8>),
        epoch_changed: &mut bool,
    ) -> Result<(), Error> {
        let reply = Self::ok_json(status, &raw)?;
        if self.observe_server_epoch(&reply)? {
            *epoch_changed = true;
        }
        self.renew_lease(identity, &reply)?;
        self.note_store_unpaid(&reply)?;

        let results = reply
            .get("results")
            .and_then(Value::as_array)
            .ok_or_else(|| Error::Protocol("results missing".into()))?;
        let now = clock::unix_seconds(self.clock.wall());
        // Results are in request order (sync-api.yaml DocumentResult).
        for (document, result) in batch.iter().zip(results) {
            let status = result.get("status").and_then(Value::as_str).unwrap_or("");
            let same_doc =
                result.get("doc_id").and_then(Value::as_str) == Some(document.doc_id.as_str());
            let hash = hex(&Sha256::digest(&document.bytes));
            let same_hash =
                result.pointer("/ack/sha256").and_then(Value::as_str) == Some(hash.as_str());
            // Only an acknowledgement of these exact bytes means "backed up" (TXN-1, TXN-2).
            if matches!(status, "acknowledged" | "duplicate") && same_doc && same_hash {
                self.db.conn.execute(
                    "UPDATE documents SET acknowledged_at = ?2 WHERE doc_id = ?1",
                    params![document.doc_id, now],
                )?;
            }
        }
        Ok(())
    }

    /// Keeps a `/sync/state` answer to a pull from `cursor`.
    fn keep_state(
        &mut self,
        identity: &Identity,
        cursor: Option<String>,
        (status, raw): (u16, Vec<u8>),
        epoch_changed: &mut bool,
    ) -> Result<(), Error> {
        let reply = Self::ok_json(status, &raw)?;
        // The lease key also comes with state, for a device registered before slice 7 (Q-086).
        if let Some(lease_key) = reply.get("lease_public_key").and_then(Value::as_str) {
            self.db
                .set_meta("lease_public_key", &b64_key(lease_key, "lease_public_key")?)?;
        }
        self.renew_lease(identity, &reply)?;
        self.note_store_unpaid(&reply)?;
        if let Some(recovery) = reply.get("recovery_public_key").and_then(Value::as_str) {
            self.db.set_meta(
                "recovery_public_key",
                &b64_key(recovery, "recovery_public_key")?,
            )?;
        }
        if self.observe_server_epoch(&reply)? {
            // Changes since a cursor from before a restore cannot be trusted; pull full state.
            *epoch_changed = true;
            if cursor.is_some() {
                return Ok(());
            }
        }

        let full = reply
            .get("full")
            .and_then(Value::as_bool)
            .unwrap_or(cursor.is_none());
        let next_cursor = string(&reply, "cursor")?;
        let changes = reply
            .get("changes")
            .ok_or_else(|| Error::Protocol("changes missing".into()))?;

        let tx = self.db.conn.transaction()?;
        if full {
            tx.execute_batch(
                "DELETE FROM products; DELETE FROM packs; DELETE FROM pack_prices;
                 DELETE FROM batches; DELETE FROM stock; DELETE FROM credit_limits; DELETE FROM shelf_mrps;
                 DELETE FROM cashiers; DELETE FROM promo_codes; DELETE FROM prescribers;",
            )?;
            // The store's bills come again in full; this counter's own stay until they post.
            tx.execute(
                "DELETE FROM bill_lines WHERE device_id != ?1",
                params![identity.device_id],
            )?;
            tx.execute(
                "DELETE FROM bills WHERE device_id != ?1",
                params![identity.device_id],
            )?;
        }
        for p in list(changes, "products") {
            tx.execute(
                "INSERT OR REPLACE INTO products (id, name, linked, capture_level, controlled, form, pinned_at_ms, ingredients, strength, substitute_concept_id) VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10)",
                params![
                    int(p, "id")?,
                    string(p, "name")?,
                    boolean(p, "linked"),
                    string(p, "capture_level")?,
                    boolean(p, "controlled"),
                    p.get("form").and_then(Value::as_str),
                    p.get("pinned_at")
                        .and_then(Value::as_str)
                        .and_then(crate::clock::parse_rfc3339),
                    p.get("ingredients").and_then(Value::as_str),
                    p.get("strength").and_then(Value::as_str),
                    p.get("substitute_concept_id").and_then(Value::as_i64)
                ],
            )?;
        }
        for k in list(changes, "packs") {
            tx.execute(
                "INSERT OR REPLACE INTO packs (id, product_id, gtin, pack_units, conversion_version, reference_mrp_paisa, pack_name)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
                params![
                    int(k, "id")?,
                    int(k, "product_id")?,
                    k.get("gtin").and_then(Value::as_str),
                    int(k, "pack_units")?,
                    int(k, "conversion_version")?,
                    int(k, "reference_mrp_paisa")?,
                    k.get("pack_name").and_then(Value::as_str)
                ],
            )?;
        }
        for p in list(changes, "prescribers") {
            tx.execute(
                "INSERT OR REPLACE INTO prescribers (id, name, registration_number) VALUES (?1, ?2, ?3)",
                params![int(p, "id")?, string(p, "name")?, string(p, "registration_number")?],
            )?;
        }
        for pp in list(changes, "pack_prices") {
            tx.execute(
                "INSERT OR REPLACE INTO pack_prices (pack_id, selling_price_paisa) VALUES (?1, ?2)",
                params![int(pp, "pack_id")?, int(pp, "selling_price_paisa")?],
            )?;
        }
        for b in list(changes, "batches") {
            tx.execute(
                "INSERT OR REPLACE INTO batches (batch_id, product_id, number, expiry, printed_mrp_paisa, presumed_gone, recalled, confirmed_gone)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)",
                params![
                    int(b, "batch_id")?,
                    int(b, "product_id")?,
                    string(b, "number")?,
                    string(b, "expiry")?,
                    int(b, "printed_mrp_paisa")?,
                    boolean(b, "presumed_gone"),
                    boolean(b, "recalled"),
                    boolean(b, "confirmed_gone")
                ],
            )?;
        }
        // The whole recall list comes with every response, so a withdrawn recall just leaves it; an
        // older server sends none, which changes nothing (SAF-1, RX-5, Q-223).
        if let Some(recalls) = reply.get("recalls").and_then(Value::as_array) {
            tx.execute("DELETE FROM recalls", [])?;
            for r in recalls {
                let number = string(r, "number")?;
                tx.execute(
                    "INSERT OR REPLACE INTO recalls (product_id, number_key, number, to_pull) VALUES (?1, ?2, ?3, ?4)",
                    params![
                        int(r, "product_id")?,
                        recall_key(&number),
                        number,
                        boolean(r, "to_pull")
                    ],
                )?;
            }
        }
        // The server's shelf estimate, which prices unconfirmed batches (Q-176).
        for m in list(changes, "shelf_mrps") {
            tx.execute(
                "INSERT OR REPLACE INTO shelf_mrps (product_id, lowest_mrp_paisa, reference_counts) VALUES (?1, ?2, ?3)",
                params![
                    int(m, "product_id")?,
                    m.get("lowest_mrp_paisa").and_then(Value::as_i64),
                    boolean(m, "reference_counts")
                ],
            )?;
        }
        for s in list(changes, "stock_snapshot") {
            tx.execute(
                // A server from before slice 21 sends no `counted`: uncounted, never refused (Q-194).
                "INSERT OR REPLACE INTO stock (product_id, stock_state, quantity_base_units, counted) VALUES (?1, ?2, ?3, ?4)",
                params![
                    int(s, "product_id")?,
                    string(s, "stock_state")?,
                    int(s, "quantity_base_units")?,
                    boolean(s, "counted")
                ],
            )?;
        }
        for c in list(changes, "credit_limits") {
            let customer_id = int(c, "customer_id")?;
            let phone = nullable_string(c, "phone")?;
            let client_uuid = nullable_string(c, "client_uuid")?;
            tx.execute(
                "INSERT OR REPLACE INTO credit_limits (customer_id, name, phone, client_uuid, limit_paisa, balance_paisa)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
                params![
                    customer_id,
                    string(c, "name")?,
                    phone,
                    client_uuid,
                    int(c, "limit_paisa")?,
                    int(c, "balance_paisa")?
                ],
            )?;
            // A customer created on this device is linked to its server ID (Q-075).
            if let Some(client_uuid) = client_uuid {
                tx.execute(
                    "UPDATE local_customers SET customer_id = ?1 WHERE client_uuid = ?2",
                    params![customer_id, client_uuid.to_lowercase()],
                )?;
            }
        }
        // A customer created on this device whose phone a server customer already had posts
        // against that customer and never arrives by its client_uuid: it is linked by the
        // phone's digits instead (Q-128, Q-149).
        link_local_customers_by_phone(&tx)?;
        // Cashiers who can unlock the POS offline; a full pull replaces them (SYN-7, Q-079),
        // with their names and photos (PRM-1, Q-131).
        for c in list(changes, "cashiers") {
            keep_cashier(&tx, c)?;
        }
        // Every promo code of the store, active or not; a re-sent code replaces the one kept
        // (PRM-2, Q-129).
        for p in list(changes, "promo_codes") {
            tx.execute(
                "INSERT OR REPLACE INTO promo_codes (id, code, percent_off, cap_paisa, valid_from, valid_to, active)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
                params![
                    int(p, "id")?,
                    string(p, "code")?,
                    int(p, "percent_off")?,
                    int(p, "cap_paisa")?,
                    string(p, "valid_from")?,
                    string(p, "valid_to")?,
                    boolean(p, "active")
                ],
            )?;
        }
        for d in list(changes, "deletions") {
            let sql = match d.get("entity").and_then(Value::as_str) {
                Some("product") => "DELETE FROM products WHERE id = ?1",
                Some("pack") => "DELETE FROM packs WHERE id = ?1",
                Some("pack_price") => "DELETE FROM pack_prices WHERE pack_id = ?1",
                Some("batch") => "DELETE FROM batches WHERE batch_id = ?1",
                // A cashier disabled or without a PIN any more: their PIN no longer unlocks (Q-116).
                Some("cashier") => "DELETE FROM cashiers WHERE user_id = ?1",
                _ => continue,
            };
            tx.execute(sql, params![int(d, "id")?])?;
        }
        // The store's sale bills of the last 90 days with what was returned of each line
        // (RET-1, Q-162); a re-sent bill replaces the one kept, this counter's own included.
        for b in list(changes, "bills") {
            keep_bill(&tx, b)?;
        }
        let cutoff_ms = clock::unix_seconds(self.clock.wall()) * 1000 - BILL_DAYS * 86_400_000;
        tx.execute(
            "DELETE FROM bills WHERE occurred_at_ms < ?1",
            params![cutoff_ms],
        )?;
        tx.execute(
            "DELETE FROM bill_lines WHERE NOT EXISTS
                (SELECT 1 FROM bills b WHERE b.device_id = bill_lines.device_id AND b.doc_id = bill_lines.doc_id)",
            [],
        )?;
        tx.execute("DELETE FROM posted_through", [])?;
        for m in list(&reply, "posted_through") {
            tx.execute(
                "INSERT OR REPLACE INTO posted_through (device_id, install_epoch, device_sequence) VALUES (?1, ?2, ?3)",
                params![int(m, "device_id")?, int(m, "install_epoch")?, int(m, "device_sequence")?],
            )?;
        }
        set_meta_in(&tx, "cursor", &next_cursor)?;
        // The store's name for the top bar and the lock screen (Q-146).
        if let Some(name) = reply.get("store_name").and_then(Value::as_str) {
            set_meta_in(&tx, "store_name", name)?;
        }
        // The store's offline refund cap comes with every response (RET-1, Q-162).
        if let Some(cap) = reply
            .get("offline_refund_cap_paisa")
            .and_then(Value::as_i64)
        {
            set_meta_in(
                &tx,
                "offline_refund_cap_paisa",
                &cap.clamp(0, MAX_MONEY).to_string(),
            )?;
        }
        // The store's return window comes with every response (RET-1, Q-163).
        if let Some(days) = reply.get("return_window_days").and_then(Value::as_i64) {
            set_meta_in(
                &tx,
                "return_window_days",
                &days.clamp(1, BILL_DAYS).to_string(),
            )?;
        }
        // A branch code renamed by the owner starts the receipts made from now on (SYN-3, Q-164).
        if let Some(code) = reply.get("branch_code").and_then(Value::as_str) {
            let stored: Option<String> = tx
                .query_row("SELECT value FROM meta WHERE key = 'identity'", [], |r| {
                    r.get(0)
                })
                .optional()?;
            if let Some(json) = stored {
                let mut identity: Identity = serde_json::from_str(&json)?;
                if identity.branch_code != code {
                    identity.branch_code = code.to_string();
                    set_meta_in(&tx, "identity", &serde_json::to_string(&identity)?)?;
                }
            }
        }
        // The store's expiry margin comes with every response; 90 days when absent (SAF-1, Q-200).
        let margin = reply
            .get("expiry_margin_days")
            .and_then(Value::as_i64)
            .unwrap_or(DEFAULT_EXPIRY_MARGIN_DAYS)
            .clamp(0, 365);
        set_meta_in(&tx, "expiry_margin_days", &margin.to_string())?;
        // The store's sell-through switch comes with every response (STK-5, Q-194).
        let sell_through = reply.get("sell_through").and_then(Value::as_bool) == Some(true);
        set_meta_in(&tx, "sell_through", if sell_through { "1" } else { "0" })?;
        // The store's bill discount limit comes with every response (PRM-2, Q-132).
        if let Some(percent) = reply.get("max_discount_percent").and_then(Value::as_i64) {
            set_meta_in(
                &tx,
                "max_discount_percent",
                &percent.clamp(0, 100).to_string(),
            )?;
        }
        tx.commit()?;
        Ok(())
    }

    /// Records the server epoch from a response. On a change, every held document becomes
    /// unacknowledged (to be sent again) and the cursor is dropped (SYN-5). Returns whether it changed.
    fn observe_server_epoch(&mut self, reply: &Value) -> Result<bool, Error> {
        let Some(epoch) = reply.get("server_epoch").and_then(Value::as_i64) else {
            return Ok(false);
        };
        let known = self.db.meta("server_epoch")?;
        self.db.set_meta("server_epoch", &epoch.to_string())?;
        match known {
            Some(known) if known != epoch.to_string() => {
                self.db
                    .conn
                    .execute("UPDATE documents SET acknowledged_at = NULL", [])?;
                self.db.delete_meta("cursor")?;
                Ok(true)
            }
            _ => Ok(false),
        }
    }

    fn call(
        &mut self,
        method: &str,
        path: &str,
        query: Vec<(String, String)>,
        bearer: Option<String>,
        body: Option<Vec<u8>>,
    ) -> Result<(u16, Vec<u8>), Error> {
        let sent = self
            .transport
            .send(request(method, path, query, bearer, body));
        self.received(sent)
    }

    /// The answer to a request, with the server time it carries noted.
    fn received(&mut self, sent: Result<HttpResponse, String>) -> Result<(u16, Vec<u8>), Error> {
        let response = sent.map_err(Error::Offline)?;
        // Every response, errors included, carries the server time (sync-api.yaml ServerMeta).
        let server_time = serde_json::from_slice::<Value>(&response.body)
            .ok()
            .and_then(|v| {
                v.get("server_time")?
                    .as_str()
                    .and_then(clock::parse_rfc3339)
            });
        if let Some(server_ms) = server_time {
            self.observe_server_time(server_ms)?;
        }
        Ok((response.status, response.body))
    }

    fn ok_json(status: u16, body: &[u8]) -> Result<Value, Error> {
        let value: Value = serde_json::from_slice(body).unwrap_or(Value::Null);
        if status != 200 {
            let error = value
                .get("error")
                .and_then(Value::as_str)
                .unwrap_or("unknown")
                .to_string();
            return Err(Error::Server { status, error });
        }
        if !value.is_object() {
            return Err(Error::Protocol("the response is not a JSON object".into()));
        }
        Ok(value)
    }
}

/// Offline hardening (slice 7): the journal (SYN-2), the lease (SYN-4), the lock (SYN-7) and
/// safe updates (SYN-9).
impl Pos {
    /// The app calls this at least once a minute: it saves the "device time used" checkpoint
    /// the lease and the PIN wait count from after a restart (Q-078, Q-085).
    pub fn tick(&mut self) -> Result<(), Error> {
        self.lock.is_locked(self.clock.monotonic());
        if let Some(now) = self.trusted_now_ms() {
            self.db.set_meta("time_used", &now.to_string())?;
        }
        Ok(())
    }

    /// Records input (a key or a click). A locked POS stays locked until a PIN unlocks it.
    pub fn touch(&mut self) -> Result<(), Error> {
        self.lock.input(self.clock.monotonic());
        Ok(())
    }

    /// Locks the POS now, keeping the sale in progress: "Log out" (SYN-7).
    pub fn lock(&mut self) -> Result<(), Error> {
        self.lock.lock();
        Ok(())
    }

    /// The cashier who unlocked the POS, while it is not locked (SYN-7).
    pub fn current_user_id(&mut self) -> Result<Option<i64>, Error> {
        Ok(self.lock.user(self.clock.monotonic()))
    }

    /// Whether the POS is locked: after 5 minutes without input (SYN-7, Q-079).
    pub fn is_locked(&mut self) -> Result<bool, Error> {
        Ok(self.lock.is_locked(self.clock.monotonic()))
    }

    /// Unlocks with a cashier's PIN, checked offline against their Argon2id hash. After 5 wrong
    /// PINs every attempt is refused for 1 minute, doubling with each further wrong PIN; a
    /// refused attempt is not counted (SYN-7, Q-079). The count and the end of the wait are kept
    /// in the database in device time, so a restart or a clock change does not shorten the wait
    /// (Q-085).
    pub fn unlock(&mut self, user_id: i64, pin: &str) -> Result<(), Error> {
        self.check_pin(user_id, pin)?;
        self.lock.unlocked(self.clock.monotonic(), user_id);
        Ok(())
    }

    /// Checks a user's PIN offline, counting wrong ones and waiting as `unlock` says.
    fn check_pin(&mut self, user_id: i64, pin: &str) -> Result<(), Error> {
        let now_ms = self.device_now_ms();
        let back_off = self.back_off()?;
        if let Some(left_ms) = back_off.waiting(now_ms) {
            return Err(Error::Invalid(format!(
                "too many wrong PINs: try again in {} seconds",
                (left_ms + 999) / 1000
            )));
        }
        let pin_hash: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT pin_hash FROM cashiers WHERE user_id = ?1",
                params![user_id],
                |r| r.get(0),
            )
            .optional()?;
        if pin_hash.is_some_and(|hash| lock::pin_matches(pin, &hash)) {
            if back_off != BackOff::default() {
                self.db.conn.execute(
                    "DELETE FROM meta WHERE key IN ('pin_wrong_count', 'pin_wait_until')",
                    [],
                )?;
            }
            Ok(())
        } else {
            let next = back_off.after_wrong_pin(now_ms);
            let checkpoint = self.trusted_now_ms();
            let tx = self.db.conn.transaction()?;
            set_meta_in(&tx, "pin_wrong_count", &next.wrong_pins.to_string())?;
            if let Some(until) = next.wait_until_ms {
                set_meta_in(&tx, "pin_wait_until", &until.to_string())?;
            }
            if let Some(trusted) = checkpoint {
                // The checkpoint the wait is measured from after a restart.
                set_meta_in(&tx, "time_used", &trusted.to_string())?;
            }
            tx.commit()?;
            Err(Error::Invalid("wrong cashier or PIN".into()))
        }
    }

    /// The wrong-PIN count and the end of the wait, from the database (Q-085).
    fn back_off(&self) -> Result<BackOff, Error> {
        Ok(BackOff {
            wrong_pins: self
                .meta_i64("pin_wrong_count")?
                .and_then(|n| u32::try_from(n).ok())
                .unwrap_or(0),
            wait_until_ms: self.meta_i64("pin_wait_until")?,
        })
    }

    /// Device time for the PIN wait (unix ms): trusted time like the lease, or the PC clock
    /// before the device has ever seen a server time (Q-085).
    fn device_now_ms(&self) -> i64 {
        self.trusted_now_ms()
            .unwrap_or_else(|| clock::unix_millis(self.clock.wall()))
    }

    /// The cashiers who can unlock the POS, with their roles, from `/sync/state` (SYN-7, Q-079,
    /// Q-088).
    pub fn cashiers(&self) -> Result<Vec<Cashier>, Error> {
        let mut stmt = self
            .db
            .conn
            .prepare("SELECT user_id, name, role, photo FROM cashiers ORDER BY name, user_id")?;
        let rows = stmt.query_map([], |r| {
            Ok(Cashier {
                user_id: r.get(0)?,
                name: r.get(1)?,
                role: r.get(2)?,
                photo: r.get(3)?,
            })
        })?;
        Ok(rows.collect::<Result<_, _>>()?)
    }

    /// The user who unlocked the POS changes their own display name and photo (PRM-1, Q-131,
    /// Q-149): online only and never queued, checked on the server with their PIN. On success the
    /// answer's cashier is kept like a `/sync/state` cashiers item, so the new name and photo show
    /// at once; a refusal changes nothing kept. `photo` is base64url, None to remove it.
    pub fn update_profile(
        &mut self,
        name: &str,
        photo: Option<&str>,
        pin: &str,
    ) -> Result<Cashier, Error> {
        update_profile_through(&mut Owned(self), name, photo, pin)
    }

    fn profile_request(
        &mut self,
        name: &str,
        photo: Option<&str>,
        pin: &str,
    ) -> Result<HttpRequest, Error> {
        let Some(user_id) = self.lock.user(self.clock.monotonic()) else {
            return Err(Error::Locked);
        };
        let identity = self.require_identity()?;
        self.lock.input(self.clock.monotonic());
        let body = serde_json::to_vec(&json!({
            "user_id": user_id,
            "pin": pin,
            "name": name,
            "photo": photo,
        }))?;
        Ok(request(
            "POST",
            "/users/profile",
            Vec::new(),
            Some(identity.device_token),
            Some(body),
        ))
    }

    fn keep_profile(&mut self, (status, raw): (u16, Vec<u8>)) -> Result<Cashier, Error> {
        let reply = Self::ok_json(status, &raw)?;
        let cashier = reply
            .get("cashier")
            .filter(|c| c.is_object())
            .ok_or_else(|| Error::Protocol("cashier missing".into()))?;
        let tx = self.db.conn.transaction()?;
        keep_cashier(&tx, cashier)?;
        tx.commit()?;
        Ok(Cashier {
            user_id: int(cashier, "user_id")?,
            name: string(cashier, "name")?,
            role: string(cashier, "role")?,
            photo: nullable_string(cashier, "photo")?.map(str::to_string),
        })
    }

    /// This counter's language, "en" or "ur"; "en" until one is chosen (LOC-1, Q-130). Kept in
    /// the device database and never sent to the server.
    pub fn language(&self) -> Result<String, Error> {
        Ok(self
            .db
            .meta("language")?
            .filter(|l| LANGUAGES.contains(&l.as_str()))
            .unwrap_or_else(|| "en".to_string()))
    }

    /// Chooses this counter's language: "en" or "ur". Anyone at the counter may (LOC-1).
    pub fn set_language(&mut self, language: &str) -> Result<(), Error> {
        if !LANGUAGES.contains(&language) {
            return Err(Error::Invalid(format!(
                "the language is en or ur, not {language:?}"
            )));
        }
        self.db.set_meta("language", language)
    }

    /// The store's promo codes from `/sync/state`, active or not, for the sale screen (PRM-2).
    pub fn promo_codes(&self) -> Result<Vec<PromoCode>, Error> {
        let mut stmt = self.db.conn.prepare(
            "SELECT id, code, percent_off, cap_paisa, valid_from, valid_to, active FROM promo_codes ORDER BY code",
        )?;
        let rows = stmt.query_map([], |r| {
            Ok(PromoCode {
                id: r.get(0)?,
                code: r.get(1)?,
                percent_off: r.get(2)?,
                cap_paisa: r.get(3)?,
                valid_from: r.get(4)?,
                valid_to: r.get(5)?,
                active: r.get::<_, i64>(6)? != 0,
            })
        })?;
        Ok(rows.collect::<Result<_, _>>()?)
    }

    /// The promo code a sale names, when it is kept, active and the bill's business date is from
    /// its first to its last day (PRM-2, Q-129, Q-150); otherwise the sale is refused.
    fn promo_for(&self, code: &str) -> Result<PromoCode, Error> {
        let valid_text = !code.is_empty()
            && code.len() <= 20
            && code
                .chars()
                .all(|c| c.is_ascii_uppercase() || c.is_ascii_digit());
        let invalid = || Error::Invalid(format!("the promo code {code} is not valid"));
        if !valid_text {
            return Err(invalid());
        }
        let promo = self
            .promo_codes()?
            .into_iter()
            .find(|p| p.code == code)
            .ok_or_else(invalid)?;
        let date = self.next_business_date()?;
        if !promo.active || date < promo.valid_from || date > promo.valid_to {
            return Err(invalid());
        }
        Ok(promo)
    }

    /// The business date a document saved now gets: the open shift's, else today's local date,
    /// as the shift a sale opens would have (SYN-8, Q-064).
    fn next_business_date(&self) -> Result<String, Error> {
        let open: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT business_date FROM shifts WHERE closing_doc_id IS NULL",
                [],
                |r| r.get(0),
            )
            .optional()?;
        Ok(open.unwrap_or_else(|| clock::local(self.clock.wall(), self.utc_offset_minutes).1))
    }

    /// Whether the POS is unlocked by an owner or manager, who may change its settings (Q-088).
    pub fn may_change_settings(&mut self) -> Result<bool, Error> {
        let Some(user_id) = self.lock.user(self.clock.monotonic()) else {
            return Ok(false);
        };
        let role: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT role FROM cashiers WHERE user_id = ?1",
                params![user_id],
                |r| r.get(0),
            )
            .optional()?;
        Ok(role.is_some_and(|r| lock::may_change_settings(&r)))
    }

    /// Refuses an update while a shift is open: trading hours (SYN-9, Q-082). Changes nothing.
    pub fn ready_for_update(&self) -> Result<(), Error> {
        if self.current_shift()?.is_some() {
            return Err(Error::Invalid(
                "a shift is open: close it before updating".into(),
            ));
        }
        Ok(())
    }

    /// The journal's state and since when (SYN-2, Q-077).
    pub fn journal_status(&self) -> Result<JournalStatus, Error> {
        Ok(JournalStatus {
            status: self
                .db
                .meta("journal_status")?
                .unwrap_or_else(|| JOURNAL_MISSING.to_string()),
            since: self.db.meta("journal_status_since")?.unwrap_or_default(),
            same_volume: self.journal_on_database_volume()?,
        })
    }

    /// Whether the set journal folder is on the database's volume (Q-140). False with no folder
    /// set, or when a volume cannot be told.
    fn journal_on_database_volume(&self) -> Result<bool, Error> {
        let Some(folder) = self.db.meta("journal_folder")? else {
            return Ok(false);
        };
        Ok(
            match (
                self.volumes.volume_of(Path::new(&folder)),
                self.volumes.volume_of(&self.db_path),
            ) {
                (Ok(journal), Ok(database)) => journal == database,
                _ => false,
            },
        )
    }

    /// Sets the journal folder: a second drive, USB stick or cloud-synced folder. Only while an
    /// owner or manager has the POS unlocked (Q-088). A folder on the database's own volume is
    /// accepted; the status then reports `same_volume` for the warning banner (SYN-2, Q-077,
    /// Q-140).
    pub fn set_journal_folder(&mut self, folder: &Path) -> Result<(), Error> {
        if !self.may_change_settings()? {
            return Err(Error::Forbidden(
                "only an owner or manager can set the journal folder".into(),
            ));
        }
        if !folder.is_dir() {
            return Err(Error::Invalid(format!(
                "{} is not a folder",
                folder.display()
            )));
        }
        let text = folder
            .to_str()
            .ok_or_else(|| Error::Invalid("the folder name is not valid text".into()))?;
        self.db.set_meta("journal_folder", text)?;
        self.set_journal_status(JOURNAL_OK)
    }

    /// How many medicines the counter's product panel shows before a search (CAT-1, Q-136);
    /// 24 until an owner or manager sets it.
    pub fn medicines_on_screen(&self) -> Result<i64, Error> {
        Ok(self
            .db
            .meta("medicines_on_screen")?
            .and_then(|v| v.parse().ok())
            .unwrap_or(DEFAULT_MEDICINES_ON_SCREEN))
    }

    /// Sets "Medicines on screen" for this counter; an owner or manager only, 1 to 500.
    pub fn set_medicines_on_screen(&mut self, count: i64) -> Result<(), Error> {
        if !self.may_change_settings()? {
            return Err(Error::Forbidden(
                "only an owner or manager can change medicines on screen".into(),
            ));
        }
        if !(1..=500).contains(&count) {
            return Err(Error::Invalid(
                "medicines on screen must be from 1 to 500".into(),
            ));
        }
        self.db.set_meta("medicines_on_screen", &count.to_string())
    }

    /// Appends a saved document to the journal. A missing or failing journal only changes the
    /// journal status; it never fails the sale (SYN-2, Q-077).
    fn journal(&mut self, entry: &journal::Entry<'_>) -> Result<(), Error> {
        let Some(folder) = self.db.meta("journal_folder")? else {
            return self.set_journal_status(JOURNAL_MISSING);
        };
        let outcome = match self.meta_key("recovery_public_key")? {
            Some(recovery) => journal::append(Path::new(&folder), &recovery, entry),
            None => journal::Outcome::Failed,
        };
        self.set_journal_status(match outcome {
            journal::Outcome::Written => JOURNAL_OK,
            journal::Outcome::Missing => JOURNAL_MISSING,
            journal::Outcome::Failed => JOURNAL_FAILING,
        })
    }

    /// Records the journal status; `since` changes only when the status does.
    fn set_journal_status(&mut self, status: &str) -> Result<(), Error> {
        if self.db.meta("journal_status")?.as_deref() == Some(status) {
            return Ok(());
        }
        let (since, _) = clock::local(self.clock.wall(), self.utc_offset_minutes);
        let tx = self.db.conn.transaction()?;
        set_meta_in(&tx, "journal_status", status)?;
        set_meta_in(&tx, "journal_status_since", &since)?;
        tx.commit()?;
        Ok(())
    }

    /// The stored lease, as read from its verified bytes (SYN-4, Q-078).
    pub fn lease(&self) -> Result<Option<Lease>, Error> {
        Ok(self
            .meta_key_any("lease_bytes")?
            .and_then(|bytes| Lease::read(&bytes)))
    }

    /// The store's name from the latest /sync/state carrying it, kept in the device database;
    /// None before then (Q-146).
    pub fn store_name(&self) -> Result<Option<String>, Error> {
        self.db.meta("store_name")
    }

    /// When the counter last synced in full (device local time, RFC 3339), for the sync status;
    /// None before the first full sync (slice 9, Q-143).
    pub fn last_sync_at(&self) -> Result<Option<String>, Error> {
        self.db.meta("last_sync_at")
    }

    /// The journal folder set on this counter, or None (Q-143).
    pub fn journal_folder(&self) -> Result<Option<String>, Error> {
        self.db.meta("journal_folder")
    }

    /// Whether the lease lapsed at a shift close and no sync has renewed it since (SYN-4).
    pub fn lease_lapsed(&self) -> Result<bool, Error> {
        Ok(self.db.meta("lease_lapsed")?.as_deref() == Some("1"))
    }

    /// Whether the last sync response said the store is unpaid (PRM-6, Q-219).
    pub fn store_unpaid(&self) -> Result<bool, Error> {
        Ok(self.db.meta("store_unpaid")?.as_deref() == Some("1"))
    }

    /// Keeps the response's `store_unpaid`; a response without it changes nothing (PRM-6, Q-219).
    fn note_store_unpaid(&mut self, reply: &Value) -> Result<(), Error> {
        match reply.get("store_unpaid").and_then(Value::as_bool) {
            Some(true) => self.db.set_meta("store_unpaid", "1"),
            Some(false) => {
                self.db
                    .conn
                    .execute("DELETE FROM meta WHERE key = 'store_unpaid'", [])?;
                Ok(())
            }
            None => Ok(()),
        }
    }

    /// Keeps the response's lease if its signature verifies with the lease public key and it
    /// names this device and install epoch; otherwise it is ignored and the sync carries on. A
    /// lease that has not expired by the server's time ends a lapse (SYN-4, Q-078).
    fn renew_lease(&mut self, identity: &Identity, reply: &Value) -> Result<(), Error> {
        let Some(public_key) = self.meta_key("lease_public_key")? else {
            return Ok(());
        };
        let field = |name: &str| {
            reply
                .pointer(&format!("/lease/{name}"))
                .and_then(Value::as_str)
                .and_then(|t| URL_SAFE_NO_PAD.decode(t).ok())
        };
        let (Some(bytes), Some(signature)) = (field("bytes"), field("signature")) else {
            return Ok(());
        };
        let Some(lease) = Lease::verified(&public_key, &bytes, &signature) else {
            return Ok(());
        };
        if lease.device_id != identity.device_id || lease.install_epoch != identity.install_epoch {
            return Ok(());
        }
        let current = lease
            .expires_at_millis()
            .zip(self.trusted_now_ms())
            .is_some_and(|(expires, now)| now < expires);
        let tx = self.db.conn.transaction()?;
        set_meta_in(&tx, "lease_bytes", &URL_SAFE_NO_PAD.encode(&bytes))?;
        set_meta_in(&tx, "lease_signature", &URL_SAFE_NO_PAD.encode(&signature))?;
        if current {
            tx.execute("DELETE FROM meta WHERE key = 'lease_lapsed'", [])?;
        }
        tx.commit()?;
        Ok(())
    }

    /// At shift close: a lease that has expired by trusted time lapses (SYN-4, Q-078). Without a
    /// lease or a trusted time there is nothing to measure, and nothing lapses.
    fn check_lease_at_close(&mut self) -> Result<(), Error> {
        let expires = self.lease()?.and_then(|l| l.expires_at_millis());
        if let (Some(expires), Some(now)) = (expires, self.trusted_now_ms()) {
            self.db.set_meta("time_used", &now.to_string())?;
            if now >= expires {
                self.db.set_meta("lease_lapsed", "1")?;
            }
        }
        Ok(())
    }

    /// A new sale or pay-out: refused once the POS is locked, by idle time whether or not a tick
    /// ran (SYN-7, Q-090), after the lease lapsed (SYN-4) or while the store is unpaid (PRM-6),
    /// and otherwise it counts as input.
    fn admit_new_document(&mut self) -> Result<(), Error> {
        let now = self.clock.monotonic();
        if self.lock.is_locked(now) {
            return Err(Error::Locked);
        }
        if self.lease_lapsed()? {
            return Err(Error::LeaseLapsed);
        }
        if self.store_unpaid()? {
            return Err(Error::StoreUnpaid);
        }
        self.lock.input(now);
        Ok(())
    }

    /// A server time from a response: the clock check's reference and the lease's trusted time.
    fn observe_server_time(&mut self, server_ms: i64) -> Result<(), Error> {
        let now = self.clock.monotonic();
        self.server_seen = Some((server_ms, now));
        self.trusted = Some((server_ms, now));
        self.db.set_meta("last_server_time", &server_ms.to_string())
    }

    /// Trusted time now: the last server time or checkpoint plus the monotonic time since, so a
    /// wrong PC clock neither ends nor extends the lease (Q-078).
    fn trusted_now_ms(&self) -> Option<i64> {
        self.trusted.map(|(base, at)| base + self.elapsed_ms(at))
    }

    fn elapsed_ms(&self, since: Duration) -> i64 {
        i64::try_from(self.clock.monotonic().saturating_sub(since).as_millis()).unwrap_or(i64::MAX)
    }

    fn meta_i64(&self, key: &str) -> Result<Option<i64>, Error> {
        Ok(self.db.meta(key)?.and_then(|v| v.parse().ok()))
    }

    /// A 32-byte key kept in meta as base64url.
    fn meta_key(&self, key: &str) -> Result<Option<Vec<u8>>, Error> {
        Ok(self.meta_key_any(key)?.filter(|k| k.len() == 32))
    }

    fn meta_key_any(&self, key: &str) -> Result<Option<Vec<u8>>, Error> {
        Ok(self
            .db
            .meta(key)?
            .and_then(|v| URL_SAFE_NO_PAD.decode(v).ok()))
    }
}

/// A shift row in the device database with its running totals (SYN-6).
struct ShiftRow {
    shift_id: String,
    opened_at: String,
    business_date: String,
    opening_float_paisa: i64,
    sale_count: i64,
    payout_total_paisa: i64,
    khata_payment_count: i64,
    /// Returns and exchanges, voids and cancellations, the cash they paid back and what they
    /// took off khata (Q-162).
    return_count: i64,
    void_count: i64,
    cancel_count: i64,
    refund_total_paisa: i64,
    khata_refund_total_paisa: i64,
    /// (device time shown, confirmed date) when the cashier confirmed the date (Q-081).
    confirmation: Option<(String, String)>,
}

impl ShiftRow {
    fn public(&self) -> Shift {
        Shift {
            shift_id: self.shift_id.clone(),
            opened_at: self.opened_at.clone(),
            opening_float_paisa: self.opening_float_paisa,
            business_date: self.business_date.clone(),
        }
    }
}

/// A document just saved.
struct Saved {
    doc_id: String,
    receipt_number: String,
    install_epoch: i64,
    device_sequence: i64,
    occurred_at: String,
    shift: ShiftRow,
    shift_opened: bool,
    bytes: Vec<u8>,
    signature: Vec<u8>,
}

/// A priced line as a sale.schema.json line (TXN-3).
fn sale_line_json(l: &PricedLine) -> Value {
    let item = match &l.provisional {
        None => {
            json!({ "kind": "product", "product_id": l.product_id, "pack_id": l.pack_id, "conversion_version": l.conversion_version })
        }
        Some(p) => {
            let mut item = json!({ "kind": "provisional", "client_uuid": p.client_uuid });
            if let Some(code) = &p.scan_code {
                item["scan_code"] = json!(code);
            }
            if let Some(name) = &p.name {
                item["name"] = json!(name);
            }
            item
        }
    };
    let mut line = json!({
        "line_id": l.line_id,
        "item": item,
        "quantity_base_units": l.quantity,
        "pack_units": l.pack_units,
        "pack_mrp_paisa": l.pack_mrp_paisa,
        "pack_price_paisa": l.pack_price_paisa,
        "line_amount_paisa": l.amount_paisa,
        "discount_paisa": l.discount_paisa,
        "batch_source": l.batch.as_ref().map_or("unconfirmed", |b| b.source),
        "tax_treatment": { "profile": "unregistered_retailer", "output_tax_paisa": 0 },
        "rx": l.rx,
    });
    if let Some(b) = &l.batch {
        line["batch"] = b.json.clone();
    }
    if let Some(user_id) = l.dispensed_by_user_id {
        line["dispensed_by_user_id"] = json!(user_id);
    }
    if let Some(s) = &l.substitution {
        line["substitution"] = json!({
            "requested_product_id": s.requested_product_id,
            "confirmed_by_user_id": s.confirmed_by_user_id,
        });
    }
    line
}

/// Keeps a bill of this counter, a sale or an exchange's new lines, so that it can be returned
/// against before it syncs (RET-1, Q-162); `/sync/state` `bills` replaces it once it posts.
/// `(customer_id, total_paisa, udhaar_paisa)` as the server records them.
fn record_own_bill(
    tx: &rusqlite::Transaction<'_>,
    device_id: i64,
    doc_id: &str,
    (customer_id, total_paisa, udhaar_paisa): (Option<i64>, i64, i64),
    lines: &[PricedLine],
) -> Result<(), Error> {
    let (receipt_number, occurred_at): (String, String) = tx.query_row(
        "SELECT receipt_number, json_extract(CAST(bytes AS TEXT), '$.occurred_at') FROM documents WHERE doc_id = ?1",
        params![doc_id],
        |r| Ok((r.get(0)?, r.get(1)?)),
    )?;
    let occurred_at_ms = clock::parse_rfc3339(&occurred_at).unwrap_or(0);
    tx.execute(
        "INSERT OR REPLACE INTO bills (device_id, doc_id, receipt_number, occurred_at, occurred_at_ms, customer_id, total_paisa, udhaar_paisa, voided)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, 0)",
        params![device_id, doc_id, receipt_number, occurred_at, occurred_at_ms, customer_id, total_paisa, udhaar_paisa.max(0)],
    )?;
    // A provisional line is kept with product_id 0: never returned against (Q-214), but paid back
    // when the whole bill is reversed (RET-3).
    for l in lines {
        tx.execute(
            "INSERT OR REPLACE INTO bill_lines (device_id, doc_id, line_id, product_id, pack_units, quantity_base_units, paid_paisa, returned_base_units)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, 0)",
            params![device_id, doc_id, l.line_id, l.product_id, l.pack_units, l.quantity, l.amount_paisa - l.discount_paisa],
        )?;
    }
    Ok(())
}

fn open_shift_in(tx: &rusqlite::Transaction<'_>) -> Result<Option<ShiftRow>, Error> {
    Ok(tx
        .query_row(
            "SELECT shift_id, opened_at, business_date, opening_float_paisa, sale_count, payout_total_paisa,
                    confirmed_device_time, confirmed_date, khata_payment_count, return_count,
                    void_count, cancel_count, refund_total_paisa, khata_refund_total_paisa
             FROM shifts WHERE closing_doc_id IS NULL",
            [],
            |r| {
                let device_time: Option<String> = r.get(6)?;
                let date: Option<String> = r.get(7)?;
                Ok(ShiftRow {
                    shift_id: r.get(0)?,
                    opened_at: r.get(1)?,
                    business_date: r.get(2)?,
                    opening_float_paisa: r.get(3)?,
                    sale_count: r.get(4)?,
                    payout_total_paisa: r.get(5)?,
                    khata_payment_count: r.get(8)?,
                    return_count: r.get(9)?,
                    void_count: r.get(10)?,
                    cancel_count: r.get(11)?,
                    refund_total_paisa: r.get(12)?,
                    khata_refund_total_paisa: r.get(13)?,
                    confirmation: device_time.zip(date),
                })
            },
        )
        .optional()?)
}

/// Opens a shift: its ID, the device's local time and business date, and the opening float.
/// With a confirmed date (SYN-8, Q-081) that date is the business date, and the device time the
/// cashier was shown is kept for the closing's `clock_confirmation`.
fn new_shift_in(
    tx: &rusqlite::Transaction<'_>,
    opening_float_paisa: i64,
    now: SystemTime,
    utc_offset_minutes: i32,
    confirmed_date: Option<&str>,
) -> Result<ShiftRow, Error> {
    let (opened_at, device_date) = clock::local(now, utc_offset_minutes);
    let confirmation = confirmed_date.map(|d| (opened_at.clone(), d.to_string()));
    let shift = ShiftRow {
        shift_id: uuid::Uuid::now_v7().to_string(),
        opened_at,
        business_date: confirmed_date.map_or(device_date, str::to_string),
        opening_float_paisa,
        sale_count: 0,
        payout_total_paisa: 0,
        khata_payment_count: 0,
        return_count: 0,
        void_count: 0,
        cancel_count: 0,
        refund_total_paisa: 0,
        khata_refund_total_paisa: 0,
        confirmation,
    };
    let (confirmed_device_time, confirmed_date) = shift.confirmation.clone().unzip();
    tx.execute(
        "INSERT INTO shifts (shift_id, opened_at, business_date, opening_float_paisa, confirmed_device_time, confirmed_date)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
        params![shift.shift_id, shift.opened_at, shift.business_date, shift.opening_float_paisa, confirmed_device_time, confirmed_date],
    )?;
    Ok(shift)
}

/// The shift's sale tenders per method used, in the schema's method order.
fn shift_tender_totals(
    tx: &rusqlite::Transaction<'_>,
    shift_id: &str,
) -> Result<Vec<TenderTotal>, Error> {
    let mut totals = Vec::new();
    for method in TENDER_METHODS {
        let amount: Option<i64> = tx
            .query_row(
                "SELECT amount_paisa FROM shift_tenders WHERE shift_id = ?1 AND method = ?2",
                params![shift_id, method],
                |r| r.get(0),
            )
            .optional()?;
        if let Some(amount_paisa) = amount.filter(|a| *a != 0) {
            totals.push(TenderTotal {
                method: method.to_string(),
                amount_paisa,
            });
        }
    }
    Ok(totals)
}

/// The shift's khata payments per method used, in the schema's method order (Q-158).
fn shift_khata_payment_totals(
    tx: &rusqlite::Transaction<'_>,
    shift_id: &str,
) -> Result<Vec<TenderTotal>, Error> {
    let mut totals = Vec::new();
    for method in KHATA_PAYMENT_METHODS {
        let amount: Option<i64> = tx
            .query_row(
                "SELECT amount_paisa FROM shift_khata_payments WHERE shift_id = ?1 AND method = ?2",
                params![shift_id, method],
                |r| r.get(0),
            )
            .optional()?;
        if let Some(amount_paisa) = amount.filter(|a| *a != 0) {
            totals.push(TenderTotal {
                method: method.to_string(),
                amount_paisa,
            });
        }
    }
    Ok(totals)
}

/// Opening float + cash sale tenders + cash khata payments - pay-outs - refunds (SYN-6, Q-158).
fn expected_cash(
    shift: &ShiftRow,
    tender_totals: &[TenderTotal],
    khata_payment_totals: &[TenderTotal],
    refund_total_paisa: i64,
) -> Result<i64, Error> {
    let cash = |totals: &[TenderTotal]| -> i64 {
        totals
            .iter()
            .filter(|t| t.method == "cash")
            .map(|t| t.amount_paisa)
            .sum()
    };
    shift
        .opening_float_paisa
        .checked_add(cash(tender_totals))
        .and_then(|e| e.checked_add(cash(khata_payment_totals)))
        .and_then(|e| e.checked_sub(shift.payout_total_paisa))
        .and_then(|e| e.checked_sub(refund_total_paisa))
        .filter(|e| e.abs() <= MAX_MONEY)
        .ok_or_else(|| Error::Invalid("expected cash out of range".into()))
}

/// Only a bill with a cash payment is rounded (ACC-4, Q-268). A cash bill under a rupee has none.
fn check_rounding(rounding: i64, tenders: &[TenderInput]) -> Result<(), Error> {
    if rounding != 0 && !tenders.is_empty() && tenders.iter().all(|t| t.method != "cash") {
        return Err(Error::Invalid("only a cash payment is rounded".into()));
    }
    Ok(())
}

/// The sale's tenders: as entered, or the whole total in cash (none for a zero total) when none
/// were entered. Each method is known, each amount 1 paisa or more, and card and wallet tenders
/// carry a reference (sale.schema.json tender, ACC-4).
fn tenders_for(tenders: &[TenderInput], total_paisa: i64) -> Result<Vec<TenderInput>, Error> {
    if tenders.is_empty() {
        return Ok(if total_paisa > 0 {
            vec![TenderInput {
                method: "cash".into(),
                amount_paisa: total_paisa,
                reference: None,
            }]
        } else {
            vec![]
        });
    }
    if tenders.len() > MAX_TENDERS {
        return Err(Error::Invalid(format!(
            "a sale has at most {MAX_TENDERS} tenders"
        )));
    }
    tenders
        .iter()
        .map(|t| {
            if !TENDER_METHODS.contains(&t.method.as_str()) {
                return Err(Error::Invalid(format!(
                    "unknown tender method {}",
                    t.method
                )));
            }
            if !(1..=MAX_MONEY).contains(&t.amount_paisa) {
                return Err(Error::Invalid("a tender is at least 1 paisa".into()));
            }
            let reference = if matches!(t.method.as_str(), "cash" | "udhaar") {
                None
            } else {
                match t.reference.as_deref().map(str::trim) {
                    Some(r) if !r.is_empty() => Some(r.to_string()),
                    _ => {
                        return Err(Error::Invalid(format!(
                            "a {} tender needs a reference",
                            t.method
                        )))
                    }
                }
            };
            Ok(TenderInput {
                method: t.method.clone(),
                amount_paisa: t.amount_paisa,
                reference,
            })
        })
        .collect()
}

fn tender_json(t: &TenderInput) -> Value {
    let mut tender = json!({ "method": t.method, "amount_paisa": t.amount_paisa });
    if let Some(reference) = &t.reference {
        tender["reference"] = json!(reference);
    }
    tender
}

/// The sale's customer as it travels in the sale (sale.schema.json customer, Q-008).
fn customer_json(customer: &CustomerInput) -> Result<Value, Error> {
    match customer {
        CustomerInput::Existing { customer_id } => {
            if *customer_id < 1 {
                return Err(Error::Invalid("customer_id must be a server ID".into()));
            }
            Ok(json!({ "kind": "existing", "customer_id": customer_id }))
        }
        CustomerInput::New {
            client_uuid,
            name,
            phone,
        } => {
            let uuid_ok = uuid::Uuid::parse_str(client_uuid).is_ok()
                && client_uuid.len() == 36
                && client_uuid == &client_uuid.to_lowercase();
            if !uuid_ok {
                return Err(Error::Invalid(
                    "client_uuid must be a lowercase UUID".into(),
                ));
            }
            if name.is_empty() || phone.is_empty() {
                return Err(Error::Invalid(
                    "a new customer needs a name and a phone".into(),
                ));
            }
            Ok(json!({ "kind": "new", "client_uuid": client_uuid, "name": name, "phone": phone }))
        }
    }
}

/// Cached limit - cached balance - the device's own unposted udhaar, in i128 so it cannot
/// overflow; udhaar beyond it is refused (SYN-1).
fn credit_remaining_wide(limit: i64, balance: i64, unposted: i64) -> i128 {
    i128::from(limit) - i128::from(balance) - i128::from(unposted)
}

/// The credit remaining as shown, the same figure as the udhaar check, kept within i64.
fn credit_remaining(limit: i64, balance: i64, unposted: i64) -> i64 {
    let wide = credit_remaining_wide(limit, balance, unposted);
    i64::try_from(wide).unwrap_or(if wide < 0 { i64::MIN } else { i64::MAX })
}

fn new_customer_summary(client_uuid: String, name: String, phone: String) -> CustomerSummary {
    CustomerSummary {
        customer: CustomerInput::New {
            client_uuid,
            name: name.clone(),
            phone: phone.clone(),
        },
        name,
        phone: Some(phone),
        limit_paisa: 0,
        balance_paisa: 0,
        credit_remaining_paisa: 0,
    }
}

/// Keeps one sync-api.yaml CashierItem, from `/sync/state` or a profile change (SYN-7, PRM-1).
fn keep_cashier(tx: &rusqlite::Transaction<'_>, c: &Value) -> Result<(), Error> {
    tx.execute(
        "INSERT OR REPLACE INTO cashiers (user_id, name, role, pin_hash, photo) VALUES (?1, ?2, ?3, ?4, ?5)",
        params![
            int(c, "user_id")?,
            string(c, "name")?,
            string(c, "role")?,
            string(c, "pin_hash")?,
            nullable_string(c, "photo")?
        ],
    )?;
    Ok(())
}

/// Links each local customer not yet linked to the cached customer whose phone has the same
/// digits (Q-128, Q-149).
fn link_local_customers_by_phone(tx: &rusqlite::Transaction<'_>) -> Result<(), Error> {
    let unlinked: Vec<(String, String)> = {
        let mut stmt =
            tx.prepare("SELECT client_uuid, phone FROM local_customers WHERE customer_id IS NULL")?;
        let rows = stmt.query_map([], |r| Ok((r.get(0)?, r.get(1)?)))?;
        rows.collect::<Result<_, _>>()?
    };
    if unlinked.is_empty() {
        return Ok(());
    }
    let synced: Vec<(i64, String)> = {
        let mut stmt = tx.prepare(
            "SELECT customer_id, phone FROM credit_limits WHERE phone IS NOT NULL ORDER BY customer_id",
        )?;
        let rows = stmt.query_map([], |r| Ok((r.get(0)?, r.get(1)?)))?;
        rows.collect::<Result<_, _>>()?
    };
    for (client_uuid, phone) in unlinked {
        let digits = phone_digits(&phone);
        if digits.is_empty() {
            continue;
        }
        if let Some((customer_id, _)) = synced.iter().find(|(_, p)| phone_digits(p) == digits) {
            tx.execute(
                "UPDATE local_customers SET customer_id = ?1 WHERE client_uuid = ?2",
                params![customer_id, client_uuid],
            )?;
        }
    }
    Ok(())
}

/// Keeps one sync-api.yaml BillItem, replacing the bill and its lines.
fn keep_bill(tx: &rusqlite::Transaction<'_>, b: &Value) -> Result<(), Error> {
    let device_id = int(b, "device_id")?;
    let doc_id = string(b, "doc_id")?;
    let occurred_at = string(b, "occurred_at")?;
    let occurred_at_ms = clock::parse_rfc3339(&occurred_at)
        .ok_or_else(|| Error::Protocol("bill occurred_at is not RFC 3339".into()))?;
    tx.execute(
        "INSERT OR REPLACE INTO bills (device_id, doc_id, receipt_number, occurred_at, occurred_at_ms, customer_id, total_paisa, udhaar_paisa, voided)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9)",
        params![
            device_id,
            doc_id,
            string(b, "receipt_number")?,
            occurred_at,
            occurred_at_ms,
            b.get("customer_id").and_then(Value::as_i64),
            int(b, "total_paisa")?,
            int(b, "udhaar_paisa")?,
            boolean(b, "voided")
        ],
    )?;
    tx.execute(
        "DELETE FROM bill_lines WHERE device_id = ?1 AND doc_id = ?2",
        params![device_id, doc_id],
    )?;
    for l in list(b, "lines") {
        // An item not in the catalog is kept as on this counter's own bills (record_own_bill), not
        // under the suspense product (CAT-3, Q-241).
        let product_id = if boolean(l, "provisional") {
            0
        } else {
            int(l, "product_id")?
        };
        tx.execute(
            "INSERT OR REPLACE INTO bill_lines (device_id, doc_id, line_id, product_id, pack_units, quantity_base_units, paid_paisa, returned_base_units)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)",
            params![
                device_id,
                doc_id,
                string(l, "line_id")?,
                product_id,
                int(l, "pack_units")?,
                int(l, "quantity_base_units")?,
                int(l, "paid_paisa")?,
                int(l, "returned_base_units")?
            ],
        )?;
    }
    Ok(())
}

fn set_meta_in(tx: &rusqlite::Transaction<'_>, key: &str, value: &str) -> Result<(), Error> {
    tx.execute(
        "INSERT INTO meta (key, value) VALUES (?1, ?2)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        params![key, value],
    )?;
    Ok(())
}

fn list<'a>(value: &'a Value, key: &str) -> impl Iterator<Item = &'a Value> {
    value
        .get(key)
        .and_then(Value::as_array)
        .into_iter()
        .flatten()
}

fn int(value: &Value, key: &str) -> Result<i64, Error> {
    value
        .get(key)
        .and_then(Value::as_i64)
        .ok_or_else(|| Error::Protocol(format!("{key} is not an integer")))
}

fn string(value: &Value, key: &str) -> Result<String, Error> {
    value
        .get(key)
        .and_then(Value::as_str)
        .map(str::to_string)
        .ok_or_else(|| Error::Protocol(format!("{key} is not a string")))
}

/// A key that must be present, holding a string or null.
fn nullable_string<'a>(value: &'a Value, key: &str) -> Result<Option<&'a str>, Error> {
    match value.get(key) {
        Some(Value::Null) => Ok(None),
        Some(Value::String(s)) => Ok(Some(s)),
        _ => Err(Error::Protocol(format!("{key} is not a string or null"))),
    }
}

fn boolean(value: &Value, key: &str) -> bool {
    value.get(key).and_then(Value::as_bool).unwrap_or(false)
}

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}

/// A 32-byte public key sent as base64url (sync-api.yaml Base64Url), checked and kept as such.
fn b64_key(text: &str, name: &str) -> Result<String, Error> {
    match URL_SAFE_NO_PAD.decode(text) {
        Ok(key) if key.len() == 32 => Ok(URL_SAFE_NO_PAD.encode(key)),
        _ => Err(Error::Protocol(format!("{name} is not a 32-byte key"))),
    }
}

/// What a held document is on the Bills screen: "sale", "return", "exchange" (a return with new
/// lines), "cancel" or "void"; None for other documents (Q-165).
fn document_kind(doc: &HeldDocument) -> Option<String> {
    match doc.doc_type.as_str() {
        "sale" => Some("sale".into()),
        "sale_cancel" => Some("cancel".into()),
        "sale_void" => Some("void".into()),
        "return" => {
            let json: Value = serde_json::from_slice(&doc.bytes).ok()?;
            let exchange = json["body"]["new_lines"]
                .as_array()
                .is_some_and(|l| !l.is_empty());
            Some(if exchange { "exchange" } else { "return" }.into())
        }
        _ => None,
    }
}

/// The original bill's receipt number of a return, exchange, cancellation or void.
fn original_receipt(body: &Value) -> Option<String> {
    body.get("original")
        .and_then(|o| o.get("receipt_number"))
        .and_then(Value::as_str)
        .map(str::to_string)
}
