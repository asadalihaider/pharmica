//! Slice 12: returns, exchanges, cancellations and voids at the counter (RET-1, RET-2, RET-3,
//! PRM-2, SYN-6; Q-162; return.schema.json, sale_cancel.schema.json, sale_void.schema.json,
//! shift_close.v4.schema.json; sync-api.yaml `bills`, `offline_refund_cap_paisa`, POST /approvals).
//!
//! API under test:
//! - `Pos::find_bill(receipt_number) -> Option<FoundBill>`: a bill of the store from `/sync/state`
//!   `bills` (kept 90 days), or one of this counter's own bills, with each line's
//!   `remaining_base_units` (sold, less returned on the server, less this counter's returns not
//!   yet posted), `own`, `synced` (on the server) and `voided`.
//! - `Pos::record_return(&ReturnInput { cashier_user_id, receipt_number, lines: [ReturnLineInput
//!   { original_line_id, quantity_base_units }] }) -> CompletedRefund`: a signed `return`
//!   document. Each line's refund is units x paid / sold, rounded down; the return that takes the
//!   line's last units gets the rest of what was paid. The udhaar the bill still has comes off the
//!   khata first, the rest is paid back in cash. Cash refunds while offline are capped per shift
//!   by the store's `offline_refund_cap_paisa` (default Rs 5,000); `offline_refund_left()` is
//!   None online. Prints a refund slip.
//! - `Pos::record_return_without_bill(&NoBillReturnInput { cashier_user_id, lines: [SaleLineInput],
//!   reason, reason_note, approval_id })`: units at the current price, refunded in cash.
//! - `SaleInput.exchange: Option<ExchangeCredit { receipt_number, lines }>`: `complete_sale` saves
//!   one `return` document with `returned_lines` and `new_lines`; its total is signed.
//! - `Pos::cancel_sale(cashier_user_id, receipt_number, reason)`: this counter's own bill, not
//!   synced yet. `Pos::void_sale(cashier_user_id, receipt_number, reason, approval_id)`: a synced
//!   bill. Both refund what is left and put the units back on the shelf.
//! - `Pos::request_approval(action, approver_user_id, pin) -> approval_id`: online only, started by
//!   the user who unlocked the POS.
//! - A provisional line (CAT-3, Q-214) is never offered or taken as a return, but a cancellation
//!   refunds it with the rest of its bill, named on the slip as on the receipt.
//! - Shift closings are version 4 with the shift's refunds and counts.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{
    CustomerInput, Error, ExchangeCredit, NoBillReturnInput, ProvisionalLineInput, ReturnInput,
    ReturnLineInput, SaleInput, SaleLineInput,
};
use serde_json::{json, Value};
use support::*;

const OTHER_DEVICE: i64 = 9;
const STORE_BILL: &str = "B2-W4-E1-000005";
const STORE_DOC: &str = "0192f3a1-0000-7000-8000-000000000005";
const LINE_A: &str = "0192f3a1-0000-7000-8000-0000000000a1";
const LINE_B: &str = "0192f3a1-0000-7000-8000-0000000000b1";
const IMRAN: i64 = 42;

/// One sync-api.yaml BillItem line of the test product.
fn bill_line(line_id: &str, quantity: i64, paid_paisa: i64, returned: i64) -> Value {
    json!({
        "line_id": line_id,
        "product_id": PRODUCT_ID,
        "pack_units": 10,
        "quantity_base_units": quantity,
        "paid_paisa": paid_paisa,
        "returned_base_units": returned
    })
}

/// One sync-api.yaml BillItem from another counter of the store.
fn bill_item(
    receipt_number: &str,
    doc_id: &str,
    occurred_at: &str,
    customer_id: Option<i64>,
    udhaar_paisa: i64,
    lines: Vec<Value>,
) -> Value {
    let total: i64 = lines
        .iter()
        .map(|l| l["paid_paisa"].as_i64().unwrap())
        .sum();
    json!({
        "doc_id": doc_id,
        "device_id": OTHER_DEVICE,
        "receipt_number": receipt_number,
        "occurred_at": occurred_at,
        "customer_id": customer_id,
        "total_paisa": total,
        "udhaar_paisa": udhaar_paisa,
        "voided": false,
        "lines": lines
    })
}

/// A rig at t0 whose server sends these store bills.
fn rig_with_bills(bills: Vec<Value>) -> Rig {
    let mut rig = Rig::at_t0();
    rig.server.with(|s| s.changes["bills"] = json!(bills));
    rig.pos().sync().expect("pull the store's bills");
    rig
}

/// The store bill STORE_BILL with one line of `quantity` units paid `paid` in cash.
fn rig_with_store_bill(quantity: i64, paid: i64, returned: i64) -> Rig {
    rig_with_bills(vec![bill_item(
        STORE_BILL,
        STORE_DOC,
        "2026-12-09T15:00:00+05:00",
        None,
        0,
        vec![bill_line(LINE_A, quantity, paid, returned)],
    )])
}

fn returning(receipt_number: &str, lines: &[(&str, i64)]) -> ReturnInput {
    ReturnInput {
        cashier_user_id: CASHIER_USER_ID,
        receipt_number: receipt_number.to_string(),
        lines: lines
            .iter()
            .map(|(line_id, quantity)| ReturnLineInput {
                original_line_id: line_id.to_string(),
                quantity_base_units: *quantity,
            })
            .collect(),
    }
}

fn remaining(rig: &mut Rig, receipt_number: &str, line_id: &str) -> i64 {
    rig.pos()
        .find_bill(receipt_number)
        .unwrap()
        .expect("the bill is found")
        .lines
        .iter()
        .find(|l| l.line_id == line_id)
        .expect("the line is on the bill")
        .remaining_base_units
}

fn go_offline(rig: &mut Rig) {
    rig.server.with(|s| s.online = false);
    // A failed sync marks the counter offline.
    let _ = rig.pos().sync();
}

