//! SYN-6: the device's shift and cash closing (shift_close.schema.json; envelope.md; Q-064,
//! Q-067). At most one open shift with its opening float; a document with no open shift opens
//! one with a float of 0; the closing is computed from the device's own documents in the shift,
//! signed and saved like a sale, and is final before they sync.
#![allow(non_snake_case)]

mod support;

use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use pharmica_pos::{CustomerInput, PayoutInput};
use serde_json::{json, Value};
use support::*;

const CUSTOMER_ID: i64 = 42;

fn verifies(public_key: &[u8], bytes: &[u8], signature: &[u8]) -> bool {
    let key = VerifyingKey::from_bytes(public_key.try_into().expect("32-byte public key")).unwrap();
    let signature = Signature::from_slice(signature).expect("64-byte signature");
    key.verify(bytes, &signature).is_ok()
}

fn payout(amount_paisa: i64) -> PayoutInput {
    PayoutInput {
        cashier_user_id: CASHIER_USER_ID,
        amount_paisa,
        reason: "expense".to_string(),
        note: None,
    }
}

/// Tender totals as sorted (method, amount) pairs.
fn totals(value: &Value) -> Vec<(String, i64)> {
    let mut pairs: Vec<(String, i64)> = value
        .as_array()
        .expect("tender_totals is an array")
        .iter()
        .map(|t| {
            (
                t["method"].as_str().unwrap().to_string(),
                t["amount_paisa"].as_i64().unwrap(),
            )
        })
        .collect();
    pairs.sort();
    pairs
}

/// A ready rig that may give customer 42 up to Rs 1,000 of credit.
fn rig_with_credit() -> Rig {
    let mut rig = Rig::ready();
    serve_credit_limits(&rig.server, &[(CUSTOMER_ID, 100_000, 0)]);
    rig.pos().sync().expect("pull credit limits");
    rig
}

#[test]
fn test_SYN_6_open_shift_sets_float() {
    let mut rig = Rig::ready();
    assert_eq!(
        rig.pos().current_shift().unwrap(),
        None,
        "no shift is open after registration"
    );

    let shift = rig.pos().open_shift(500_000).expect("open the shift");

    assert_eq!(shift.opening_float_paisa, 500_000);
    assert!(shift.opened_at.starts_with("20"), "{}", shift.opened_at);
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift.clone()));

    // The open shift is kept in the device database.
    rig.reopen();
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift.clone()));

    // Documents made now belong to it.
    let sale = rig.sell(2);
    let doc = held_document(rig.pos(), &sale.doc_id);
    assert_eq!(doc["shift_id"], json!(shift.shift_id));

    // At most one shift is open: opening another is refused and the open one is unchanged.
    assert!(rig.pos().open_shift(1_000).is_err());
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift));
}

#[test]
fn test_SYN_6_document_without_open_shift_opens_one_with_zero_float() {
    let mut rig = Rig::ready();
    assert_eq!(rig.pos().current_shift().unwrap(), None);

    let sale = rig.sell(3);
    assert!(sale.shift_opened, "the cashier is told a shift opened");
    assert!(!rig.sell(1).shift_opened, "only the sale that opened it");

    let shift = rig
        .pos()
        .current_shift()
        .unwrap()
        .expect("the sale opened a shift");
    assert_eq!(shift.opening_float_paisa, 0);
    let doc = held_document(rig.pos(), &sale.doc_id);
    assert_eq!(doc["shift_id"], json!(shift.shift_id));

    // A pay-out with no open shift does the same.
    let mut other = Rig::ready();
    let done = other.pos().record_payout(&payout(700)).expect("pay out");
    let opened = other
        .pos()
        .current_shift()
        .unwrap()
        .expect("the pay-out opened a shift");
    assert_eq!(opened.opening_float_paisa, 0);
    assert_eq!(done.shift_id, opened.shift_id);

    // The closing starts from that float of 0.
    let closing = rig.pos().close_shift(CASHIER_USER_ID, 400).expect("close");
    assert_eq!(closing.opening_float_paisa, 0);
    assert_eq!(closing.expected_cash_paisa, 400);
}

