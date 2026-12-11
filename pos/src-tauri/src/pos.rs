//! The shell: registration, sales with tenders, pay-outs, shifts and cash closing, printing
//! and sync (SYN-2, SYN-3, SYN-5, SYN-6, ACC-1, ACC-4; envelope.md, sale.schema.json,
//! payout.schema.json, shift_close.schema.json, sync-api.yaml).

use std::path::Path;
use std::time::SystemTime;

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signer, SigningKey};
use rusqlite::{params, OptionalExtension, TransactionBehavior};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};

use crate::clock;
use crate::db::{HeldDocument, LocalDb};
use crate::keystore::KeyStore;
use crate::printer::{self, Printer, Receipt, ReceiptLine};
use crate::transport::{HttpRequest, Transport};
use crate::Error;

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

/// Pay-out reasons (payout.schema.json, Q-063).
const PAYOUT_REASONS: [&str; 4] = ["supplier", "expense", "owner_drawing", "other"];

/// The inputs for the pack MRP of an unconfirmed batch (STK-2 pricing, Q-060, Q-061): the
/// lowest printed MRP among the product's synced batches that are not presumed gone (NULL with
/// no such batch), the product's largest pack_units, and the pack's reference MRP. Expects the
/// pack as `k`; yields three columns.
const MRP_SQL: &str = "(SELECT min(b.printed_mrp_paisa) FROM batches b
         WHERE b.product_id = k.product_id AND b.presumed_gone = 0),
        (SELECT max(k2.pack_units) FROM packs k2 WHERE k2.product_id = k.product_id),
        k.reference_mrp_paisa";