fn held_count(rig: &mut Rig) -> usize {
    rig.pos().held_documents().unwrap().len()
}

#[test]
fn test_RET_1_find_bill_from_store_bills_and_own_bills() {
    let mut rig = rig_with_bills(vec![bill_item(
        STORE_BILL,
        STORE_DOC,
        "2026-12-09T15:00:00+05:00",
        Some(IMRAN),
        0,
        vec![bill_line(LINE_A, 3, 300, 1), bill_line(LINE_B, 10, 950, 0)],
    )]);

    let store = rig.pos().find_bill(STORE_BILL).unwrap().expect("found");
    assert_eq!(store.doc_id, STORE_DOC);
    assert_eq!(store.device_id, OTHER_DEVICE);
    assert_eq!(store.customer_id, Some(IMRAN));
    assert_eq!(store.total_paisa, 1_250);
    assert!(!store.own);
    assert!(store.synced);
    assert!(!store.voided);
    let lines: Vec<(String, String, i64, i64, i64)> = store
        .lines
        .iter()
        .map(|l| {
            (
                l.line_id.clone(),
                l.name.clone(),
                l.quantity_base_units,
                l.paid_paisa,
                l.remaining_base_units,
            )
        })
        .collect();
    assert_eq!(
        lines,
        vec![
            (LINE_A.to_string(), "Panadol 500mg".to_string(), 3, 300, 2),
            (LINE_B.to_string(), "Panadol 500mg".to_string(), 10, 950, 10),
        ]
    );

    // A bill of this counter is found at once, before it syncs.
    let sale = rig.sell(3);
    let own = rig
        .pos()
        .find_bill(&sale.receipt_number)
        .unwrap()
        .expect("own bill");
    assert_eq!(own.doc_id, sale.doc_id);
    assert_eq!(own.device_id, DEVICE_ID);
    assert!(own.own);
    assert!(!own.synced);
    assert_eq!(own.total_paisa, 300);
    assert_eq!(own.lines.len(), 1);
    assert_eq!(own.lines[0].paid_paisa, 300);
    assert_eq!(own.lines[0].remaining_base_units, 3);

    rig.pos().sync().unwrap();
    let own = rig.pos().find_bill(&sale.receipt_number).unwrap().unwrap();
    assert!(own.synced);

    // Spaces and case do not matter; an unknown number finds nothing.
    assert!(rig.pos().find_bill(" b2-w4-e1-000005 ").unwrap().is_some());
    assert!(rig.pos().find_bill("B2-W4-E1-999999").unwrap().is_none());
}

#[test]
fn test_RET_1_return_refund_from_paid_amount_with_remainder_on_last_return() {
    let mut rig = rig_with_store_bill(3, 10_000, 0);
    go_offline(&mut rig);

    let first = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 1)]))
        .expect("return one");
    // Rs 33.33 of the line, Rs 33 in cash: cash refunds round down (ACC-4, Q-268).
    assert_eq!(first.refund_paisa, 3_300);
    assert_eq!(first.cash_refund_paisa, 3_300);
    assert_eq!(first.khata_refund_paisa, 0);
    assert!(first.printed);
    assert_eq!(remaining(&mut rig, STORE_BILL, LINE_A), 2);

    let doc = held_document(rig.pos(), &first.doc_id);
    assert_eq!(doc["doc_type"], json!("return"));
    assert_eq!(doc["schema_version"], json!(1));
    let body = &doc["body"];
    let mut keys: Vec<&str> = body
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    keys.sort();
    assert_eq!(
        keys,
        vec![
            "cash_rounding_paisa",
            "cashier_user_id",
            "kind",
            "original",
            "returned_lines",
            "tenders",
            "total_paisa"
        ]
    );
    assert_eq!(body["kind"], json!("with_bill"));
    assert_eq!(
        body["original"],
        json!({ "sale_doc_id": STORE_DOC, "receipt_number": STORE_BILL })
    );
    let line = &body["returned_lines"][0];
    assert_eq!(line["original_line_id"], json!(LINE_A));
    assert_eq!(line["product_id"], json!(PRODUCT_ID));
    assert_eq!(line["quantity_base_units"], json!(1));
    assert_eq!(line["refund_paisa"], json!(3_333));
    assert_eq!(line["line_id"].as_str().unwrap().as_bytes()[14], b'7');
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": -3_300 }])
    );
    assert_eq!(body["cash_rounding_paisa"], json!(33));
    assert_eq!(body["total_paisa"], json!(-3_300));

    // The rest of the line: what was paid less what the first return took.
    let last = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 2)]))
        .expect("return the rest");
    let line = &held_document(rig.pos(), &last.doc_id)["body"]["returned_lines"][0];
    assert_eq!(line["refund_paisa"], json!(6_667));
    assert_eq!(last.refund_paisa, 6_600);
    assert_eq!(remaining(&mut rig, STORE_BILL, LINE_A), 0);

    // Returned units go to quarantine: saleable stock does not change.
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 100);
    // The slip is printed.
    let printed = rig.printer.printed();
    assert!(contains(printed.last().unwrap(), b"REFUND"));
}

#[test]
fn test_RET_1_return_capped_at_remaining_quantity() {
    let mut rig = rig_with_store_bill(3, 300, 2);
    let before = held_count(&mut rig);

    for lines in [
        vec![(LINE_A, 2)],
        vec![(LINE_A, 0)],
        vec![(LINE_B, 1)],
        vec![],
    ] {
        let refused = rig.pos().record_return(&returning(STORE_BILL, &lines));
        assert!(
            matches!(refused, Err(Error::Invalid(_))),
            "{lines:?}: {refused:?}"
        );
    }
    let unknown = rig
        .pos()
        .record_return(&returning("B2-W4-E1-999999", &[(LINE_A, 1)]));
    assert!(matches!(unknown, Err(Error::Invalid(_))));
    assert_eq!(held_count(&mut rig), before, "a refusal saves nothing");

    let done = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 1)]))
        .expect("the last unit");
    assert_eq!(done.refund_paisa, 100);
    let again = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 1)]));
    assert!(matches!(again, Err(Error::Invalid(_))));
}