#[test]
fn test_SYN_6_closing_totals_computed_from_own_documents() {
    let mut rig = rig_with_credit();

    // An earlier shift's documents are not part of this closing.
    rig.pos().open_shift(1_000).unwrap();
    rig.sell(9);
    rig.pos().record_payout(&payout(999)).unwrap();
    rig.pos().close_shift(CASHIER_USER_ID, 1_000).unwrap();

    let shift = rig.pos().open_shift(10_000).unwrap();
    // Cash 300; cash 200 + card 300; udhaar 200 for a customer; a pay-out of 150.
    rig.pos()
        .complete_sale(&tendered_sale(3, vec![tender("cash", 300, None)], None))
        .unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(
            5,
            vec![
                tender("cash", 200, None),
                tender("card", 300, Some("CARD-1")),
            ],
            None,
        ))
        .unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(
            2,
            vec![tender("udhaar", 200, None)],
            Some(CustomerInput::Existing {
                customer_id: CUSTOMER_ID,
            }),
        ))
        .unwrap();
    rig.pos().record_payout(&payout(150)).unwrap();

    let closing = rig.pos().close_shift(CASHIER_USER_ID, 10_350).unwrap();

    assert_eq!(closing.shift_id, shift.shift_id);
    assert_eq!(closing.opening_float_paisa, 10_000);
    assert_eq!(closing.sale_count, 3);
    assert_eq!(closing.payout_total_paisa, 150);
    assert_eq!(closing.refund_total_paisa, 0);
    // Expected cash = float + cash tenders - pay-outs (refunds are 0 until returns, Q-067).
    assert_eq!(closing.expected_cash_paisa, 10_000 + 500 - 150);
    let mut returned: Vec<(String, i64)> = closing
        .tender_totals
        .iter()
        .map(|t| (t.method.clone(), t.amount_paisa))
        .collect();
    returned.sort();
    let expected = vec![
        ("card".to_string(), 300),
        ("cash".to_string(), 500),
        ("udhaar".to_string(), 200),
    ];
    assert_eq!(returned, expected, "one entry per method used");

    // The saved document carries the same figures.
    let doc = held_document(rig.pos(), &closing.doc_id);
    let body = &doc["body"];
    assert_eq!(doc["shift_id"], json!(shift.shift_id));
    assert_eq!(body["opened_at"], json!(shift.opened_at));
    assert_eq!(body["opening_float_paisa"], json!(10_000));
    assert_eq!(body["sale_count"], json!(3));
    assert_eq!(body["payout_total_paisa"], json!(150));
    assert_eq!(body["refund_total_paisa"], json!(0));
    assert_eq!(body["expected_cash_paisa"], json!(10_350));
    assert_eq!(totals(&body["tender_totals"]), expected);
}

#[test]
fn test_SYN_6_closing_variance_is_counted_minus_expected() {
    for (counted, variance) in [(10_300, -50), (10_350, 0), (10_425, 75), (0, -10_350)] {
        let mut rig = Rig::ready();
        rig.pos().open_shift(10_000).unwrap();
        rig.pos()
            .complete_sale(&tendered_sale(5, vec![tender("cash", 500, None)], None))
            .unwrap();
        rig.pos().record_payout(&payout(150)).unwrap();

        let closing = rig.pos().close_shift(CASHIER_USER_ID, counted).unwrap();

        assert_eq!(closing.expected_cash_paisa, 10_350, "counted {counted}");
        assert_eq!(closing.counted_cash_paisa, counted);
        assert_eq!(closing.variance_paisa, variance, "counted {counted}");
        let body = held_document(rig.pos(), &closing.doc_id)["body"].clone();
        assert_eq!(body["counted_cash_paisa"], json!(counted));
        assert_eq!(body["variance_paisa"], json!(variance));
    }
}

