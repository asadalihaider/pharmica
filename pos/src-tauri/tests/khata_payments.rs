//! Slice 11: khata payments at the counter (ACC-1, ACC-4, SYN-1, SYN-6; Q-158;
//! khata_payment.schema.json; shift_close.v3.schema.json).
//!
//! API under test:
//! - `KhataPaymentInput { cashier_user_id, customer_id, amount_paisa, method, reference }`, method
//!   cash, card, jazzcash, easypaisa or raast; `Pos::record_khata_payment(&input)` saves a signed
//!   `khata_payment` document offline like a sale and prints a receipt, returning
//!   `CompletedKhataPayment { doc_id, receipt_number, device_sequence, balance_after_paisa, printed }`.
//! - The balance shown for a customer (`Pos::customer_rows()`, `CustomerRow.balance_paisa`) is the
//!   posted balance from `credit_limits`, plus this counter's udhaar not yet posted, less its
//!   khata payments not yet posted. A payment above it is refused; so is one for a customer the
//!   server has not sent (not in `credit_limits`).
//! - `customer_rows()` also lists customers created on this counter that the server has not sent
//!   yet (`customer_id` None, `client_uuid` set, `waiting_to_sync` true, limit and balance 0),
//!   until a `credit_limits` item links them (Q-160).
//! - The shift counts khata payments; its closing is version 3 with `khata_payment_count` and
//!   `khata_payment_totals`, and cash payments count in expected cash.
#![allow(non_snake_case)]

mod support;

use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use pharmica_pos::{CustomerInput, KhataPaymentInput};
use serde_json::{json, Value};
use support::*;

const IMRAN: i64 = 42;

fn verifies(public_key: &[u8], bytes: &[u8], signature: &[u8]) -> bool {
    let key = VerifyingKey::from_bytes(public_key.try_into().expect("32-byte public key")).unwrap();
    let signature = Signature::from_slice(signature).expect("64-byte signature");
    key.verify(bytes, &signature).is_ok()
}

fn payment(amount_paisa: i64, method: &str, reference: Option<&str>) -> KhataPaymentInput {
    KhataPaymentInput {
        cashier_user_id: CASHIER_USER_ID,
        customer_id: IMRAN,
        amount_paisa,
        method: method.to_string(),
        reference: reference.map(str::to_string),
    }
}

/// A ready rig whose server sends Imran with a limit of Rs 10,000 and a posted balance of Rs 2,450.
fn rig_with_imran() -> Rig {
    let mut rig = Rig::ready();
    serve_customers(
        &rig.server,
        vec![credit_limit_item(
            IMRAN,
            "Imran Ali",
            Some("03001234567"),
            None,
            1_000_000,
            245_000,
        )],
    );
    rig.pos().sync().expect("pull customers");
    rig
}

fn shown_balance(rig: &mut Rig, customer_id: i64) -> i64 {
    rig.pos()
        .customer_rows()
        .unwrap()
        .into_iter()
        .find(|c| c.customer_id == Some(customer_id))
        .expect("the customer is listed")
        .balance_paisa
}