#[test]
fn test_RET_1_return_udhaar_part_lowers_khata_rest_in_cash() {
    let mut rig = Rig::at_t0();
    serve_customers(
        &rig.server,
        vec![credit_limit_item(
            IMRAN,
            "Imran Ali",
            None,
            None,
            1_000_000,
            600,
        )],
    );
    rig.server.with(|s| {
        s.changes["bills"] = json!([bill_item(
            STORE_BILL,
            STORE_DOC,
            "2026-12-09T15:00:00+05:00",
            Some(IMRAN),
            600,
            vec![bill_line(LINE_A, 10, 1_000, 0)],
        )])
    });
    rig.pos().sync().unwrap();

    let done = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 7)]))
        .unwrap();
    assert_eq!(done.refund_paisa, 700);
    assert_eq!(done.khata_refund_paisa, 600);
    assert_eq!(done.cash_refund_paisa, 100);
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    assert_eq!(
        body["tenders"],
        json!([
            { "method": "udhaar", "amount_paisa": -600 },
            { "method": "cash", "amount_paisa": -100 }
        ])
    );
    assert_eq!(
        body["customer"],
        json!({ "kind": "existing", "customer_id": IMRAN })
    );
    assert_eq!(body["total_paisa"], json!(-700));

    let balance = rig
        .pos()
        .customer_rows()
        .unwrap()
        .into_iter()
        .find(|c| c.customer_id == Some(IMRAN))
        .unwrap()
        .balance_paisa;
    assert_eq!(balance, 0, "the khata part comes off the balance at once");

    // The bill's udhaar is used up: the rest is cash.
    let rest = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 3)]))
        .unwrap();
    assert_eq!(rest.khata_refund_paisa, 0);
    assert_eq!(rest.cash_refund_paisa, 300);
    let body = held_document(rig.pos(), &rest.doc_id)["body"].clone();
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": -300 }])
    );
    assert!(body.get("customer").is_none());
}

#[test]
fn test_RET_1_offline_refunds_capped_per_shift() {
    let mut rig = Rig::at_t0();
    rig.server.with(|s| {
        s.offline_refund_cap_paisa = Some(5_000);
        s.changes["bills"] = json!([bill_item(
            STORE_BILL,
            STORE_DOC,
            "2026-12-09T15:00:00+05:00",
            None,
            0,
            vec![bill_line(LINE_A, 100, 10_000, 0)],
        )]);
    });
    rig.pos().sync().unwrap();
    assert_eq!(
        rig.pos().offline_refund_left().unwrap(),
        None,
        "no cap online"
    );

    go_offline(&mut rig);
    assert_eq!(rig.pos().offline_refund_left().unwrap(), Some(5_000));
    rig.pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 30)]))
        .expect("Rs 30 within the cap");
    assert_eq!(rig.pos().offline_refund_left().unwrap(), Some(2_000));

    let before = held_count(&mut rig);
    let over = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 30)]));
    assert!(matches!(over, Err(Error::Invalid(_))), "{over:?}");
    assert_eq!(held_count(&mut rig), before);
    rig.pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 20)]))
        .expect("exactly the rest of the cap");
    assert_eq!(rig.pos().offline_refund_left().unwrap(), Some(0));

    // Back online there is no cap.
    rig.server.with(|s| s.online = true);
    rig.pos().sync().unwrap();
    rig.pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 30)]))
        .expect("online refunds are not capped");

    // The cap counts per shift: a new shift starts again from the cap.
    go_offline(&mut rig);
    assert_eq!(rig.pos().offline_refund_left().unwrap(), Some(0));
    rig.pos().close_shift(CASHIER_USER_ID, 0).unwrap();
    rig.pos().open_shift(0).unwrap();
    assert_eq!(rig.pos().offline_refund_left().unwrap(), Some(5_000));
}

#[test]
fn test_RET_1_exchange_saved_as_one_return_document() {
    let mut rig = rig_with_store_bill(2, 200, 0);

    // Two units back (Rs 2), five new (Rs 5): the customer pays Rs 3.
    let sale = SaleInput {
        exchange: Some(ExchangeCredit {
            receipt_number: STORE_BILL.to_string(),
            lines: vec![ReturnLineInput {
                original_line_id: LINE_A.to_string(),
                quantity_base_units: 2,
            }],
        }),
        ..Rig::sale_of(5)
    };
    let done = rig.pos().complete_sale(&sale).expect("exchange");
    assert_eq!(done.total_paisa, 300);

    let docs = held_documents_json(rig.pos());
    assert_eq!(docs.len(), 1, "one document for the exchange");
    let doc = &docs[0];
    assert_eq!(doc["doc_type"], json!("return"));
    let body = &doc["body"];
    assert_eq!(body["kind"], json!("with_bill"));
    assert_eq!(body["returned_lines"][0]["refund_paisa"], json!(200));
    let new_line = &body["new_lines"][0];
    assert_eq!(new_line["quantity_base_units"], json!(5));
    assert_eq!(new_line["line_amount_paisa"], json!(500));
    assert_eq!(new_line["item"]["pack_id"], json!(PACK_ID));
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 300 }])
    );
    assert_eq!(body["total_paisa"], json!(300));
    assert_eq!(
        rig.pos().stock(PRODUCT_ID).unwrap(),
        95,
        "new units leave the shelf"
    );
    assert_eq!(remaining(&mut rig, STORE_BILL, LINE_A), 0);

    // An exchange worth less than the return pays back the difference in cash.
    let mut rig = rig_with_store_bill(2, 200, 0);
    let sale = SaleInput {
        exchange: Some(ExchangeCredit {
            receipt_number: STORE_BILL.to_string(),
            lines: vec![ReturnLineInput {
                original_line_id: LINE_A.to_string(),
                quantity_base_units: 2,
            }],
        }),
        ..Rig::sale_of(1)
    };
    let done = rig.pos().complete_sale(&sale).unwrap();
    assert_eq!(done.total_paisa, -100);
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": -100 }])
    );
    assert_eq!(body["total_paisa"], json!(-100));
}

