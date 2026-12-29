//! Returns, exchanges, cancellations and voids at the counter (RET-1, RET-2, RET-3, PRM-2,
//! SYN-6; Q-162; return.schema.json, sale_cancel.schema.json, sale_void.schema.json), and online
//! approvals (sync-api.yaml POST /approvals).
//!
//! Bills come from `/sync/state` `bills` (the store's last 90 days, with what was returned of
//! each line) and from this counter's own sales, kept as they are saved. This counter's returns
//! and reversals not yet posted are counted on top, above the posted-through mark, like stock.

use std::collections::HashMap;

use rusqlite::{params, OptionalExtension};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};

use super::{
    int, list, record_own_bill, request, request_approval_through, sale_line_json, string,
    tender_json, tenders_for, CompletedSale, CustomerInput, Identity, Owned, Pos, SaleInput,
    SaleLineInput, Saved, MAX_MONEY, MAX_QUANTITY,
};
use crate::clock;
use crate::db::HeldDocument;
use crate::journal;
use crate::printer::{self, ReceiptLine, RefundSlip};
use crate::transport::HttpRequest;
use crate::Error;
use ed25519_dalek::SigningKey;

/// The offline refund cap until the server sends the store's (core-tables.md
/// tenants.offline_refund_cap_paisa default, Q-162).
const DEFAULT_OFFLINE_REFUND_CAP_PAISA: i64 = 500_000;

/// Reasons for a return without a bill (return.schema.json `reason`).
const NO_BILL_REASONS: [&str; 5] = [
    "wrong_medicine",
    "damaged",
    "near_expiry",
    "doctor_changed",
    "other",
];

/// Actions an approval can be asked for (sync-api.yaml ApprovalRequest, Q-162).
const APPROVAL_ACTIONS: [&str; 3] = ["return_without_bill", "void_bill", "stock_override"];

/// A reason or note is 1 to 200 characters (return, sale_void and sale_cancel schemas).
const MAX_REASON_CHARS: usize = 200;

/// A line given back from a bill, by the sale line's `line_id`.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct ReturnLineInput {
    pub original_line_id: String,
    pub quantity_base_units: i64,
}

/// A return against a bill, found by its printed receipt number (RET-1).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct ReturnInput {
    pub cashier_user_id: i64,
    pub receipt_number: String,
    pub lines: Vec<ReturnLineInput>,
}

/// The items given back in an exchange, credited against the new sale's lines (RET-1).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct ExchangeCredit {
    pub receipt_number: String,
    pub lines: Vec<ReturnLineInput>,
}

/// A return without a bill (RET-2): the medicines by pack, refunded at the current price, with a
/// reason and an approval from `request_approval("return_without_bill", ..)`.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct NoBillReturnInput {
    pub cashier_user_id: i64,
    pub lines: Vec<SaleLineInput>,
    pub reason: String,
    #[serde(default)]
    pub reason_note: Option<String>,
    pub approval_id: String,
}

/// A bill to return against (RET-1).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct FoundBill {
    pub device_id: i64,
    pub doc_id: String,
    pub receipt_number: String,
    pub occurred_at: String,
    pub customer_id: Option<i64>,
    /// The customer's name from the cached customers, when known.
    pub customer_name: Option<String>,
    pub total_paisa: i64,
    pub udhaar_paisa: i64,
    /// A bill of this counter.
    pub own: bool,
    /// On the server: another counter's bill, or one of this counter's that was acknowledged.
    /// Synced bills are voided, unsynced own bills cancelled (RET-3).
    pub synced: bool,
    pub voided: bool,
    pub lines: Vec<FoundBillLine>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct FoundBillLine {
    pub line_id: String,
    pub product_id: i64,
    pub name: String,
    pub pack_units: i64,
    pub quantity_base_units: i64,
    /// What was paid for the line: its amount less its discount.
    pub paid_paisa: i64,
    /// Sold, less what was returned on the server and by this counter since.
    pub remaining_base_units: i64,
}

/// A saved return, cancellation or void; `printed` is false when the slip did not print.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CompletedRefund {
    pub doc_id: String,
    pub receipt_number: String,
    pub device_sequence: i64,
    /// The whole refund: off khata plus cash.
    pub refund_paisa: i64,
    pub cash_refund_paisa: i64,
    pub khata_refund_paisa: i64,
    pub printed: bool,
}

/// A bill as kept, with this counter's unposted returns and reversals counted.
struct BillState {
    device_id: i64,
    doc_id: String,
    receipt_number: String,
    occurred_at: String,
    customer_id: Option<i64>,
    total_paisa: i64,
    udhaar_paisa: i64,
    own: bool,
    synced: bool,
    voided: bool,
    lines: Vec<LineState>,
}

struct LineState {
    line_id: String,
    product_id: i64,
    name: String,
    pack_units: i64,
    quantity: i64,
    paid: i64,
    returned: i64,
    /// What returns took of the line so far: the server's returns at the floor rule, and this
    /// counter's unposted ones as refunded.
    refunded: i64,
}

impl LineState {
    /// An item not in the catalog, kept with product_id 0: reversed with its bill, never returned
    /// on its own (CAT-3, Q-214).
    fn provisional(&self) -> bool {
        self.product_id == 0
    }

    fn remaining(&self) -> i64 {
        (self.quantity - self.returned).max(0)
    }

    /// The refund for `units` of the line: units x paid / sold, rounded down; the return that
    /// takes the line's last units gets the rest of what was paid (return.schema.json, Q-162).
    fn refund(&self, units: i64) -> i64 {
        if units >= self.remaining() {
            (self.paid - self.refunded).max(0)
        } else {
            floor_share(units, self.paid, self.quantity)
        }
    }
}

impl BillState {
    /// The udhaar of the bill not yet refunded: refunds come off the khata first (Q-162).
    fn udhaar_left(&self) -> i64 {
        let refunded: i64 = self.lines.iter().map(|l| l.refunded).sum();
        (self.udhaar_paisa - refunded).max(0)
    }

    /// (off khata, cash) for a refund on this bill.
    fn split(&self, refund: i64) -> (i64, i64) {
        let khata = if self.customer_id.is_some() {
            refund.min(self.udhaar_left())
        } else {
            0
        };
        (khata, refund - khata)
    }