/// The pack MRP: a batch's printed MRP is for the product's largest pack, prorated to a smaller
/// pack as `intdiv(printed MRP x pack_units, largest pack_units)`, rounded down (Q-061); with
/// no batch, the pack's reference MRP (Q-060).
fn pack_mrp(
    batch_mrp_paisa: Option<i64>,
    pack_units: i64,
    largest_pack_units: i64,
    reference_mrp_paisa: i64,
) -> Result<i64, Error> {
    let Some(batch_mrp) = batch_mrp_paisa else {
        return Ok(reference_mrp_paisa);
    };
    if pack_units < 1 || largest_pack_units < pack_units {
        return Err(Error::Invalid("pack_units out of range".into()));
    }
    let mrp = i128::from(batch_mrp) * i128::from(pack_units) / i128::from(largest_pack_units);
    i64::try_from(mrp).map_err(|_| Error::Invalid("pack MRP too large".into()))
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

/// The device identity issued at registration (sync-api.yaml RegisterResponse).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Identity {
    pub device_id: i64,
    pub branch_code: String,
    pub device_code: String,
    pub install_epoch: i64,
    pub device_token: String,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct SaleLineInput {
    pub pack_id: i64,
    pub quantity_base_units: i64,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct SaleInput {
    pub cashier_user_id: i64,
    pub lines: Vec<SaleLineInput>,
    /// As entered; empty means the whole total in cash (none for a zero total), as in slice 4.
    #[serde(default)]
    pub tenders: Vec<TenderInput>,
    #[serde(default)]
    pub customer: Option<CustomerInput>,
    /// Cash rounding on this bill as entered; the total is the lines plus this (ACC-4).
    #[serde(default)]
    pub cash_rounding_paisa: i64,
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
}

pub struct Pos {
    db: LocalDb,
    keys: Box<dyn KeyStore>,
    printer: Box<dyn Printer>,
    transport: Box<dyn Transport>,
    utc_offset_minutes: i32,
}

impl Pos {
    pub fn open(
        db_path: &Path,
        keys: Box<dyn KeyStore>,
        printer: Box<dyn Printer>,
        transport: Box<dyn Transport>,
    ) -> Result<Pos, Error> {
        let db = LocalDb::open(db_path, keys.as_ref())?;
        Ok(Pos {
            db,
            keys,
            printer,
            transport,
            utc_offset_minutes: 0,
        })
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
    /// identity and epoch from the server (SYN-3, SYN-7). Earlier epochs' documents stay held.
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
        self.db
            .set_meta("identity", &serde_json::to_string(&identity)?)?;
        // A new install pulls full state on its next sync.
        self.db.delete_meta("cursor")?;
        self.observe_server_epoch(&reply)?;
        Ok(identity)
    }

    /// Packs that can be sold, from synced state.
    pub fn catalog(&self) -> Result<Vec<CatalogPack>, Error> {
        let sql = format!(
            "SELECT k.id, k.product_id, p.name, k.gtin, k.pack_units, {MRP_SQL}, pp.selling_price_paisa
             FROM packs k JOIN products p ON p.id = k.product_id
             LEFT JOIN pack_prices pp ON pp.pack_id = k.id
             ORDER BY p.name, k.id"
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
                r.get::<_, i64>(7)?,
                r.get::<_, Option<i64>>(8)?,
            ))
        })?;
        let mut packs = Vec::new();
        for row in rows {
            let (
                pack_id,
                product_id,
                name,
                gtin,
                pack_units,
                batch_mrp,
                largest,
                reference,
                branch,
            ) = row?;
            let mrp = pack_mrp(batch_mrp, pack_units, largest, reference)?;
            packs.push(CatalogPack {
                pack_id,
                product_id,
                name,
                gtin,
                pack_units,
                pack_price_paisa: pack_price(branch, mrp),
            });
        }
        Ok(packs)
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
    pub fn complete_sale(&mut self, sale: &SaleInput) -> Result<CompletedSale, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;

        if sale.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        if sale.lines.is_empty() || sale.lines.len() > 500 {
            return Err(Error::Invalid("a sale has 1 to 500 lines".into()));
        }
        if sale.cash_rounding_paisa.abs() > MAX_MONEY {
            return Err(Error::Invalid("cash rounding out of range".into()));
        }
        let lines = sale
            .lines
            .iter()
            .map(|l| self.price(l))
            .collect::<Result<Vec<_>, _>>()?;
        let total_paisa = lines
            .iter()
            .try_fold(0i64, |sum, l| sum.checked_add(l.amount_paisa))
            .and_then(|sum| sum.checked_add(sale.cash_rounding_paisa))
            .filter(|t| (0..=MAX_MONEY).contains(t))
            .ok_or_else(|| Error::Invalid("bill total out of range".into()))?;

        let tenders = tenders_for(&sale.tenders, total_paisa)?;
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

        let body_lines: Vec<Value> = lines
            .iter()
            .map(|l| {
                json!({
                    "line_id": l.line_id,
                    "item": { "kind": "product", "product_id": l.product_id, "pack_id": l.pack_id, "conversion_version": l.conversion_version },
                    "quantity_base_units": l.quantity,
                    "pack_units": l.pack_units,
                    "pack_mrp_paisa": l.pack_mrp_paisa,
                    "pack_price_paisa": l.pack_price_paisa,
                    "line_amount_paisa": l.amount_paisa,
                    "discount_paisa": 0,
                    "batch_source": "unconfirmed",
                    "tax_treatment": { "profile": "unregistered_retailer", "output_tax_paisa": 0 },
                    "rx": { "capture_level": "none" },
                })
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

        let saved = self.save_document(
            &identity,
            &signing,
            "sale",
            true,
            |_, _| Ok(body),
            |tx, doc_id, shift| {
                for l in &lines {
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

        let receipt = Receipt {
            receipt_number: saved.receipt_number.clone(),
            occurred_at: saved.occurred_at,
            lines: lines
                .iter()
                .map(|l| ReceiptLine {
                    name: l.name.clone(),
                    quantity_base_units: l.quantity,
                    amount_paisa: l.amount_paisa,
                })
                .collect(),
            total_paisa,
        };
        let printed = self.printer.print(&printer::escpos(&receipt)).is_ok();

        Ok(CompletedSale {
            doc_id: saved.doc_id,
            receipt_number: saved.receipt_number,
            install_epoch: saved.install_epoch,
            device_sequence: saved.device_sequence,
            total_paisa,
            printed,
        })
    }

    /// Records a pay-out from the till as a signed document, offline like a sale; no approval
    /// in R1 (ACC-4, SYN-1, Q-063). Never calls the transport.
    pub fn record_payout(&mut self, payout: &PayoutInput) -> Result<CompletedPayout, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;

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
            "payout",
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

    /// Opens a shift with its opening float. At most one shift is open (SYN-6, Q-064).
    pub fn open_shift(&mut self, opening_float_paisa: i64) -> Result<Shift, Error> {
        if !(0..=MAX_MONEY).contains(&opening_float_paisa) {
            return Err(Error::Invalid("opening float out of range".into()));
        }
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
            SystemTime::now(),
            self.utc_offset_minutes,
        )?;
        tx.commit()?;
        Ok(shift.public())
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

        let mut closing: Option<ShiftClosing> = None;
        let saved = self.save_document(
            &identity,
            &signing,
            "shift_close",
            false,
            |tx, shift| {
                let tender_totals = shift_tender_totals(tx, &shift.shift_id)?;
                let cash: i64 = tender_totals
                    .iter()
                    .filter(|t| t.method == "cash")
                    .map(|t| t.amount_paisa)
                    .sum();
                let refund_total_paisa = 0;
                let expected_cash_paisa = shift
                    .opening_float_paisa
                    .checked_add(cash)
                    .and_then(|e| e.checked_sub(shift.payout_total_paisa))
                    .and_then(|e| e.checked_sub(refund_total_paisa))
                    .filter(|e| e.abs() <= MAX_MONEY)
                    .ok_or_else(|| Error::Invalid("expected cash out of range".into()))?;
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
        Ok(closing)
    }

    /// Customers whose name or phone contains `query`, ignoring case: the synced customers
    /// and this device's customers not yet linked to a server ID (SYN-1, Q-073, Q-075). A
    /// linked customer appears once, as the existing customer. Never calls the transport.
    pub fn search_customers(&self, query: &str) -> Result<Vec<CustomerSummary>, Error> {
        let needle = query.trim().to_lowercase();
        let matches = |name: &str, phone: Option<&str>| {
            name.to_lowercase().contains(&needle)
                || phone.is_some_and(|p| p.to_lowercase().contains(&needle))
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
        let phone = phone.trim();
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
        let seed = self
            .keys
            .get(SIGNING_KEY)
            .map_err(Error::KeyStore)?
            .ok_or(Error::NotRegistered)?;
        let seed: [u8; 32] = seed
            .get(..32)
            .and_then(|s| s.try_into().ok())
            .ok_or_else(|| Error::KeyStore("the device key is not 32 bytes".into()))?;
        Ok(SigningKey::from_bytes(&seed))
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
    /// not yet in the cached balance (SYN-1, Q-066).
    fn own_unposted_udhaar(&self, identity: &Identity, customer_id: i64) -> Result<i64, Error> {
        Ok(self.db.conn.query_row(
            "SELECT coalesce(sum(u.amount_paisa), 0)
             FROM document_udhaar u
             JOIN documents d ON d.doc_id = u.doc_id
             LEFT JOIN posted_through t ON t.device_id = ?2 AND t.install_epoch = d.install_epoch
             WHERE u.customer_id = ?1 AND d.device_sequence > coalesce(t.device_sequence, 0)",
            params![customer_id, identity.device_id],
            |r| r.get(0),
        )?)
    }

    /// Builds, signs and saves one document in a single committed, fully synced transaction
    /// (SYN-2): the next device sequence, the open shift (opened with a float of 0 when none is
    /// open and `open_if_none`, Q-064) and its business date, then `after` for the document's
    /// own rows. These bytes are kept and re-sent unchanged forever (TXN-2).
    fn save_document<B, A>(
        &mut self,
        identity: &Identity,
        signing: &SigningKey,
        doc_type: &str,
        open_if_none: bool,
        body: B,
        after: A,
    ) -> Result<Saved, Error>
    where
        B: FnOnce(&rusqlite::Transaction<'_>, &ShiftRow) -> Result<Value, Error>,
        A: FnOnce(&rusqlite::Transaction<'_>, &str, &ShiftRow) -> Result<(), Error>,
    {
        let now = SystemTime::now();
        let (occurred_at, _) = clock::local(now, self.utc_offset_minutes);
        let captured_offline = self.db.meta("online")?.as_deref() != Some("1");
        let doc_id = uuid::Uuid::now_v7().to_string();
        let epoch = identity.install_epoch;

        let tx = self
            .db
            .conn
            .transaction_with_behavior(TransactionBehavior::Immediate)?;

        let shift = match open_shift_in(&tx)? {
            Some(shift) => shift,
            None if open_if_none => new_shift_in(&tx, 0, now, self.utc_offset_minutes)?,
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
            "schema_version": 1,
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
            "INSERT INTO documents (doc_id, install_epoch, device_sequence, receipt_number, doc_type, bytes, signature, saved_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)",
            params![doc_id, epoch, sequence, receipt_number, doc_type, bytes, signature, clock::unix_seconds(now)],
        )?;
        after(&tx, &doc_id, &shift)?;
        tx.execute(
            "INSERT INTO sequences (install_epoch, last_sequence) VALUES (?1, ?2)
             ON CONFLICT (install_epoch) DO UPDATE SET last_sequence = excluded.last_sequence",
            params![epoch, sequence],
        )?;
        // synchronous = FULL: the commit is on disk when this returns.
        tx.commit()?;

        Ok(Saved {
            doc_id,
            receipt_number,
            install_epoch: epoch,
            device_sequence: sequence,
            occurred_at,
            shift,
        })
    }

    /// Price of one line. The pack MRP is the lowest MRP that may be on hand, prorated from the
    /// product's largest pack (STK-2, Q-060, Q-061; no
    /// batch is scanned or picked in this slice); the pack price is the branch price, never
    /// above that MRP; the amount is rounded down once for the line (SAF-2, Q-059).
    fn price(&self, line: &SaleLineInput) -> Result<PricedLine, Error> {
        if line.quantity_base_units < 1 || line.quantity_base_units > MAX_QUANTITY {
            return Err(Error::Invalid(format!(
                "quantity must be 1 to {MAX_QUANTITY} base units"
            )));
        }
        let sql = format!(
            "SELECT k.product_id, p.name, k.conversion_version, k.pack_units, {MRP_SQL}, pp.selling_price_paisa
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
                    r.get::<_, i64>(6)?,
                    r.get::<_, Option<i64>>(7)?,
                ))
            })
            .optional()?
            .ok_or(Error::UnknownPack(line.pack_id))?;
        let (
            product_id,
            name,
            conversion_version,
            pack_units,
            batch_mrp,
            largest,
            reference,
            branch_price,
        ) = row;
        let mrp = pack_mrp(batch_mrp, pack_units, largest, reference)?;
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
        let purged = tx.execute(
            "DELETE FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1",
            params![cutoff],
        )?;
        tx.commit()?;
        Ok(purged)
    }

    /// Sends every unacknowledged document (batches of at most 100, the exact bytes first
    /// saved), then pulls state from the stored cursor. If the server epoch changed, every held
    /// document is sent again and full state is pulled (SYN-5).
    pub fn sync(&mut self) -> Result<(), Error> {
        let identity = self.require_identity()?;
        let mut epoch_changed = false;

        let result = self
            .send_held(&identity, &mut epoch_changed)
            .and_then(|_| self.pull_state(&identity, &mut epoch_changed));
        let result = if epoch_changed {
            result
                .and_then(|_| self.send_held(&identity, &mut epoch_changed))
                .and_then(|_| self.pull_state(&identity, &mut epoch_changed))
        } else {
            result
        };

        let reached = !matches!(result, Err(Error::Offline(_)));
        self.db
            .set_meta("online", if reached { "1" } else { "0" })?;
        result
    }

    fn send_held(&mut self, identity: &Identity, epoch_changed: &mut bool) -> Result<(), Error> {
        let held: Vec<HeldDocument> = self
            .db
            .held_documents()?
            .into_iter()
            .filter(|d| !d.acknowledged)
            .collect();

        for batch in held.chunks(BATCH_SIZE) {
            let items: Vec<Value> = batch
                .iter()
                .map(|d| {
                    json!({
                        "doc_id": d.doc_id,
                        "doc_type": d.doc_type,
                        "schema_version": 1,
                        "install_epoch": d.install_epoch,
                        "device_sequence": d.device_sequence,
                        "bytes": URL_SAFE_NO_PAD.encode(&d.bytes),
                        "signature": URL_SAFE_NO_PAD.encode(&d.signature),
                    })
                })
                .collect();
            let body = serde_json::to_vec(&json!({ "documents": items }))?;
            let (status, raw) = self.call(
                "POST",
                "/sync/documents",
                vec![],
                Some(identity.device_token.clone()),
                Some(body),
            )?;
            let reply = Self::ok_json(status, &raw)?;
            if self.observe_server_epoch(&reply)? {
                *epoch_changed = true;
            }

            let results = reply
                .get("results")
                .and_then(Value::as_array)
                .ok_or_else(|| Error::Protocol("results missing".into()))?;
            let now = clock::unix_seconds(SystemTime::now());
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
        }
        Ok(())
    }

    fn pull_state(&mut self, identity: &Identity, epoch_changed: &mut bool) -> Result<(), Error> {
        let cursor = self.db.meta("cursor")?;
        let query = cursor
            .iter()
            .map(|c| ("cursor".to_string(), c.clone()))
            .collect();
        let (status, raw) = self.call(
            "GET",
            "/sync/state",
            query,
            Some(identity.device_token.clone()),
            None,
        )?;
        let reply = Self::ok_json(status, &raw)?;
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
                 DELETE FROM batches; DELETE FROM stock; DELETE FROM credit_limits;",
            )?;
        }
        for p in list(changes, "products") {
            tx.execute(
                "INSERT OR REPLACE INTO products (id, name, linked, capture_level, controlled) VALUES (?1, ?2, ?3, ?4, ?5)",
                params![int(p, "id")?, string(p, "name")?, boolean(p, "linked"), string(p, "capture_level")?, boolean(p, "controlled")],
            )?;
        }
        for k in list(changes, "packs") {
            tx.execute(
                "INSERT OR REPLACE INTO packs (id, product_id, gtin, pack_units, conversion_version, reference_mrp_paisa)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
                params![
                    int(k, "id")?,
                    int(k, "product_id")?,
                    k.get("gtin").and_then(Value::as_str),
                    int(k, "pack_units")?,
                    int(k, "conversion_version")?,
                    int(k, "reference_mrp_paisa")?
                ],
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
                "INSERT OR REPLACE INTO batches (batch_id, product_id, number, expiry, printed_mrp_paisa, presumed_gone, recalled)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
                params![
                    int(b, "batch_id")?,
                    int(b, "product_id")?,
                    string(b, "number")?,
                    string(b, "expiry")?,
                    int(b, "printed_mrp_paisa")?,
                    boolean(b, "presumed_gone"),
                    boolean(b, "recalled")
                ],
            )?;
        }
        for s in list(changes, "stock_snapshot") {
            tx.execute(
                "INSERT OR REPLACE INTO stock (product_id, stock_state, quantity_base_units) VALUES (?1, ?2, ?3)",
                params![int(s, "product_id")?, string(s, "stock_state")?, int(s, "quantity_base_units")?],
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
        for d in list(changes, "deletions") {
            let sql = match d.get("entity").and_then(Value::as_str) {
                Some("product") => "DELETE FROM products WHERE id = ?1",
                Some("pack") => "DELETE FROM packs WHERE id = ?1",
                Some("pack_price") => "DELETE FROM pack_prices WHERE pack_id = ?1",
                Some("batch") => "DELETE FROM batches WHERE batch_id = ?1",
                _ => continue,
            };
            tx.execute(sql, params![int(d, "id")?])?;
        }
        tx.execute("DELETE FROM posted_through", [])?;
        for m in list(&reply, "posted_through") {
            tx.execute(
                "INSERT OR REPLACE INTO posted_through (device_id, install_epoch, device_sequence) VALUES (?1, ?2, ?3)",
                params![int(m, "device_id")?, int(m, "install_epoch")?, int(m, "device_sequence")?],
            )?;
        }
        set_meta_in(&tx, "cursor", &next_cursor)?;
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
        &self,
        method: &str,
        path: &str,
        query: Vec<(String, String)>,
        bearer: Option<String>,
        body: Option<Vec<u8>>,
    ) -> Result<(u16, Vec<u8>), Error> {
        let response = self
            .transport
            .send(HttpRequest {
                method: method.to_string(),
                path: path.to_string(),
                query,
                bearer,
                body,
            })
            .map_err(Error::Offline)?;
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

/// A shift row in the device database with its running totals (SYN-6).
struct ShiftRow {
    shift_id: String,
    opened_at: String,
    business_date: String,
    opening_float_paisa: i64,
    sale_count: i64,
    payout_total_paisa: i64,
}

impl ShiftRow {
    fn public(&self) -> Shift {
        Shift {
            shift_id: self.shift_id.clone(),
            opened_at: self.opened_at.clone(),
            opening_float_paisa: self.opening_float_paisa,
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
}

fn open_shift_in(tx: &rusqlite::Transaction<'_>) -> Result<Option<ShiftRow>, Error> {
    Ok(tx
        .query_row(
            "SELECT shift_id, opened_at, business_date, opening_float_paisa, sale_count, payout_total_paisa
             FROM shifts WHERE closing_doc_id IS NULL",
            [],
            |r| {
                Ok(ShiftRow {
                    shift_id: r.get(0)?,
                    opened_at: r.get(1)?,
                    business_date: r.get(2)?,
                    opening_float_paisa: r.get(3)?,
                    sale_count: r.get(4)?,
                    payout_total_paisa: r.get(5)?,
                })
            },
        )
        .optional()?)
}

/// Opens a shift: its ID, the device's local time and business date, and the opening float.
fn new_shift_in(
    tx: &rusqlite::Transaction<'_>,
    opening_float_paisa: i64,
    now: SystemTime,
    utc_offset_minutes: i32,
) -> Result<ShiftRow, Error> {
    let (opened_at, business_date) = clock::local(now, utc_offset_minutes);
    let shift = ShiftRow {
        shift_id: uuid::Uuid::now_v7().to_string(),
        opened_at,
        business_date,
        opening_float_paisa,
        sale_count: 0,
        payout_total_paisa: 0,
    };
    tx.execute(
        "INSERT INTO shifts (shift_id, opened_at, business_date, opening_float_paisa) VALUES (?1, ?2, ?3, ?4)",
        params![shift.shift_id, shift.opened_at, shift.business_date, shift.opening_float_paisa],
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