#[test]
fn test_RET_1_store_bills_older_than_90_days_dropped() {
    // t0 is 2026-12-10 09:00 in Karachi.
    let mut rig = rig_with_bills(vec![
        bill_item(
            "B2-W4-E1-000001",
            "0192f3a1-0000-7000-8000-000000000001",
            "2026-09-10T08:00:00+05:00",
            None,
            0,
            vec![bill_line(LINE_A, 1, 100, 0)],
        ),
        bill_item(
            "B2-W4-E1-000002",
            "0192f3a1-0000-7000-8000-000000000002",
            "2026-09-12T10:00:00+05:00",
            None,
            0,
            vec![bill_line(LINE_B, 1, 100, 0)],
        ),
    ]);
    assert!(
        rig.pos().find_bill("B2-W4-E1-000001").unwrap().is_none(),
        "91 days old"
    );
    assert!(
        rig.pos().find_bill("B2-W4-E1-000002").unwrap().is_some(),
        "89 days old"
    );

    // Two days on, the next pull drops it.
    rig.advance(2 * DAY);
    rig.wake();
    rig.server.with(|s| s.changes["bills"] = json!([]));
    rig.pos().sync().unwrap();
    assert!(rig.pos().find_bill("B2-W4-E1-000002").unwrap().is_none());
}

#[test]
fn test_RET_1_bills_outside_return_window_not_found() {
    // t0 is 2026-12-10 09:00 in Karachi; the store accepts returns within 7 days (Q-163).
    let mut rig = Rig::at_t0();
    rig.server.with(|s| {
        s.return_window_days = Some(7);
        s.changes["bills"] = json!([
            bill_item(
                "B2-W4-E1-000001",
                "0192f3a1-0000-7000-8000-000000000001",
                "2026-12-02T08:00:00+05:00",
                None,
                0,
                vec![bill_line(LINE_A, 1, 100, 0)],
            ),
            bill_item(
                "B2-W4-E1-000002",
                "0192f3a1-0000-7000-8000-000000000002",
                "2026-12-04T10:00:00+05:00",
                None,
                0,
                vec![bill_line(LINE_B, 1, 100, 0)],
            ),
        ]);
    });
    rig.pos().sync().unwrap();
    assert_eq!(rig.pos().return_window_days().unwrap(), 7);
    assert!(
        rig.pos().find_bill("B2-W4-E1-000001").unwrap().is_none(),
        "8 days old"
    );
    assert!(
        rig.pos().find_bill("B2-W4-E1-000002").unwrap().is_some(),
        "6 days old"
    );
    let refused = rig
        .pos()
        .record_return(&returning("B2-W4-E1-000001", &[(LINE_A, 1)]))
        .expect_err("outside the window");
    assert!(matches!(refused, Error::Invalid(_)), "{refused:?}");

    // Widened to 90 days, the older bill can be returned again.
    rig.server.with(|s| s.return_window_days = Some(90));
    rig.pos().sync().unwrap();
    assert!(rig.pos().find_bill("B2-W4-E1-000001").unwrap().is_some());
}

#[test]
fn test_SYN_3_renamed_branch_code_used_for_new_receipts() {
    let mut rig = Rig::at_t0();
    let before = rig.sell(1);
    assert!(
        before.receipt_number.starts_with("B2-W"),
        "{}",
        before.receipt_number
    );

    // The owner renames the branch (Q-164); the counter takes it on its next sync.
    rig.server.with(|s| s.branch_code = Some("DHA".to_string()));
    rig.pos().sync().unwrap();
    let after = rig.sell(1);
    assert!(
        after.receipt_number.starts_with("DHA-W"),
        "{}",
        after.receipt_number
    );
    assert_eq!(
        before
            .receipt_number
            .rsplit('-')
            .next()
            .unwrap()
            .parse::<i64>()
            .unwrap()
            + 1,
        after
            .receipt_number
            .rsplit('-')
            .next()
            .unwrap()
            .parse::<i64>()
            .unwrap(),
        "the sequence carries on"
    );

    // The earlier bill keeps its number and is still found by it.
    assert!(rig
        .pos()
        .find_bill(&before.receipt_number)
        .unwrap()
        .is_some());
    assert!(rig
        .pos()
        .find_bill(&after.receipt_number)
        .unwrap()
        .is_some());
}