    fn original_json(&self) -> Value {
        json!({ "sale_doc_id": self.doc_id, "receipt_number": self.receipt_number })
    }
}

/// floor(units x paid / quantity), without overflow.
fn floor_share(units: i64, paid: i64, quantity: i64) -> i64 {
    if quantity <= 0 {
        return 0;
    }
    i64::try_from(i128::from(units) * i128::from(paid) / i128::from(quantity)).unwrap_or(0)
}

/// The approval in the server's answer to POST /approvals.
pub(super) fn approval_id(status: u16, raw: &[u8]) -> Result<String, Error> {
    if status != 201 {
        Pos::ok_json(status, raw)?;
        return Err(Error::Protocol(format!("approval answered {status}")));
    }
    let reply: Value = serde_json::from_slice(raw)?;
    reply
        .get("approval_id")
        .and_then(Value::as_str)
        .filter(|id| is_uuid(id))
        .map(str::to_string)
        .ok_or_else(|| Error::Protocol("approval_id missing".into()))
}

/// Cash paid back is rounded down to the whole rupee (ACC-4, Q-268): (cash, rounding).
fn round_down(cash: i64) -> (i64, i64) {
    let rounding = cash.max(0) % 100;
    (cash - rounding, rounding)
}

/// Refund tenders: the khata part as negative udhaar, then the cash part (Q-162).
fn refund_tenders(khata: i64, cash: i64) -> Vec<Value> {
    let mut tenders = Vec::new();
    if khata > 0 {
        tenders.push(json!({ "method": "udhaar", "amount_paisa": -khata }));
    }
    if cash > 0 {
        tenders.push(json!({ "method": "cash", "amount_paisa": -cash }));
    }
    tenders
}

/// A device UUID as the schemas write it: lower-case hex, 8-4-4-4-12.
fn is_uuid(text: &str) -> bool {
    text.len() == 36
        && text.char_indices().all(|(i, c)| match i {
            8 | 13 | 18 | 23 => c == '-',
            _ => c.is_ascii_digit() || ('a'..='f').contains(&c),
        })
}

/// A reason or note trimmed, 1 to 200 characters.
fn reason_text(text: &str, what: &str) -> Result<String, Error> {
    let text = text.trim();
    if text.is_empty() || text.chars().count() > MAX_REASON_CHARS {
        return Err(Error::Invalid(format!(
            "{what} is 1 to {MAX_REASON_CHARS} characters"
        )));
    }
    Ok(text.to_string())
}

/// What a refund does to the open shift's figures (SYN-6, Q-162).
#[derive(Clone, Copy)]
enum Counter {
    Return,
    Void,
    Cancel,
}

impl Counter {
    fn column(self) -> &'static str {
        match self {
            Counter::Return => "return_count",
            Counter::Void => "void_count",
            Counter::Cancel => "cancel_count",
        }
    }
}

/// Counts the document in its shift with the cash it paid back, what it took off khata and,
/// when it was taken offline, the cash for the offline refund cap.
fn count_refund(
    tx: &rusqlite::Transaction<'_>,
    shift_id: &str,
    counter: Counter,
    (khata, cash): (i64, i64),
    offline: bool,
) -> Result<(), Error> {
    tx.execute(
        &format!(
            "UPDATE shifts SET {col} = {col} + 1, refund_total_paisa = refund_total_paisa + ?2,
                    khata_refund_total_paisa = khata_refund_total_paisa + ?3,
                    offline_refund_paisa = offline_refund_paisa + ?4
             WHERE shift_id = ?1",
            col = counter.column()
        ),
        params![shift_id, cash, khata, if offline { cash } else { 0 }],
    )?;
    Ok(())
}

/// Keeps the lines a return took, so that the counter counts them until they post.
fn keep_returned(
    tx: &rusqlite::Transaction<'_>,
    doc_id: &str,
    bill: &BillState,
    taken: &[(usize, i64, i64)],
) -> Result<(), Error> {
    for (index, units, refund) in taken {
        tx.execute(
            "INSERT INTO document_returns (doc_id, bill_device_id, bill_doc_id, line_id, quantity_base_units, refund_paisa)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
            params![doc_id, bill.device_id, bill.doc_id, bill.lines[*index].line_id, units, refund],
        )?;
    }
    Ok(())
}

/// The khata part of a refund comes off the customer's balance at once (ACC-1).
fn keep_khata_refund(
    tx: &rusqlite::Transaction<'_>,
    doc_id: &str,
    customer_id: Option<i64>,
    khata: i64,
) -> Result<(), Error> {
    if let (Some(customer_id), true) = (customer_id, khata > 0) {
        tx.execute(
            "INSERT INTO document_udhaar (doc_id, customer_id, amount_paisa) VALUES (?1, ?2, ?3)",
            params![doc_id, customer_id, -khata],
        )?;
    }
    Ok(())
}

impl Pos {
    /// A bill of the store (last 90 days) or of this counter by its printed receipt number,
    /// spaces and case ignored; None when no such bill is kept (RET-1). Never calls the transport.
    pub fn find_bill(&self, receipt_number: &str) -> Result<Option<FoundBill>, Error> {
        let Some(bill) = self.bill_state(receipt_number)? else {
            return Ok(None);
        };
        let customer_name: Option<String> = match bill.customer_id {
            Some(id) => self
                .db
                .conn
                .query_row(
                    "SELECT name FROM credit_limits WHERE customer_id = ?1",
                    params![id],
                    |r| r.get(0),
                )
                .optional()?,
            None => None,
        };
        Ok(Some(FoundBill {
            device_id: bill.device_id,
            doc_id: bill.doc_id.clone(),
            receipt_number: bill.receipt_number.clone(),
            occurred_at: bill.occurred_at.clone(),
            customer_id: bill.customer_id,
            customer_name,
            total_paisa: bill.total_paisa,
            udhaar_paisa: bill.udhaar_paisa,
            own: bill.own,
            synced: bill.synced,
            voided: bill.voided,
            lines: bill
                .lines
                .iter()
                .filter(|l| !l.provisional())
                .map(|l| FoundBillLine {
                    line_id: l.line_id.clone(),
                    product_id: l.product_id,
                    name: l.name.clone(),
                    pack_units: l.pack_units,
                    quantity_base_units: l.quantity,
                    paid_paisa: l.paid,
                    remaining_base_units: l.remaining(),
                })
                .collect(),
        }))
    }