#[test]
fn test_ACC_1_khata_payment_saved_signed_and_queued() {
    let mut rig = rig_with_imran();
    rig.server.with(|s| s.online = false);
    // A failed sync marks the counter offline.
    let _ = rig.pos().sync();

    let done = rig
        .pos()
        .record_khata_payment(&payment(100_000, "cash", None))
        .expect("taken offline");

    // Saved, signed, across a restart, not yet acknowledged.
    rig.reopen();
    let held = rig.pos().held_documents().unwrap();
    let saved = held.iter().find(|d| d.doc_id == done.doc_id).expect("held");
    assert!(!saved.acknowledged);
    assert_eq!(saved.doc_type, "khata_payment");
    assert_eq!(saved.schema_version, 1);
    assert!(verifies(
        &registered_public_key(&rig.server),
        &saved.bytes,
        &saved.signature
    ));

    let doc: Value = serde_json::from_slice(&saved.bytes).unwrap();
    assert_eq!(doc["doc_type"], json!("khata_payment"));
    assert_eq!(doc["schema_version"], json!(1));
    assert_eq!(doc["receipt_number"], json!(done.receipt_number));
    assert_eq!(doc["captured_offline"], json!(true));
    assert_eq!(
        doc["body"],
        json!({
            "cashier_user_id": CASHIER_USER_ID,
            "customer_id": IMRAN,
            "amount_paisa": 100_000,
            "tender": { "method": "cash" }
        })
    );

    // The shown balance drops at once; the receipt printed with it.
    assert_eq!(done.balance_after_paisa, 145_000);
    assert_eq!(shown_balance(&mut rig, IMRAN), 145_000);
    assert!(done.printed);
    let receipt = String::from_utf8_lossy(rig.printer.printed().last().unwrap()).to_string();
    // Amounts as on every receipt: "Rs 1000.00".
    for text in [
        "KHATA PAYMENT",
        &done.receipt_number,
        "Imran Ali",
        "03001234567",
        "Rs 1000.00",
        "Cash",
        "Rs 1450.00",
    ] {
        assert!(receipt.contains(text), "receipt has {text}: {receipt}");
    }

    // Sent with doc_type khata_payment in clear text once online.
    rig.server.with(|s| s.online = true);
    rig.pos().sync().unwrap();
    assert_eq!(
        sent_doc_types(&rig.server.requests())
            .get(&done.doc_id)
            .map(String::as_str),
        Some("khata_payment")
    );
}

#[test]
fn test_ACC_1_khata_payment_refused_above_shown_balance() {
    let mut rig = rig_with_imran();
    serve_customers(
        &rig.server,
        vec![credit_limit_item(
            IMRAN,
            "Imran Ali",
            Some("03001234567"),
            None,
            1_000_000,
            245_000,
        )],
    );
    rig.server.with(|s| s.online = false);

    // This counter's own udhaar not yet posted counts in the balance shown.
    rig.pos()
        .complete_sale(&tendered_sale(
            5,
            vec![tender("udhaar", 500, None)],
            Some(CustomerInput::Existing { customer_id: IMRAN }),
        ))
        .expect("udhaar sale");
    assert_eq!(shown_balance(&mut rig, IMRAN), 245_500);

    let held_before = rig.pos().held_documents().unwrap().len();
    assert!(rig
        .pos()
        .record_khata_payment(&payment(245_501, "cash", None))
        .is_err());
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held_before,
        "nothing saved"
    );

    // The whole balance is fine; after it nothing more can be paid.
    rig.pos()
        .record_khata_payment(&payment(245_500, "cash", None))
        .expect("pay it all");
    assert_eq!(shown_balance(&mut rig, IMRAN), 0);
    assert!(rig
        .pos()
        .record_khata_payment(&payment(1, "cash", None))
        .is_err());

    // Zero, negative and too large amounts are refused.
    for amount in [0, -100, 1_000_000_000_001] {
        assert!(
            rig.pos()
                .record_khata_payment(&payment(amount, "cash", None))
                .is_err(),
            "{amount}"
        );
    }
}

#[test]
fn test_ACC_1_khata_payment_refused_for_unknown_or_unlinked_customer() {
    let mut rig = rig_with_imran();

    let mut unknown = payment(100, "cash", None);
    unknown.customer_id = 999;
    assert!(rig.pos().record_khata_payment(&unknown).is_err());

    // A customer created on this counter and not yet linked has no khata to pay.
    let local = rig
        .pos()
        .create_customer("Sara Ahmed", "03214567890")
        .expect("create");
    assert!(matches!(local.customer, CustomerInput::New { .. }));
    // Listed as waiting to sync (Q-160), with no server ID to take a payment against.
    let rows = rig.pos().customer_rows().unwrap();
    let sara = rows.iter().find(|c| c.name == "Sara Ahmed").unwrap();
    assert!(sara.waiting_to_sync && sara.customer_id.is_none());

    let mut bad_cashier = payment(100, "cash", None);
    bad_cashier.cashier_user_id = 0;
    assert!(rig.pos().record_khata_payment(&bad_cashier).is_err());
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .all(|d| d.doc_type != "khata_payment"));
}