#[test]
fn test_RET_2_return_without_bill_needs_reason_and_approval() {
    let mut rig = Rig::at_t0();
    let input = |reason: &str, approval_id: &str| NoBillReturnInput {
        cashier_user_id: CASHIER_USER_ID,
        lines: vec![SaleLineInput {
            pack_id: PACK_ID,
            quantity_base_units: 3,
            batch: None,
            ..Default::default()
        }],
        reason: reason.to_string(),
        reason_note: Some("strip unopened".to_string()),
        approval_id: approval_id.to_string(),
    };

    for (reason, approval) in [
        ("", APPROVAL_ID),
        ("lost", APPROVAL_ID),
        ("damaged", ""),
        ("damaged", "not-a-uuid"),
    ] {
        let refused = rig
            .pos()
            .record_return_without_bill(&input(reason, approval));
        assert!(
            matches!(refused, Err(Error::Invalid(_))),
            "{reason} {approval}: {refused:?}"
        );
    }
    assert_eq!(held_count(&mut rig), 0);

    let done = rig
        .pos()
        .record_return_without_bill(&input("damaged", APPROVAL_ID))
        .expect("return without a bill");
    // Units at the current price: Rs 10 a pack of 10.
    assert_eq!(done.refund_paisa, 300);
    assert_eq!(done.cash_refund_paisa, 300);
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    let mut keys: Vec<&str> = body
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    keys.sort();
    assert_eq!(
        keys,
        vec![
            "approval_id",
            "cash_rounding_paisa",
            "cashier_user_id",
            "kind",
            "reason",
            "reason_note",
            "returned_lines",
            "tenders",
            "total_paisa"
        ]
    );
    assert_eq!(body["kind"], json!("without_bill"));
    assert_eq!(body["reason"], json!("damaged"));
    assert_eq!(body["reason_note"], json!("strip unopened"));
    assert_eq!(body["approval_id"], json!(APPROVAL_ID));
    let line = body["returned_lines"][0].as_object().unwrap();
    assert!(!line.contains_key("original_line_id"));
    assert_eq!(line["product_id"], json!(PRODUCT_ID));
    assert_eq!(line["quantity_base_units"], json!(3));
    assert_eq!(line["refund_paisa"], json!(300));
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": -300 }])
    );
    assert_eq!(
        rig.pos().stock(PRODUCT_ID).unwrap(),
        100,
        "into quarantine, not the shelf"
    );
}

#[test]
fn test_RET_3_cancel_only_unsynced_own_bill_with_reason() {
    let mut rig = rig_with_store_bill(2, 200, 0);
    go_offline(&mut rig);
    let sale = rig.sell(3);
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 97);

    let no_reason = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "  ");
    assert!(matches!(no_reason, Err(Error::Invalid(_))));
    let other_counter = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, STORE_BILL, "wrong bill");
    assert!(matches!(other_counter, Err(Error::Invalid(_))));

    let done = rig
        .pos()
        .cancel_sale(
            CASHIER_USER_ID,
            &sale.receipt_number,
            "Typed the wrong pack",
        )
        .expect("cancel");
    assert_eq!(done.refund_paisa, 300);
    assert_eq!(done.cash_refund_paisa, 300);
    let doc = held_document(rig.pos(), &done.doc_id);
    assert_eq!(doc["doc_type"], json!("sale_cancel"));
    assert_eq!(
        doc["body"],
        json!({
            "cashier_user_id": CASHIER_USER_ID,
            "original": { "sale_doc_id": sale.doc_id, "receipt_number": sale.receipt_number },
            "reason": "Typed the wrong pack",
            "tenders": [{ "method": "cash", "amount_paisa": -300 }],
            "total_paisa": -300
        })
    );
    assert_eq!(
        rig.pos().stock(PRODUCT_ID).unwrap(),
        100,
        "back on the shelf"
    );
    assert!(
        rig.pos()
            .find_bill(&sale.receipt_number)
            .unwrap()
            .unwrap()
            .voided
    );
    let twice = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "again");
    assert!(matches!(twice, Err(Error::Invalid(_))));

    // A synced bill is voided, not cancelled.
    rig.server.with(|s| s.online = true);
    let synced = rig.sell(1);
    rig.pos().sync().unwrap();
    let late = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &synced.receipt_number, "late");
    assert!(matches!(late, Err(Error::Invalid(_))));
}

#[test]
fn test_RET_3_void_needs_online_approval() {
    let mut rig = Rig::at_t0();
    let sale = rig.sell(4);

    // Not synced yet: it is cancelled, not voided.
    let unsynced = rig.pos().void_sale(
        CASHIER_USER_ID,
        &sale.receipt_number,
        "customer left",
        APPROVAL_ID,
    );
    assert!(matches!(unsynced, Err(Error::Invalid(_))));
    rig.pos().sync().unwrap();

    let approval_id = rig
        .pos()
        .request_approval("void_bill", MANAGER_USER_ID, MANAGER_PIN)
        .expect("approved online");
    assert_eq!(approval_id, APPROVAL_ID);
    let sent = rig
        .server
        .requests()
        .into_iter()
        .rfind(|r| r.path.ends_with("/approvals"))
        .expect("POST /approvals");
    assert_eq!(sent.method, "POST");
    let body: Value = serde_json::from_slice(sent.body.as_deref().unwrap()).unwrap();
    assert_eq!(
        body,
        json!({
            "action": "void_bill",
            "approver_user_id": MANAGER_USER_ID,
            "pin": MANAGER_PIN,
            "started_by_user_id": CASHIER_USER_ID
        })
    );

    let no_approval = rig
        .pos()
        .void_sale(CASHIER_USER_ID, &sale.receipt_number, "left", "");
    assert!(matches!(no_approval, Err(Error::Invalid(_))));

    let done = rig
        .pos()
        .void_sale(
            CASHIER_USER_ID,
            &sale.receipt_number,
            "customer left",
            &approval_id,
        )
        .expect("void");
    assert_eq!(done.refund_paisa, 400);
    let doc = held_document(rig.pos(), &done.doc_id);
    assert_eq!(doc["doc_type"], json!("sale_void"));
    assert_eq!(
        doc["body"],
        json!({
            "cashier_user_id": CASHIER_USER_ID,
            "original": { "sale_doc_id": sale.doc_id, "receipt_number": sale.receipt_number },
            "reason": "customer left",
            "approval_id": APPROVAL_ID,
            "tenders": [{ "method": "cash", "amount_paisa": -400 }],
            "total_paisa": -400
        })
    );
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), 100);
    let twice = rig
        .pos()
        .void_sale(CASHIER_USER_ID, &sale.receipt_number, "again", APPROVAL_ID);
    assert!(matches!(twice, Err(Error::Invalid(_))));
}