    /// How much more cash this shift may refund while the counter is offline: None online, where
    /// there is no cap (RET-1, Q-162).
    pub fn offline_refund_left(&self) -> Result<Option<i64>, Error> {
        if self.db.meta("online")?.as_deref() == Some("1") {
            return Ok(None);
        }
        Ok(Some(
            (self.offline_refund_cap()? - self.shift_offline_refunds()?).max(0),
        ))
    }

    /// Records a return against a bill as a signed `return` document, offline like a sale, and
    /// prints a refund slip (RET-1, Q-162). Each line is capped at what is left of it. The
    /// returned units go to quarantine on the server, never back on the shelf here. The bill's
    /// udhaar comes off the khata first, the rest is paid back in cash; offline, cash refunds are
    /// capped per shift. Never calls the transport.
    pub fn record_return(&mut self, input: &ReturnInput) -> Result<CompletedRefund, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;
        self.admit_new_document()?;
        if input.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        let bill = self.open_bill(&input.receipt_number)?;
        let taken = self.take_lines(&bill, &input.lines)?;
        let refund: i64 = taken.iter().map(|(_, _, r)| r).sum();
        let (khata, cash) = bill.split(refund);
        let (cash, rounding) = round_down(cash);
        let offline = self.check_offline_cap(cash)?;

        let mut body = json!({
            "cashier_user_id": input.cashier_user_id,
            "kind": "with_bill",
            "original": bill.original_json(),
            "returned_lines": self.returned_lines_json(&bill, &taken),
            "tenders": refund_tenders(khata, cash),
            "cash_rounding_paisa": rounding,
            "total_paisa": rounding - refund,
        });
        if khata > 0 {
            body["customer"] = json!({ "kind": "existing", "customer_id": bill.customer_id });
        }