#[test]
fn test_SYN_6_closing_final_before_documents_sync() {
    let mut rig = Rig::ready();
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();
    let requests_before = rig.server.request_count();

    // Offline all shift: sales, a pay-out and the closing, none of them synced.
    rig.pos().open_shift(2_000).unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(4, vec![tender("cash", 400, None)], None))
        .unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(
            2,
            vec![tender("jazzcash", 200, Some("JC-77"))],
            None,
        ))
        .unwrap();
    rig.pos().record_payout(&payout(100)).unwrap();
    let closing = rig
        .pos()
        .close_shift(CASHIER_USER_ID, 2_300)
        .expect("close offline");

    assert_eq!(
        rig.server.request_count(),
        requests_before,
        "closing needs no server"
    );
    assert_eq!(closing.expected_cash_paisa, 2_300);
    assert_eq!(closing.variance_paisa, 0);
    assert_eq!(closing.sale_count, 2);
    assert_eq!(
        rig.pos().current_shift().unwrap(),
        None,
        "the shift is closed"
    );
    let held = rig.pos().held_documents().unwrap();
    assert_eq!(held.len(), 4);
    assert!(held.iter().all(|d| !d.acknowledged));
    let saved = held
        .iter()
        .find(|d| d.doc_id == closing.doc_id)
        .unwrap()
        .bytes
        .clone();

    // Syncing later sends the closing as saved; nothing is recomputed.
    rig.server.with(|s| s.online = true);
    rig.pos().sync().unwrap();
    let sent = sent_batches(&rig.server.requests());
    let sent_closing: Vec<Vec<u8>> = sent
        .iter()
        .flatten()
        .filter(|(id, _, _)| *id == closing.doc_id)
        .map(|(_, bytes, _)| bytes.clone())
        .collect();
    assert_eq!(sent_closing, vec![saved.clone()]);
    let after: Vec<Vec<u8>> = rig
        .pos()
        .held_documents()
        .unwrap()
        .into_iter()
        .filter(|d| d.doc_id == closing.doc_id)
        .map(|d| d.bytes)
        .collect();
    assert_eq!(after, vec![saved]);
}

#[test]
fn test_SYN_6_shift_close_document_signed_and_saved() {
    let mut rig = Rig::ready();
    let shift = rig.pos().open_shift(5_000).unwrap();
    let sale = rig.sell(2);

    let closing = rig.pos().close_shift(CASHIER_USER_ID, 5_200).unwrap();

    // Saved, synced to disk, across a restart.
    rig.reopen();
    let held = rig.pos().held_documents().unwrap();
    let saved = held
        .iter()
        .find(|d| d.doc_id == closing.doc_id)
        .expect("the closing is held");
    assert!(!saved.acknowledged);
    assert!(verifies(
        &registered_public_key(&rig.server),
        &saved.bytes,
        &saved.signature
    ));

    // Envelope (envelope.md section 2): the next device sequence, the shift's ID.
    let doc: Value = serde_json::from_slice(&saved.bytes).unwrap();
    assert_eq!(doc["doc_type"], json!("shift_close"));
    // Sent as shift_close schema_version 4 since slice 12 (SYN-6, Q-162).
    assert_eq!(doc["schema_version"], json!(4));
    assert_eq!(doc["install_epoch"], json!(2));
    assert_eq!(doc["device_sequence"], json!(sale.device_sequence + 1));
    assert_eq!(closing.device_sequence, sale.device_sequence + 1);
    assert_eq!(doc["receipt_number"], json!("B2-W3-E2-000002"));
    assert_eq!(doc["shift_id"], json!(shift.shift_id));
    assert!(doc["captured_offline"].is_boolean());
    let doc_id = doc["doc_id"].as_str().unwrap();
    assert_eq!(doc_id, closing.doc_id);
    assert_eq!(doc_id.as_bytes()[14], b'7', "UUIDv7: {doc_id}");

    // Body (shift_close.v4.schema.json since slice 12): exactly its fields, integer paisa.
    let body = doc["body"].as_object().unwrap();
    let mut keys: Vec<&str> = body.keys().map(String::as_str).collect();
    keys.sort();
    assert_eq!(
        keys,
        vec![
            "cancel_count",
            "cashier_user_id",
            "clock_confirmation",
            "closed_at",
            "counted_cash_paisa",
            "expected_cash_paisa",
            "khata_payment_count",
            "khata_payment_totals",
            "khata_refund_total_paisa",
            "opened_at",
            "opening_float_paisa",
            "payout_total_paisa",
            "refund_total_paisa",
            "return_count",
            "sale_count",
            "tender_totals",
            "variance_paisa",
            "void_count"
        ]
    );
    assert_eq!(body["cashier_user_id"], json!(CASHIER_USER_ID));
    assert_eq!(body["counted_cash_paisa"], json!(5_200));
    assert_eq!(body["expected_cash_paisa"], json!(5_200));
    assert_eq!(body["variance_paisa"], json!(0));
    assert_eq!(
        body["tender_totals"],
        json!([{ "method": "cash", "amount_paisa": 200 }])
    );

    // Sent like a sale, with doc_type shift_close in clear text.
    rig.pos().sync().unwrap();
    let types = sent_doc_types(&rig.server.requests());
    assert_eq!(
        types.get(&closing.doc_id).map(String::as_str),
        Some("shift_close")
    );
    assert_eq!(types.get(&sale.doc_id).map(String::as_str), Some("sale"));
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .all(|d| d.acknowledged));
}