#[test]
fn test_PRM_2_approval_refused_offline() {
    let mut rig = Rig::at_t0();

    let unknown = rig
        .pos()
        .request_approval("discount", MANAGER_USER_ID, MANAGER_PIN);
    assert!(matches!(unknown, Err(Error::Invalid(_))));

    rig.server.with(|s| {
        s.approval_status = 403;
        s.approval_error = "wrong_pin".to_string();
    });
    let wrong = rig
        .pos()
        .request_approval("return_without_bill", MANAGER_USER_ID, "0000");
    assert!(
        matches!(&wrong, Err(Error::Server { status: 403, error }) if error == "wrong_pin"),
        "{wrong:?}"
    );

    rig.server.with(|s| s.online = false);
    let offline = rig
        .pos()
        .request_approval("return_without_bill", MANAGER_USER_ID, MANAGER_PIN);
    assert!(matches!(offline, Err(Error::Offline(_))), "{offline:?}");

    // Only the user who unlocked the POS starts an approval.
    rig.pos().lock().unwrap();
    let locked = rig
        .pos()
        .request_approval("return_without_bill", MANAGER_USER_ID, MANAGER_PIN);
    assert!(matches!(locked, Err(Error::Locked)), "{locked:?}");
}

#[test]
fn test_SYN_6_shift_close_v4_counts_refunds() {
    let mut rig = Rig::at_t0();
    serve_customers(
        &rig.server,
        vec![credit_limit_item(
            IMRAN,
            "Imran Ali",
            None,
            None,
            1_000_000,
            600,
        )],
    );
    rig.server.with(|s| {
        s.changes["bills"] = json!([bill_item(
            STORE_BILL,
            STORE_DOC,
            "2026-12-09T15:00:00+05:00",
            Some(IMRAN),
            600,
            vec![bill_line(LINE_A, 10, 1_000, 0)],
        )])
    });
    rig.pos().sync().unwrap();

    // Sales Rs 5 and Rs 4 in cash.
    rig.sell(5);
    let voided = rig.sell(4);
    rig.pos().sync().unwrap();
    // A return: Rs 6 off khata, Rs 1 cash.
    rig.pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 7)]))
        .unwrap();
    // An exchange collecting Rs 1 in cash: 3 back (Rs 3), 4 new (Rs 4).
    rig.pos()
        .complete_sale(&SaleInput {
            exchange: Some(ExchangeCredit {
                receipt_number: STORE_BILL.to_string(),
                lines: vec![ReturnLineInput {
                    original_line_id: LINE_A.to_string(),
                    quantity_base_units: 3,
                }],
            }),
            ..Rig::sale_of(4)
        })
        .unwrap();
    // A void of Rs 4, then a new bill of Rs 2 cancelled before it synced.
    rig.pos()
        .void_sale(CASHIER_USER_ID, &voided.receipt_number, "left", APPROVAL_ID)
        .unwrap();
    let unsynced = rig.sell(2);
    rig.pos()
        .cancel_sale(CASHIER_USER_ID, &unsynced.receipt_number, "wrong")
        .unwrap();

    // Cash: 500 + 400 + 200 sales, 100 exchange; out: 100 + 400 + 200.
    let closing = rig.pos().close_shift(CASHIER_USER_ID, 500).unwrap();
    assert_eq!(closing.refund_total_paisa, 700);
    assert_eq!(closing.khata_refund_total_paisa, 600);
    assert_eq!(closing.return_count, 2);
    assert_eq!(closing.void_count, 1);
    assert_eq!(closing.cancel_count, 1);
    assert_eq!(closing.expected_cash_paisa, 500);

    let doc = held_document(rig.pos(), &closing.doc_id);
    assert_eq!(doc["schema_version"], json!(4));
    let body = &doc["body"];
    assert_eq!(body["refund_total_paisa"], json!(700));
    assert_eq!(body["khata_refund_total_paisa"], json!(600));
    assert_eq!(body["return_count"], json!(2));
    assert_eq!(body["void_count"], json!(1));
    assert_eq!(body["cancel_count"], json!(1));
    assert_eq!(body["sale_count"], json!(3));
    assert_eq!(
        body["tender_totals"],
        json!([{ "method": "cash", "amount_paisa": 1_200 }])
    );
    assert_eq!(body["expected_cash_paisa"], json!(500));
    assert_eq!(body["variance_paisa"], json!(0));
}

/// Two units of the test product (Rs 2) and one item not in the catalog (Rs 50).
fn mixed_sale() -> SaleInput {
    SaleInput {
        provisional_lines: vec![ProvisionalLineInput {
            scan_code: Some("8961234567890".into()),
            name: Some("Imported cream".into()),
            quantity_base_units: 1,
            mrp_paisa: 5000,
        }],
        ..Rig::sale_of(2)
    }
}

#[test]
fn test_RET_3_cancel_refunds_items_not_in_the_catalog() {
    let mut rig = Rig::at_t0();
    let before = rig.pos().stock(PRODUCT_ID).unwrap();
    let sale = rig.pos().complete_sale(&mixed_sale()).expect("sale");
    assert_eq!(sale.total_paisa, 5200);

    let done = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "wrong customer")
        .expect("cancel");

    assert_eq!(done.refund_paisa, 5200, "the whole bill is paid back");
    assert_eq!(done.cash_refund_paisa, 5200);
    let doc = held_document(rig.pos(), &done.doc_id);
    assert_eq!(doc["body"]["total_paisa"], json!(-5200));
    assert_eq!(
        doc["body"]["tenders"],
        json!([{ "method": "cash", "amount_paisa": -5200 }])
    );
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), before);
    let slip = String::from_utf8_lossy(rig.printer.printed().last().unwrap()).into_owned();
    assert!(slip.contains("Imported cream"), "{slip}");
    let shift = rig.pos().shift_summary().unwrap().unwrap();
    assert_eq!(shift.refund_total_paisa, 5200);

    // A bill of such items only.
    let only = SaleInput {
        lines: vec![],
        ..mixed_sale()
    };
    let sale = rig.pos().complete_sale(&only).expect("sale");
    let done = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "wrong customer")
        .expect("cancel");
    assert_eq!(done.refund_paisa, 5000);
}