#[test]
fn test_ACC_4_khata_payment_non_cash_needs_reference() {
    let mut rig = rig_with_imran();

    for method in ["card", "jazzcash", "easypaisa", "raast"] {
        assert!(
            rig.pos()
                .record_khata_payment(&payment(100, method, None))
                .is_err(),
            "{method} without reference"
        );
        assert!(
            rig.pos()
                .record_khata_payment(&payment(100, method, Some("  ")))
                .is_err(),
            "{method} blank reference"
        );
    }
    // Udhaar and unknown methods are never a payment.
    assert!(rig
        .pos()
        .record_khata_payment(&payment(100, "udhaar", None))
        .is_err());
    assert!(rig
        .pos()
        .record_khata_payment(&payment(100, "cheque", Some("1")))
        .is_err());

    let done = rig
        .pos()
        .record_khata_payment(&payment(2_500, "jazzcash", Some(" TX 7781 ")))
        .expect("transfer with reference");
    let doc = held_document(rig.pos(), &done.doc_id);
    assert_eq!(
        doc["body"]["tender"],
        json!({ "method": "jazzcash", "reference": "TX 7781" })
    );
    // Cash carries no reference even when one is typed.
    let cash = rig
        .pos()
        .record_khata_payment(&payment(100, "cash", Some("ignored")))
        .unwrap();
    assert_eq!(
        held_document(rig.pos(), &cash.doc_id)["body"]["tender"],
        json!({ "method": "cash" })
    );
}

#[test]
fn test_SYN_6_shift_close_v3_counts_khata_payments() {
    let mut rig = rig_with_imran();
    rig.pos().open_shift(10_000).unwrap();
    rig.sell(2); // Rs 2.00 cash
    rig.pos()
        .record_khata_payment(&payment(5_000, "cash", None))
        .unwrap();
    rig.pos()
        .record_khata_payment(&payment(1_500, "cash", None))
        .unwrap();
    rig.pos()
        .record_khata_payment(&payment(3_000, "card", Some("AUTH 1")))
        .unwrap();

    // The open shift's summary shows them already.
    let summary = rig.pos().shift_summary().unwrap().expect("a shift is open");
    assert_eq!(summary.khata_payment_count, 3);
    assert_eq!(summary.expected_cash_paisa, 10_000 + 200 + 6_500);

    let closing = rig.pos().close_shift(CASHIER_USER_ID, 16_700).unwrap();
    assert_eq!(closing.expected_cash_paisa, 16_700);
    assert_eq!(closing.variance_paisa, 0);
    assert_eq!(closing.khata_payment_count, 3);
    let mut totals: Vec<(String, i64)> = closing
        .khata_payment_totals
        .iter()
        .map(|t| (t.method.clone(), t.amount_paisa))
        .collect();
    totals.sort();
    assert_eq!(
        totals,
        vec![("card".to_string(), 3_000), ("cash".to_string(), 6_500)]
    );
    // Sale tenders stay sale tenders.
    assert_eq!(closing.sale_count, 1);
    assert_eq!(
        closing
            .tender_totals
            .iter()
            .map(|t| (t.method.as_str(), t.amount_paisa))
            .collect::<Vec<_>>(),
        vec![("cash", 200)]
    );

    let doc = held_document(rig.pos(), &closing.doc_id);
    assert_eq!(doc["schema_version"], json!(3));
    assert_eq!(doc["body"]["khata_payment_count"], json!(3));
    assert_eq!(doc["body"]["expected_cash_paisa"], json!(16_700));
    let mut sent: Vec<(String, i64)> = doc["body"]["khata_payment_totals"]
        .as_array()
        .unwrap()
        .iter()
        .map(|t| {
            (
                t["method"].as_str().unwrap().to_string(),
                t["amount_paisa"].as_i64().unwrap(),
            )
        })
        .collect();
    sent.sort();
    assert_eq!(sent, totals);

    // A shift with none sends 0 and an empty list.
    rig.pos().open_shift(0).unwrap();
    let empty = rig.pos().close_shift(CASHIER_USER_ID, 0).unwrap();
    let doc = held_document(rig.pos(), &empty.doc_id);
    assert_eq!(doc["body"]["khata_payment_count"], json!(0));
    assert_eq!(doc["body"]["khata_payment_totals"], json!([]));
}