#[test]
fn test_SYN_6_next_document_after_close_opens_new_shift() {
    let mut rig = Rig::ready();
    let first = rig.pos().open_shift(3_000).unwrap();
    rig.sell(1);
    rig.pos().close_shift(CASHIER_USER_ID, 3_100).unwrap();
    assert_eq!(rig.pos().current_shift().unwrap(), None);

    let sale = rig.sell(2);

    let second = rig
        .pos()
        .current_shift()
        .unwrap()
        .expect("the sale opened a new shift");
    assert_ne!(second.shift_id, first.shift_id);
    assert_eq!(second.opening_float_paisa, 0);
    let docs = held_documents_json(rig.pos());
    let last = docs.last().unwrap();
    assert_eq!(last["doc_id"], json!(sale.doc_id));
    assert_eq!(last["shift_id"], json!(second.shift_id));

    // Its closing counts only the new shift's sale.
    let closing = rig.pos().close_shift(CASHIER_USER_ID, 200).unwrap();
    assert_eq!(closing.shift_id, second.shift_id);
    assert_eq!(closing.sale_count, 1);
    assert_eq!(closing.expected_cash_paisa, 200);
}

/// Q-146 (owner, 2026-12-14): closing a shift prints the shift summary on the receipt printer:
/// opening float, takings by payment method, pay-outs, expected, counted and variance, amounts as
/// on receipts ("Rs 101.50"). `ShiftClosing` gains `printed: bool`, false when the printer
/// failed; a print failure never undoes the closing (it stays saved and the shift is closed).
#[test]
fn test_SYN_6_shift_close_prints_summary() {
    let mut rig = Rig::ready();
    rig.pos().open_shift(10_000).unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(3, vec![tender("cash", 300, None)], None))
        .unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(
            4,
            vec![tender("card", 400, Some("CARD-1"))],
            None,
        ))
        .unwrap();
    rig.pos().record_payout(&payout(150)).unwrap();
    let prints_before = rig.printer.printed().len();

    let closing = rig.pos().close_shift(CASHIER_USER_ID, 10_200).unwrap();
    assert_eq!(closing.expected_cash_paisa, 10_150);
    assert_eq!(closing.variance_paisa, 50);
    assert!(closing.printed, "the summary printed");

    let prints = rig.printer.printed();
    assert_eq!(prints.len(), prints_before + 1, "one summary printed");
    let summary = String::from_utf8_lossy(&prints[prints.len() - 1]).to_lowercase();
    for (what, needle) in [
        ("opening float label", "opening float"),
        ("opening float", "rs 100.00"),
        ("cash takings", "rs 3.00"),
        ("card label", "card"),
        ("card takings", "rs 4.00"),
        ("pay-outs label", "pay"),
        ("pay-outs", "rs 1.50"),
        ("expected label", "expected"),
        ("expected", "rs 101.50"),
        ("counted label", "counted"),
        ("counted", "rs 102.00"),
        ("variance label", "variance"),
        ("variance", "rs 0.50"),
    ] {
        assert!(summary.contains(needle), "{what}: {needle} in\n{summary}");
    }

    // A printer failure: the closing is saved and the shift closed; printed is false.
    rig.pos().open_shift(5_000).unwrap();
    rig.sell(2);
    rig.printer.fail_with(Some("out of paper"));
    let closing = rig
        .pos()
        .close_shift(CASHIER_USER_ID, 5_200)
        .expect("a print failure does not undo the closing");
    assert!(!closing.printed);
    assert!(rig.pos().current_shift().unwrap().is_none(), "shift closed");
    let doc = held_document(rig.pos(), &closing.doc_id);
    assert_eq!(doc["body"]["counted_cash_paisa"], json!(5_200));
}