#[test]
fn test_RET_3_cancel_after_a_return_refunds_the_rest_of_a_mixed_bill() {
    let mut rig = Rig::at_t0();
    let sale = rig.pos().complete_sale(&mixed_sale()).expect("sale");
    let line = rig
        .pos()
        .find_bill(&sale.receipt_number)
        .unwrap()
        .unwrap()
        .lines[0]
        .line_id
        .clone();
    rig.pos()
        .record_return(&returning(&sale.receipt_number, &[(&line, 1)]))
        .expect("one unit back");

    let done = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "wrong customer")
        .expect("cancel");

    assert_eq!(done.refund_paisa, 5100);
}

#[test]
fn test_CAT_3_return_of_an_item_not_in_the_catalog_refused() {
    let mut rig = Rig::at_t0();
    let sale = rig.pos().complete_sale(&mixed_sale()).expect("sale");
    let line = held_document(rig.pos(), &sale.doc_id)["body"]["lines"][1]["line_id"]
        .as_str()
        .unwrap()
        .to_string();
    let held = held_count(&mut rig);

    let found = rig.pos().find_bill(&sale.receipt_number).unwrap().unwrap();
    assert_eq!(found.lines.len(), 1, "only the catalog line is offered");
    let refused = rig
        .pos()
        .record_return(&returning(&sale.receipt_number, &[(&line, 1)]));
    assert!(matches!(refused, Err(Error::Invalid(_))), "{refused:?}");
    assert_eq!(held_count(&mut rig), held, "nothing saved");
}

#[test]
fn test_RET_3_cancel_of_a_mixed_bill_takes_its_udhaar_off_the_khata_first() {
    let mut rig = Rig::at_t0();
    serve_customers(
        &rig.server,
        vec![credit_limit_item(
            IMRAN,
            "Imran Ali",
            None,
            None,
            1_000_000,
            0,
        )],
    );
    rig.pos().sync().unwrap();
    let sale = rig
        .pos()
        .complete_sale(&SaleInput {
            tenders: vec![tender("udhaar", 5000, None), tender("cash", 200, None)],
            customer: Some(CustomerInput::Existing { customer_id: IMRAN }),
            ..mixed_sale()
        })
        .expect("sale");

    let done = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "wrong customer")
        .expect("cancel");

    assert_eq!(done.khata_refund_paisa, 5000);
    assert_eq!(done.cash_refund_paisa, 200);
}

#[test]
fn test_CAT_3_synced_item_not_in_the_catalog_refunded_by_a_void_but_never_returned() {
    // Another counter's bill as the server sends it: 10 units for Rs 10 and an item not in the
    // catalog for Rs 50, against the suspense product (Q-241).
    let mut item = bill_line(LINE_B, 1, 5000, 0);
    item["product_id"] = json!(1);
    item["provisional"] = json!(true);
    let mut rig = rig_with_bills(vec![bill_item(
        STORE_BILL,
        STORE_DOC,
        "2026-12-09T15:00:00+05:00",
        None,
        0,
        vec![bill_line(LINE_A, 10, 1_000, 0), item],
    )]);

    let found = rig.pos().find_bill(STORE_BILL).unwrap().unwrap();
    let offered: Vec<&str> = found.lines.iter().map(|l| l.line_id.as_str()).collect();
    assert_eq!(offered, vec![LINE_A], "only the catalog line is offered");
    let refused = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_B, 1)]));
    assert!(matches!(refused, Err(Error::Invalid(_))), "{refused:?}");

    let done = rig
        .pos()
        .void_sale(CASHIER_USER_ID, STORE_BILL, "left", APPROVAL_ID)
        .expect("void");
    assert_eq!(done.refund_paisa, 6_000, "the whole bill is paid back");
}

/// Sells `units` of a medicine at Rs 5.90 a unit, paid in cash rounded down (ACC-4, Q-268).
fn rounded_cash_sale(rig: &mut Rig, units: i64) -> pharmica_pos::CompletedSale {
    rig.server
        .with(|s| s.changes["packs"][0]["reference_mrp_paisa"] = json!(5_900));
    rig.pos().sync().unwrap();
    rig.pos()
        .complete_sale(&SaleInput {
            cash_rounding_paisa: -(units * 590 % 100),
            ..Rig::sale_of(units)
        })
        .expect("a rounded cash bill")
}

#[test]
fn test_ACC_4_cancel_and_void_give_back_exactly_what_was_paid() {
    let mut rig = Rig::at_t0();
    // Rs 17.70, paid as Rs 17.
    let sale = rounded_cash_sale(&mut rig, 3);
    assert_eq!(sale.total_paisa, 1_700);
    let done = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "wrong pack")
        .unwrap();
    assert_eq!(done.cash_refund_paisa, 1_700);
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    assert_eq!(body["cash_rounding_paisa"], json!(70));
    assert_eq!(body["total_paisa"], json!(-1_700));
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": -1_700 }])
    );

    // The same once it synced, and after a return of one of the units (Rs 5.90, Rs 5 paid back):
    // the other two are worth Rs 11.80, Rs 11 in cash, so no more than was paid comes back.
    let sale = rounded_cash_sale(&mut rig, 3);
    rig.pos().sync().unwrap();
    let bill = rig.pos().find_bill(&sale.receipt_number).unwrap().unwrap();
    assert_eq!(bill.total_paisa, 1_700);
    let back = rig
        .pos()
        .record_return(&returning(
            &sale.receipt_number,
            &[(&bill.lines[0].line_id, 1)],
        ))
        .unwrap();
    assert_eq!(back.cash_refund_paisa, 500);
    let done = rig
        .pos()
        .void_sale(
            CASHIER_USER_ID,
            &sale.receipt_number,
            "customer left",
            APPROVAL_ID,
        )
        .unwrap();
    assert_eq!(done.cash_refund_paisa, 1_100);
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    assert_eq!(body["cash_rounding_paisa"], json!(80));
    assert_eq!(body["total_paisa"], json!(-1_100));
}