        let saved = self.save_document(
            &identity,
            &signing,
            ("return", 1),
            true,
            |_, _| Ok(body),
            |tx, doc_id, shift| {
                keep_returned(tx, doc_id, &bill, &taken)?;
                keep_khata_refund(tx, doc_id, bill.customer_id, khata)?;
                count_refund(tx, &shift.shift_id, Counter::Return, (khata, cash), offline)
            },
        )?;
        let returned = Self::slip_lines(&bill, &taken);
        self.finish_refund(
            saved,
            input.cashier_user_id,
            ("RETURN", Some(bill.receipt_number.clone())),
            (returned, Vec::new(), 0),
            (khata, cash),
        )
    }

    /// Records a return without a bill (RET-2, Q-162): a reason, an approval given online, and
    /// the medicines refunded at their current price, in cash. The units go to quarantine on the
    /// server. Never calls the transport.
    pub fn record_return_without_bill(
        &mut self,
        input: &NoBillReturnInput,
    ) -> Result<CompletedRefund, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;
        self.admit_new_document()?;
        if input.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        let reason = input.reason.trim();
        if !NO_BILL_REASONS.contains(&reason) {
            return Err(Error::Invalid("Pick why the medicine came back.".into()));
        }
        let note = match input.reason_note.as_deref().map(str::trim) {
            None | Some("") => None,
            Some(note) => Some(reason_text(note, "a note")?),
        };
        if !is_uuid(&input.approval_id) {
            return Err(Error::Invalid(
                "A return without a bill needs an approval.".into(),
            ));
        }
        if input.lines.is_empty() || input.lines.len() > 500 {
            return Err(Error::Invalid("a return has 1 to 500 lines".into()));
        }
        let lines = input
            .lines
            .iter()
            .map(|l| self.price(l))
            .collect::<Result<Vec<_>, _>>()?;
        let refund = lines
            .iter()
            .try_fold(0i64, |sum, l| sum.checked_add(l.amount_paisa))
            .filter(|r| *r <= MAX_MONEY)
            .ok_or_else(|| Error::Invalid("refund out of range".into()))?;
        let (cash, rounding) = round_down(refund);
        let offline = self.check_offline_cap(cash)?;

        let returned: Vec<Value> = lines
            .iter()
            .map(|l| {
                json!({
                    "line_id": l.line_id,
                    "product_id": l.product_id,
                    "quantity_base_units": l.quantity,
                    "refund_paisa": l.amount_paisa,
                })
            })
            .collect();
        let mut body = json!({
            "cashier_user_id": input.cashier_user_id,
            "kind": "without_bill",
            "reason": reason,
            "approval_id": input.approval_id,
            "returned_lines": returned,
            "tenders": refund_tenders(0, cash),
            "cash_rounding_paisa": rounding,
            "total_paisa": rounding - refund,
        });
        if let Some(note) = &note {
            body["reason_note"] = json!(note);
        }

        let saved = self.save_document(
            &identity,
            &signing,
            ("return", 1),
            true,
            |_, _| Ok(body),
            |tx, _, shift| count_refund(tx, &shift.shift_id, Counter::Return, (0, cash), offline),
        )?;
        let slip_lines = lines
            .iter()
            .map(|l| ReceiptLine {
                name: l.name.clone(),
                quantity_base_units: l.quantity,
                amount_paisa: l.amount_paisa,
                batch: None,
            })
            .collect();
        self.finish_refund(
            saved,
            input.cashier_user_id,
            ("RETURN", None),
            (slip_lines, Vec::new(), 0),
            (0, cash),
        )
    }

    /// An exchange (RET-1, Q-162): the sale's lines and the items given back, saved as one
    /// `return` document. A positive difference is paid with the sale's tenders (all cash when
    /// none are entered); a negative one is paid back as a refund, the bill's udhaar first.
    pub(super) fn complete_exchange(
        &mut self,
        identity: &Identity,
        signing: &SigningKey,
        sale: &SaleInput,
    ) -> Result<CompletedSale, Error> {
        let credit = sale
            .exchange
            .as_ref()
            .ok_or_else(|| Error::Invalid("not an exchange".into()))?;
        if sale.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        if sale.lines.is_empty() || sale.lines.len() > 500 {
            return Err(Error::Invalid("an exchange has 1 to 500 new lines".into()));
        }
        if sale.lines.iter().any(|l| l.substitution.is_some()) {
            return Err(Error::Invalid("an exchange has no substitutes".into()));
        }
        if sale.promo_code.is_some() || sale.bill_name.is_some() {
            return Err(Error::Invalid(
                "an exchange has no promo code or name on the bill".into(),
            ));
        }
        let (lines, _, _) = self.priced_bill(sale)?;
        let bill = self.open_bill(&credit.receipt_number)?;
        let taken = self.take_lines(&bill, &credit.lines)?;
        let refund: i64 = taken.iter().map(|(_, _, r)| r).sum();
        let new_total = lines
            .iter()
            .try_fold(0i64, |sum, l| {
                sum.checked_add(l.amount_paisa - l.discount_paisa)
            })
            .ok_or_else(|| Error::Invalid("bill total out of range".into()))?;
        let total = new_total
            .checked_sub(refund)
            .and_then(|t| t.checked_add(sale.cash_rounding_paisa))
            .filter(|t| t.abs() <= MAX_MONEY)
            .ok_or_else(|| Error::Invalid("exchange total out of range".into()))?;

        // Collected (positive tenders) or paid back (khata first, then cash).
        // What is paid back is rounded here, since only the counter knows its cash part (Q-268).
        let (tenders, collected, (khata, cash), customer, rounding) = if total >= 0 {
            let tenders = tenders_for(&sale.tenders, total)?;
            super::check_rounding(sale.cash_rounding_paisa, &tenders)?;
            let udhaar: i64 = tenders
                .iter()
                .filter(|t| t.method == "udhaar")
                .map(|t| t.amount_paisa)
                .sum();
            let customer = match sale.customer.as_ref().map(|c| self.linked(c)).transpose()? {
                Some(CustomerInput::Existing { customer_id }) => Some(customer_id),
                Some(CustomerInput::New { .. }) if udhaar > 0 => {
                    return Err(Error::Invalid(
                        "a new customer has a credit limit of 0".into(),
                    ))
                }
                _ => None,
            };
            if udhaar > 0 {
                let customer_id =
                    customer.ok_or_else(|| Error::Invalid("udhaar needs a customer".into()))?;
                self.check_credit(identity, customer_id, udhaar)?;
            }
            let json: Vec<Value> = tenders.iter().map(tender_json).collect();
            (json, tenders, (0, 0), customer, sale.cash_rounding_paisa)
        } else {
            if !sale.tenders.is_empty() {
                return Err(Error::Invalid(
                    "the difference is paid back, not collected".into(),
                ));
            }
            let (khata, cash) = bill.split(refund - new_total);
            let (cash, rounding) = round_down(cash);
            let customer = if khata > 0 { bill.customer_id } else { None };
            (
                refund_tenders(khata, cash),
                Vec::new(),
                (khata, cash),
                customer,
                rounding,
            )
        };
        let total = new_total - refund + rounding;
        let offline = self.check_offline_cap(cash)?;
        let udhaar_collected: i64 = collected
            .iter()
            .filter(|t| t.method == "udhaar")
            .map(|t| t.amount_paisa)
            .sum();

        let new_lines: Vec<Value> = lines.iter().map(sale_line_json).collect();
        let mut body = json!({
            "cashier_user_id": sale.cashier_user_id,
            "kind": "with_bill",
            "original": bill.original_json(),
            "returned_lines": self.returned_lines_json(&bill, &taken),
            "new_lines": new_lines,
            "tenders": tenders,
            "cash_rounding_paisa": rounding,
            "total_paisa": total,
        });
        if let Some(customer_id) = customer {
            body["customer"] = json!({ "kind": "existing", "customer_id": customer_id });
        }

        let device_id = identity.device_id;
        let saved = self.save_document(
            identity,
            signing,
            ("return", 1),
            true,
            |_, _| Ok(body),
            |tx, doc_id, shift| {
                for l in &lines {
                    tx.execute(
                        "INSERT INTO document_lines (doc_id, line_id, product_id, quantity_base_units) VALUES (?1, ?2, ?3, ?4)",
                        params![doc_id, l.line_id, l.product_id, l.quantity],
                    )?;
                }
                keep_returned(tx, doc_id, &bill, &taken)?;
                keep_khata_refund(tx, doc_id, bill.customer_id, khata)?;
                if let (Some(customer_id), true) = (customer, udhaar_collected > 0) {
                    tx.execute(
                        "INSERT INTO document_udhaar (doc_id, customer_id, amount_paisa) VALUES (?1, ?2, ?3)",
                        params![doc_id, customer_id, udhaar_collected],
                    )?;
                }
                // The new lines are a bill of their own, to return against later.
                record_own_bill(tx, device_id, doc_id, (customer, new_total, udhaar_collected), &lines)?;
                for t in &collected {
                    tx.execute(
                        "INSERT INTO shift_tenders (shift_id, method, amount_paisa) VALUES (?1, ?2, ?3)
                         ON CONFLICT (shift_id, method) DO UPDATE SET amount_paisa = amount_paisa + excluded.amount_paisa",
                        params![shift.shift_id, t.method, t.amount_paisa],
                    )?;
                }
                count_refund(tx, &shift.shift_id, Counter::Return, (khata, cash), offline)
            },
        )?;
        self.lock.set_dispenser(None);
        self.confirmed_substitutes.clear();
        let (doc_id, receipt_number, install_epoch, device_sequence, shift_opened) = (
            saved.doc_id.clone(),
            saved.receipt_number.clone(),
            saved.install_epoch,
            saved.device_sequence,
            saved.shift_opened,
        );
        let returned = Self::slip_lines(&bill, &taken);
        let given = lines
            .iter()
            .map(|l| ReceiptLine {
                name: l.name.clone(),
                quantity_base_units: l.quantity,
                amount_paisa: l.amount_paisa - l.discount_paisa,
                batch: l.printed_batch(),
            })
            .collect();
        let done = self.finish_refund(
            saved,
            sale.cashier_user_id,
            ("EXCHANGE", Some(bill.receipt_number.clone())),
            (returned, given, total.max(0)),
            (khata, cash),
        )?;
        Ok(CompletedSale {
            doc_id,
            receipt_number,
            install_epoch,
            device_sequence,
            total_paisa: total,
            printed: done.printed,
            shift_opened,
        })
    }

    /// Cancels a bill of this counter that has not synced yet, with a reason and no approval
    /// (RET-3, Q-162): its units go back on the shelf and what is left of it is refunded, the
    /// udhaar part off the khata and the rest in cash. Never calls the transport.
    pub fn cancel_sale(
        &mut self,
        cashier_user_id: i64,
        receipt_number: &str,
        reason: &str,
    ) -> Result<CompletedRefund, Error> {
        let reason = reason_text(reason, "the reason")?;
        let bill = self.open_bill(receipt_number)?;
        if !bill.own || bill.synced {
            return Err(Error::Invalid(
                "Only this counter's bills that have not synced can be cancelled; void it instead."
                    .into(),
            ));
        }
        self.reverse(cashier_user_id, bill, reason, None)
    }

    /// Voids a synced bill with an approval given online (RET-3, PRM-2, Q-162): its units go
    /// back on the shelf and what is left of it is refunded, the udhaar part off the khata and
    /// the rest in cash. The document itself is saved and sent like any other.
    pub fn void_sale(
        &mut self,
        cashier_user_id: i64,
        receipt_number: &str,
        reason: &str,
        approval_id: &str,
    ) -> Result<CompletedRefund, Error> {
        let reason = reason_text(reason, "the reason")?;
        if !is_uuid(approval_id) {
            return Err(Error::Invalid("A void needs an approval.".into()));
        }
        let bill = self.open_bill(receipt_number)?;
        if !bill.synced {
            return Err(Error::Invalid(
                "This bill has not synced yet: cancel it instead.".into(),
            ));
        }
        self.reverse(cashier_user_id, bill, reason, Some(approval_id))
    }

    /// Asks the server for an approval (PRM-2, Q-162): online only, started by the user who
    /// unlocked the POS, given by `approver_user_id` with their own PIN. Returns the approval_id
    /// to put on the document. Refusals are `Error::Server` (403 `wrong_pin` or `not_permitted`,
    /// 429); nothing is kept.
    pub fn request_approval(
        &mut self,
        action: &str,
        approver_user_id: i64,
        pin: &str,
    ) -> Result<String, Error> {
        request_approval_through(&mut Owned(self), action, approver_user_id, pin)
    }

    pub(super) fn approval_request(
        &mut self,
        action: &str,
        approver_user_id: i64,
        pin: &str,
    ) -> Result<HttpRequest, Error> {
        if !APPROVAL_ACTIONS.contains(&action) {
            return Err(Error::Invalid(format!("no approval for {action}")));
        }
        let Some(started_by) = self.lock.user(self.clock.monotonic()) else {
            return Err(Error::Locked);
        };
        let identity = self.require_identity()?;
        self.lock.input(self.clock.monotonic());
        let body = serde_json::to_vec(&json!({
            "action": action,
            "approver_user_id": approver_user_id,
            "pin": pin,
            "started_by_user_id": started_by,
        }))?;
        Ok(request(
            "POST",
            "/approvals",
            Vec::new(),
            Some(identity.device_token),
            Some(body),
        ))
    }

    /// A cancellation or a void: every unit left goes back on the shelf, what is left of the bill
    /// is refunded.
    fn reverse(
        &mut self,
        cashier_user_id: i64,
        bill: BillState,
        reason: String,
        approval_id: Option<&str>,
    ) -> Result<CompletedRefund, Error> {
        let identity = self.require_identity()?;
        let signing = self.signing_key()?;
        self.admit_new_document()?;
        if cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        let refund: i64 = bill
            .lines
            .iter()
            .map(|l| (l.paid - l.refunded).max(0))
            .sum();
        let (khata, cash) = bill.split(refund);
        // A bill with nothing returned gives back exactly what was paid, its own rounding taken
        // off; after a return the cash left is rounded down like any refund (ACC-4, Q-268).
        let paid: i64 = bill.lines.iter().map(|l| l.paid).sum();
        let rounding = if bill.lines.iter().any(|l| l.returned > 0) {
            round_down(cash).1
        } else {
            (paid - bill.total_paisa).clamp(0, cash.min(100))
        };
        let cash = cash - rounding;
        let offline = self.db.meta("online")?.as_deref() != Some("1");

        let mut body = json!({
            "cashier_user_id": cashier_user_id,
            "original": bill.original_json(),
            "reason": reason,
            "tenders": refund_tenders(khata, cash),
            "total_paisa": rounding - refund,
        });
        if rounding != 0 {
            body["cash_rounding_paisa"] = json!(rounding);
        }
        if let Some(approval_id) = approval_id {
            body["approval_id"] = json!(approval_id);
        }
        if khata > 0 {
            body["customer"] = json!({ "kind": "existing", "customer_id": bill.customer_id });
        }
        let (doc_type, counter, title) = match approval_id {
            Some(_) => ("sale_void", Counter::Void, "VOID"),
            None => ("sale_cancel", Counter::Cancel, "CANCELLED"),
        };

        let saved = self.save_document(
            &identity,
            &signing,
            (doc_type, 1),
            true,
            |_, _| Ok(body),
            |tx, doc_id, shift| {
                for l in bill.lines.iter().filter(|l| l.remaining() > 0) {
                    tx.execute(
                        "INSERT INTO document_lines (doc_id, line_id, product_id, quantity_base_units) VALUES (?1, ?2, ?3, ?4)",
                        params![doc_id, l.line_id, l.product_id, -l.remaining()],
                    )?;
                }
                tx.execute(
                    "INSERT INTO document_reversals (doc_id, bill_device_id, bill_doc_id) VALUES (?1, ?2, ?3)",
                    params![doc_id, bill.device_id, bill.doc_id],
                )?;
                keep_khata_refund(tx, doc_id, bill.customer_id, khata)?;
                count_refund(tx, &shift.shift_id, counter, (khata, cash), offline)
            },
        )?;
        let returned = bill
            .lines
            .iter()
            .filter(|l| l.remaining() > 0)
            .map(|l| ReceiptLine {
                name: l.name.clone(),
                quantity_base_units: l.remaining(),
                amount_paisa: (l.paid - l.refunded).max(0),
                batch: None,
            })
            .collect();
        self.finish_refund(
            saved,
            cashier_user_id,
            (title, Some(bill.receipt_number.clone())),
            (returned, Vec::new(), 0),
            (khata, cash),
        )
    }

    /// Journals the saved document and prints its slip (SYN-2); a print failure leaves it saved.
    fn finish_refund(
        &mut self,
        saved: Saved,
        cashier_user_id: i64,
        (title, original_receipt): (&str, Option<String>),
        (returned, new_lines, collected_paisa): (Vec<ReceiptLine>, Vec<ReceiptLine>, i64),
        (khata, cash): (i64, i64),
    ) -> Result<CompletedRefund, Error> {
        self.journal(&journal::Entry {
            doc_id: &saved.doc_id,
            receipt_number: &saved.receipt_number,
            business_date: &saved.shift.business_date,
            bytes: &saved.bytes,
            signature: &saved.signature,
        })?;
        let slip = RefundSlip {
            store_name: self.store_name()?,
            title: title.to_string(),
            receipt_number: saved.receipt_number.clone(),
            business_date: saved.shift.business_date.clone(),
            time: saved
                .occurred_at
                .get(11..16)
                .unwrap_or_default()
                .to_string(),
            original_receipt,
            returned,
            new_lines,
            khata_refund_paisa: khata,
            cash_refund_paisa: cash,
            collected_paisa,
            cashier_name: self.cashier_name(cashier_user_id)?,
        };
        // The drawer opens when cash moves.
        let kick = cash > 0 || collected_paisa > 0;
        let printed = self
            .printer
            .print(&printer::refund_escpos(&slip, kick))
            .is_ok();
        Ok(CompletedRefund {
            doc_id: saved.doc_id,
            receipt_number: saved.receipt_number,
            device_sequence: saved.device_sequence,
            refund_paisa: khata + cash,
            cash_refund_paisa: cash,
            khata_refund_paisa: khata,
            printed,
        })
    }

    fn cashier_name(&self, user_id: i64) -> Result<Option<String>, Error> {
        Ok(self
            .db
            .conn
            .query_row(
                "SELECT name FROM cashiers WHERE user_id = ?1",
                params![user_id],
                |r| r.get(0),
            )
            .optional()?)
    }

    /// Prints the slip of a held return, exchange, cancellation or void again, from its stored
    /// document; the cash drawer stays shut.
    pub(super) fn reprint_slip(&self, doc: &HeldDocument) -> Result<(), Error> {
        let json: Value = serde_json::from_slice(&doc.bytes)?;
        let body = &json["body"];
        let total = int(body, "total_paisa")?;
        // Paid back: the negative tenders.
        let (mut khata, mut cash) = (0, 0);
        for t in list(body, "tenders") {
            let back = (-int(t, "amount_paisa")?).max(0);
            match string(t, "method")?.as_str() {
                "udhaar" => khata += back,
                _ => cash += back,
            }
        }
        let title = match super::document_kind(doc).as_deref() {
            Some("exchange") => "EXCHANGE",
            Some("cancel") => "CANCELLED",
            Some("void") => "VOID",
            _ => "RETURN",
        };
        let mut returned = Vec::new();
        let mut new_lines = Vec::new();
        if doc.doc_type == "return" {
            for l in list(body, "returned_lines") {
                returned.push(ReceiptLine {
                    name: self.product_name(int(l, "product_id")?)?,
                    quantity_base_units: int(l, "quantity_base_units")?,
                    amount_paisa: int(l, "refund_paisa")?,
                    batch: None,
                });
            }
            for l in list(body, "new_lines") {
                new_lines.push(ReceiptLine {
                    name: self.sold_item_name(&l["item"])?,
                    quantity_base_units: int(l, "quantity_base_units")?,
                    amount_paisa: int(l, "line_amount_paisa")? - int(l, "discount_paisa")?,
                    batch: self.sold_batch(l)?,
                });
            }
        } else {
            let rounding = match body.get("cash_rounding_paisa") {
                Some(_) => int(body, "cash_rounding_paisa")?,
                None => 0,
            };
            returned = self.reversed_lines(&doc.doc_id, rounding - total)?;
        }
        let slip = RefundSlip {
            store_name: self.store_name()?,
            title: title.to_string(),
            receipt_number: doc.receipt_number.clone(),
            business_date: string(&json, "business_date")?,
            time: string(&json, "occurred_at")?
                .get(11..16)
                .unwrap_or_default()
                .to_string(),
            original_receipt: super::original_receipt(body),
            returned,
            new_lines,
            khata_refund_paisa: khata,
            cash_refund_paisa: cash,
            collected_paisa: total.max(0),
            cashier_name: self.cashier_name(int(body, "cashier_user_id")?)?,
        };
        self.printer
            .print(&printer::refund_escpos(&slip, false))
            .map_err(Error::Printer)
    }

    /// The lines a cancellation or void gave back. Its document holds only the total, so the
    /// units are this counter's own record and each amount is what was paid for the line, less
    /// what came back before; the last line takes any odd paisa, so they add up to `refund`.
    fn reversed_lines(&self, doc_id: &str, refund: i64) -> Result<Vec<ReceiptLine>, Error> {
        let mut stmt = self.db.conn.prepare(
            "SELECT b.doc_id, b.line_id, b.product_id, coalesce(p.name, 'Product ' || b.product_id),
                    -d.quantity_base_units, b.quantity_base_units, b.paid_paisa,
                    coalesce((SELECT sum(r.quantity_base_units) FROM document_returns r
                              WHERE r.bill_device_id = b.device_id AND r.bill_doc_id = b.doc_id AND r.line_id = b.line_id), 0),
                    coalesce((SELECT sum(r.refund_paisa) FROM document_returns r
                              WHERE r.bill_device_id = b.device_id AND r.bill_doc_id = b.doc_id AND r.line_id = b.line_id), 0)
             FROM document_reversals v
             JOIN document_lines d ON d.doc_id = v.doc_id
             JOIN bill_lines b ON b.device_id = v.bill_device_id AND b.doc_id = v.bill_doc_id AND b.line_id = d.line_id
             LEFT JOIN products p ON p.id = b.product_id
             WHERE v.doc_id = ?1
             ORDER BY b.rowid",
        )?;
        let mut lines = Vec::new();
        let mut rows = stmt.query(params![doc_id])?;
        while let Some(r) = rows.next()? {
            let (units, quantity, paid): (i64, i64, i64) = (r.get(4)?, r.get(5)?, r.get(6)?);
            let (returned_here, refunded_here): (i64, i64) = (r.get(7)?, r.get(8)?);
            let elsewhere = (quantity - units - returned_here).max(0);
            let name = if r.get::<_, i64>(2)? == 0 {
                self.provisional_names(&r.get::<_, String>(0)?)?
                    .remove(&r.get::<_, String>(1)?)
                    .unwrap_or_else(|| "Item not in the catalog".into())
            } else {
                r.get(3)?
            };
            lines.push(ReceiptLine {
                name,
                quantity_base_units: units,
                amount_paisa: (paid - refunded_here - floor_share(elsewhere, paid, quantity))
                    .max(0),
                batch: None,
            });
        }
        let sum: i64 = lines.iter().map(|l| l.amount_paisa).sum();
        match lines.last_mut() {
            Some(last) => last.amount_paisa += refund - sum,
            None => {
                return Err(Error::Invalid(
                    "This slip is too old to print again.".into(),
                ))
            }
        }
        Ok(lines)
    }

    /// A bill that can still be returned against or reversed.
    fn open_bill(&self, receipt_number: &str) -> Result<BillState, Error> {
        let bill = self.bill_state(receipt_number)?.ok_or_else(|| {
            Error::Invalid(format!(
                "No bill {} on this counter.",
                receipt_number.trim()
            ))
        })?;
        if bill.voided {
            return Err(Error::Invalid("This bill was voided or cancelled.".into()));
        }
        Ok(bill)
    }

    /// The lines asked for, each once, 1 unit to what is left of it: (line index, units, refund).
    fn take_lines(
        &self,
        bill: &BillState,
        asked: &[ReturnLineInput],
    ) -> Result<Vec<(usize, i64, i64)>, Error> {
        if asked.is_empty() || asked.len() > 500 {
            return Err(Error::Invalid("Pick what comes back.".into()));
        }
        let mut taken: Vec<(usize, i64, i64)> = Vec::new();
        for a in asked {
            let index = bill
                .lines
                .iter()
                .position(|l| l.line_id == a.original_line_id && !l.provisional())
                .ok_or_else(|| Error::Invalid("That line is not on this bill.".into()))?;
            if taken.iter().any(|(i, _, _)| *i == index) {
                return Err(Error::Invalid("A line is given once.".into()));
            }
            let line = &bill.lines[index];
            if a.quantity_base_units < 1
                || a.quantity_base_units > MAX_QUANTITY
                || a.quantity_base_units > line.remaining()
            {
                return Err(Error::Invalid(format!(
                    "{}: at most {} can come back.",
                    line.name,
                    line.remaining()
                )));
            }
            taken.push((
                index,
                a.quantity_base_units,
                line.refund(a.quantity_base_units),
            ));
        }
        Ok(taken)
    }

    fn returned_lines_json(&self, bill: &BillState, taken: &[(usize, i64, i64)]) -> Vec<Value> {
        taken
            .iter()
            .map(|(index, units, refund)| {
                let line = &bill.lines[*index];
                json!({
                    "line_id": uuid::Uuid::now_v7().to_string(),
                    "original_line_id": line.line_id,
                    "product_id": line.product_id,
                    "quantity_base_units": units,
                    "refund_paisa": refund,
                })
            })
            .collect()
    }

    fn slip_lines(bill: &BillState, taken: &[(usize, i64, i64)]) -> Vec<ReceiptLine> {
        taken
            .iter()
            .map(|(index, units, refund)| ReceiptLine {
                name: bill.lines[*index].name.clone(),
                quantity_base_units: *units,
                amount_paisa: *refund,
                batch: None,
            })
            .collect()
    }

    /// Refuses cash beyond what is left of the offline cap; returns whether the counter is offline.
    fn check_offline_cap(&self, cash: i64) -> Result<bool, Error> {
        match self.offline_refund_left()? {
            None => Ok(false),
            Some(left) if cash > left => Err(Error::Invalid(format!(
                "Offline, this shift can pay back at most {} more in cash.",
                printer::rupees(left)
            ))),
            Some(_) => Ok(true),
        }
    }

    /// How many days after a sale a return is accepted: the store's setting, default 90 (RET-1,
    /// Q-163).
    pub fn return_window_days(&self) -> Result<i64, Error> {
        Ok(self
            .meta_i64("return_window_days")?
            .unwrap_or(super::BILL_DAYS)
            .clamp(1, super::BILL_DAYS))
    }

    fn offline_refund_cap(&self) -> Result<i64, Error> {
        Ok(self
            .meta_i64("offline_refund_cap_paisa")?
            .unwrap_or(DEFAULT_OFFLINE_REFUND_CAP_PAISA))
    }

    fn shift_offline_refunds(&self) -> Result<i64, Error> {
        Ok(self
            .db
            .conn
            .query_row(
                "SELECT offline_refund_paisa FROM shifts WHERE closing_doc_id IS NULL",
                [],
                |r| r.get(0),
            )
            .optional()?
            .unwrap_or(0))
    }

    /// The bill with this receipt number as kept, with this counter's unposted returns and
    /// reversals counted.
    fn bill_state(&self, receipt_number: &str) -> Result<Option<BillState>, Error> {
        let wanted = receipt_number.trim().to_uppercase();
        let own_device = self.identity()?.map(|i| i.device_id).unwrap_or(0);
        // Bills older than the store's return window are not found (RET-1, Q-163).
        let cutoff_ms =
            clock::unix_seconds(self.clock.wall()) * 1000 - self.return_window_days()? * 86_400_000;
        // Digits alone ("13", "000013", "#13") are this counter's own bill with that sequence,
        // the latest install first (Q-168).
        let short = wanted.trim_start_matches('#').trim();
        let (wanted, own_only) = match short.parse::<u64>() {
            Ok(n) if !short.is_empty() && short.chars().all(|c| c.is_ascii_digit()) => {
                (format!("%-{n:06}"), true)
            }
            _ => (wanted, false),
        };
        let row = self
            .db
            .conn
            .query_row(
                "SELECT device_id, doc_id, receipt_number, occurred_at, customer_id, total_paisa, udhaar_paisa, voided
                 FROM bills
                 WHERE (CASE WHEN ?3 THEN device_id = ?4 AND receipt_number LIKE ?1 ELSE upper(receipt_number) = ?1 END)
                   AND occurred_at_ms >= ?2
                 ORDER BY occurred_at_ms DESC LIMIT 1",
                params![wanted, cutoff_ms, own_only, own_device],
                |r| {
                    Ok((
                        r.get::<_, i64>(0)?,
                        r.get::<_, String>(1)?,
                        r.get::<_, String>(2)?,
                        r.get::<_, String>(3)?,
                        r.get::<_, Option<i64>>(4)?,
                        r.get::<_, i64>(5)?,
                        r.get::<_, i64>(6)?,
                        r.get::<_, bool>(7)?,
                    ))
                },
            )
            .optional()?;
        let Some((device_id, doc_id, receipt, occurred_at, customer_id, total, udhaar, voided)) =
            row
        else {
            return Ok(None);
        };
        let own = device_id == own_device;
        let synced = !own || !self.db.conn.query_row(
            "SELECT EXISTS (SELECT 1 FROM documents WHERE doc_id = ?1 AND acknowledged_at IS NULL)",
            params![doc_id],
            |r| r.get::<_, bool>(0),
        )?;
        let reversed: bool = self.db.conn.query_row(
            "SELECT EXISTS (SELECT 1 FROM document_reversals WHERE bill_device_id = ?1 AND bill_doc_id = ?2)",
            params![device_id, doc_id],
            |r| r.get(0),
        )?;

        let mut stmt = self.db.conn.prepare(
            "SELECT l.line_id, l.product_id, coalesce(p.name, 'Product ' || l.product_id), l.pack_units,
                    l.quantity_base_units, l.paid_paisa, l.returned_base_units,
                    coalesce((SELECT sum(r.quantity_base_units) FROM document_returns r
                              JOIN documents d ON d.doc_id = r.doc_id
                              LEFT JOIN posted_through t ON t.device_id = ?3 AND t.install_epoch = d.install_epoch
                              WHERE r.bill_device_id = l.device_id AND r.bill_doc_id = l.doc_id AND r.line_id = l.line_id
                                AND d.device_sequence > coalesce(t.device_sequence, 0)), 0),
                    coalesce((SELECT sum(r.refund_paisa) FROM document_returns r
                              JOIN documents d ON d.doc_id = r.doc_id
                              LEFT JOIN posted_through t ON t.device_id = ?3 AND t.install_epoch = d.install_epoch
                              WHERE r.bill_device_id = l.device_id AND r.bill_doc_id = l.doc_id AND r.line_id = l.line_id
                                AND d.device_sequence > coalesce(t.device_sequence, 0)), 0)
             FROM bill_lines l LEFT JOIN products p ON p.id = l.product_id
             WHERE l.device_id = ?1 AND l.doc_id = ?2
             ORDER BY l.rowid",
        )?;
        let mut lines = stmt
            .query_map(params![device_id, doc_id, own_device], |r| {
                let quantity: i64 = r.get(4)?;
                let paid: i64 = r.get(5)?;
                let returned_server: i64 = r.get(6)?;
                let returned_here: i64 = r.get(7)?;
                let refunded_here: i64 = r.get(8)?;
                Ok(LineState {
                    line_id: r.get(0)?,
                    product_id: r.get(1)?,
                    name: r.get(2)?,
                    pack_units: r.get(3)?,
                    quantity,
                    paid,
                    returned: returned_server + returned_here,
                    refunded: floor_share(returned_server, paid, quantity) + refunded_here,
                })
            })?
            .collect::<Result<Vec<_>, _>>()?;
        if lines.iter().any(LineState::provisional) {
            let names = self.provisional_names(&doc_id)?;
            for l in lines.iter_mut().filter(|l| l.provisional()) {
                l.name = names
                    .get(&l.line_id)
                    .cloned()
                    .unwrap_or_else(|| "Item not in the catalog".into());
            }
        }
        Ok(Some(BillState {
            device_id,
            doc_id,
            receipt_number: receipt,
            occurred_at,
            customer_id,
            total_paisa: total,
            udhaar_paisa: udhaar,
            own,
            synced,
            voided: voided || reversed,
            lines,
        }))
    }

    /// The items not in the catalog on a sale this counter still holds, by line_id: the name
    /// entered, else the scan code (CAT-3). Empty once the document is gone.
    fn provisional_names(&self, doc_id: &str) -> Result<HashMap<String, String>, Error> {
        let Some(doc) = self
            .db
            .held_documents()?
            .into_iter()
            .find(|d| d.doc_id == doc_id)
        else {
            return Ok(HashMap::new());
        };
        let json: Value = serde_json::from_slice(&doc.bytes)?;
        Ok(list(&json["body"], "lines")
            .filter_map(|l| {
                let item = &l["item"];
                let name = item.get("name").or_else(|| item.get("scan_code"))?;
                Some((l["line_id"].as_str()?.into(), name.as_str()?.into()))
            })
            .collect())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn refunds_floor_and_last_takes_the_rest() {
        let line = LineState {
            line_id: String::new(),
            product_id: 1,
            name: String::new(),
            pack_units: 10,
            quantity: 3,
            paid: 100,
            returned: 1,
            refunded: 33,
        };
        assert_eq!(line.refund(1), 33);
        assert_eq!(line.refund(2), 67);
        assert!(is_uuid("0192f3a1-7b2c-7d3e-8f40-123456789abc"));
        assert!(!is_uuid("0192F3A1-7b2c-7d3e-8f40-123456789abc"));
    }
}