#[test]
fn test_ACC_1_customer_rows_for_customers_screen() {
    let mut rig = Rig::ready();
    serve_customers(
        &rig.server,
        vec![
            credit_limit_item(
                IMRAN,
                "Imran Ali",
                Some("03001234567"),
                None,
                1_000_000,
                245_000,
            ),
            credit_limit_item(7, "Usman Tariq", Some("03129988776"), None, 0, 0),
        ],
    );
    rig.pos().sync().unwrap();

    // Imran bought on this counter, once as "Ayesha Imran".
    let mut sale = tendered_sale(
        1,
        vec![],
        Some(CustomerInput::Existing { customer_id: IMRAN }),
    );
    sale.bill_name = Some("Ayesha Imran".to_string());
    rig.pos().complete_sale(&sale).unwrap();

    let rows = rig.pos().customer_rows().unwrap();
    let imran = rows.iter().find(|c| c.customer_id == Some(IMRAN)).unwrap();
    assert_eq!(
        (imran.name.as_str(), imran.phone.as_deref()),
        ("Imran Ali", Some("03001234567"))
    );
    assert_eq!(
        (imran.limit_paisa, imran.balance_paisa),
        (1_000_000, 245_000)
    );
    let today = held_documents_json(rig.pos()).last().unwrap()["business_date"]
        .as_str()
        .unwrap()
        .to_string();
    assert_eq!(imran.last_bill.as_deref(), Some(today.as_str()));
    assert_eq!(imran.alias.as_deref(), Some("Ayesha Imran"));
    let usman = rows.iter().find(|c| c.customer_id == Some(7)).unwrap();
    assert_eq!(
        (usman.last_bill.as_deref(), usman.alias.as_deref()),
        (None, None)
    );

    // Bills carry their customer, for "See this customer's bills".
    let bills = rig.pos().bills().unwrap();
    assert_eq!(bills[0].customer_id, Some(IMRAN));
}

#[test]
fn test_ACC_1_customer_rows_include_waiting_to_sync_customers() {
    let mut rig = rig_with_imran();
    let created = rig
        .pos()
        .create_customer("Zainab Malik", "0300-765 4321")
        .unwrap();
    let CustomerInput::New { client_uuid, .. } = created.customer.clone() else {
        panic!("a new customer");
    };
    // She buys on this counter before the server has her.
    rig.pos()
        .complete_sale(&tendered_sale(1, vec![], Some(created.customer.clone())))
        .unwrap();

    let rows = rig.pos().customer_rows().unwrap();
    let imran = rows.iter().find(|c| c.customer_id == Some(IMRAN)).unwrap();
    assert!(!imran.waiting_to_sync);
    let zainab = rows
        .iter()
        .find(|c| c.client_uuid.as_deref() == Some(client_uuid.as_str()))
        .expect("listed while waiting to sync");
    assert_eq!(zainab.customer_id, None);
    assert!(zainab.waiting_to_sync);
    assert_eq!(
        (zainab.name.as_str(), zainab.phone.as_deref()),
        ("Zainab Malik", Some("03007654321"))
    );
    assert_eq!((zainab.limit_paisa, zainab.balance_paisa), (0, 0));
    let today = held_documents_json(rig.pos()).last().unwrap()["business_date"]
        .as_str()
        .unwrap()
        .to_string();
    assert_eq!(zainab.last_bill.as_deref(), Some(today.as_str()));
    // Sorted by name with the others.
    let names: Vec<&str> = rows.iter().map(|c| c.name.as_str()).collect();
    assert_eq!(names, vec!["Imran Ali", "Zainab Malik"]);

    // Once the server sends her with her client_uuid she is listed once, as a server customer.
    serve_customers(
        &rig.server,
        vec![
            credit_limit_item(
                IMRAN,
                "Imran Ali",
                Some("03001234567"),
                None,
                1_000_000,
                245_000,
            ),
            credit_limit_item(
                9,
                "Zainab Malik",
                Some("03007654321"),
                Some(&client_uuid),
                0,
                0,
            ),
        ],
    );
    rig.pos().sync().unwrap();
    let rows = rig.pos().customer_rows().unwrap();
    let zainabs: Vec<_> = rows.iter().filter(|c| c.name == "Zainab Malik").collect();
    assert_eq!(zainabs.len(), 1);
    assert_eq!(zainabs[0].customer_id, Some(9));
    assert!(!zainabs[0].waiting_to_sync);
}