#[test]
fn test_ACC_4_exchange_rounds_cash_down_both_ways() {
    let exchange = |units: i64, rounding: i64| SaleInput {
        cash_rounding_paisa: rounding,
        exchange: Some(ExchangeCredit {
            receipt_number: STORE_BILL.to_string(),
            lines: vec![ReturnLineInput {
                original_line_id: LINE_A.to_string(),
                quantity_base_units: 2,
            }],
        }),
        ..Rig::sale_of(units)
    };

    // Rs 1.75 back, Rs 5 new: Rs 3.25 to pay, Rs 3 in cash.
    let mut rig = rig_with_store_bill(2, 175, 0);
    let done = rig.pos().complete_sale(&exchange(5, -25)).unwrap();
    assert_eq!(done.total_paisa, 300);

    // Rs 3.75 back, Rs 1 new: Rs 2.75 to pay back, Rs 2 in cash, rounded by the counter itself.
    let mut rig = rig_with_store_bill(2, 375, 0);
    let done = rig.pos().complete_sale(&exchange(1, 0)).unwrap();
    assert_eq!(done.total_paisa, -200);
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    assert_eq!(body["cash_rounding_paisa"], json!(75));
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": -200 }])
    );
}

/// The slip printed when the document was saved, without the cash drawer kick.
fn without_kick(slip: &[u8]) -> Vec<u8> {
    let kick = b"\x1bp\x00\x19\xfa";
    match slip.windows(kick.len()).position(|w| w == kick) {
        Some(at) => [&slip[..at], &slip[at + kick.len()..]].concat(),
        None => slip.to_vec(),
    }
}

/// Reprints the document two hours later: the same slip, the drawer shut, nothing new saved.
fn assert_reprints_the_same_slip(rig: &mut Rig, doc_id: &str) {
    let first = rig.printer.printed().last().unwrap().clone();
    let held = held_count(rig);
    rig.advance(2 * HOUR);
    rig.wake();
    rig.pos().reprint(doc_id).expect("the slip reprints");
    let again = rig.printer.printed().last().unwrap().clone();
    assert_eq!(
        String::from_utf8_lossy(&again),
        String::from_utf8_lossy(&without_kick(&first))
    );
    assert_eq!(held_count(rig), held, "a reprint saves nothing");
}

#[test]
fn test_RET_1_return_and_exchange_slips_reprint() {
    // A return whose refund comes partly off the khata.
    let mut rig = rig_with_bills(vec![bill_item(
        STORE_BILL,
        STORE_DOC,
        "2026-12-09T10:00:00+05:00",
        Some(IMRAN),
        100,
        vec![bill_line(LINE_A, 3, 300, 0)],
    )]);
    let done = rig
        .pos()
        .record_return(&returning(STORE_BILL, &[(LINE_A, 2)]))
        .expect("return");
    assert_eq!(
        (done.khata_refund_paisa, done.cash_refund_paisa),
        (100, 100)
    );
    assert_reprints_the_same_slip(&mut rig, &done.doc_id);

    // Exchanges: the customer pays on top, or is paid back.
    for units in [5, 1] {
        let mut rig = rig_with_store_bill(2, 200, 0);
        let sale = SaleInput {
            exchange: Some(ExchangeCredit {
                receipt_number: STORE_BILL.to_string(),
                lines: vec![ReturnLineInput {
                    original_line_id: LINE_A.to_string(),
                    quantity_base_units: 2,
                }],
            }),
            ..Rig::sale_of(units)
        };
        let done = rig.pos().complete_sale(&sale).expect("exchange");
        assert_reprints_the_same_slip(&mut rig, &done.doc_id);
    }
}

#[test]
fn test_RET_2_slip_of_a_return_without_a_bill_reprints() {
    let mut rig = Rig::at_t0();
    let done = rig
        .pos()
        .record_return_without_bill(&NoBillReturnInput {
            cashier_user_id: CASHIER_USER_ID,
            lines: Rig::sale_of(2).lines,
            reason: "damaged".into(),
            reason_note: None,
            approval_id: APPROVAL_ID.into(),
        })
        .expect("return without a bill");
    assert_reprints_the_same_slip(&mut rig, &done.doc_id);
}

#[test]
fn test_RET_3_cancel_and_void_slips_reprint() {
    // Cancelled after one unit came back, with an item not in the catalog.
    let mut rig = Rig::at_t0();
    let sale = rig.pos().complete_sale(&mixed_sale()).expect("sale");
    let line = rig
        .pos()
        .find_bill(&sale.receipt_number)
        .unwrap()
        .unwrap()
        .lines[0]
        .line_id
        .clone();
    rig.pos()
        .record_return(&returning(&sale.receipt_number, &[(&line, 1)]))
        .expect("one unit back");
    let done = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &sale.receipt_number, "wrong customer")
        .expect("cancel");
    assert_reprints_the_same_slip(&mut rig, &done.doc_id);

    let mut rig = Rig::at_t0();
    let sale = rig.sell(4);
    rig.pos().sync().unwrap();
    let done = rig
        .pos()
        .void_sale(CASHIER_USER_ID, &sale.receipt_number, "left", APPROVAL_ID)
        .expect("void");
    assert_reprints_the_same_slip(&mut rig, &done.doc_id);
}
