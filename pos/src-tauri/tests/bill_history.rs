//! Owner testing slice 12 (Q-165, Q-166, Q-168, Q-169): returns, exchanges, cancellations and
//! voids on the Bills screen, a bill's history, today's totals net of refunds, and finding this
//! counter's bill by its short number.
//!
//! API under test:
//! - `Pos::bills()`: every document the counter holds that is a bill or changes one, newest
//!   first, each with `kind` ("sale", "return", "exchange", "cancel", "void"), its signed
//!   `total_paisa` and `against_receipt_number` (the original bill, for all but a sale and a return
//!   without a bill).
//! - `Pos::bill_detail(doc_id)`: also for those documents. `kind`, `against_receipt_number`,
//!   `lines` (a sale's lines or an exchange's new lines), `returned_lines` (units back, amount =
//!   minus the refund) and `history`: the counter's own returns, exchanges, cancellations and voids
//!   against this bill, oldest first (`kind`, `doc_id`, `receipt_number`, `occurred_at`, `units`,
//!   `amount_paisa` = minus what was paid back for this bill), then one "elsewhere" entry with
//!   the units the server says other counters took back.
//! - `Pos::today_sales()`: `bill_count` counts sales and exchanges; `total_paisa` is sales and
//!   exchanges less refunds; `refund_paisa` is what returns, cancellations and voids paid back;
//!   tenders are net per method.
//! - `Pos::find_bill("13")`: digits alone find this counter's own bill with that sequence.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{ExchangeCredit, ReturnInput, ReturnLineInput, SaleInput};
use serde_json::json;
use support::*;

fn line_of(rig: &mut Rig, receipt_number: &str) -> String {
    rig.pos()
        .find_bill(receipt_number)
        .unwrap()
        .expect("the bill is found")
        .lines[0]
        .line_id
        .clone()
}

fn give_back(rig: &mut Rig, receipt_number: &str, units: i64) -> pharmica_pos::CompletedRefund {
    let line = line_of(rig, receipt_number);
    rig.pos()
        .record_return(&ReturnInput {
            cashier_user_id: CASHIER_USER_ID,
            receipt_number: receipt_number.to_string(),
            lines: vec![ReturnLineInput {
                original_line_id: line,
                quantity_base_units: units,
            }],
        })
        .expect("return")
}

fn exchange(
    rig: &mut Rig,
    receipt_number: &str,
    units: i64,
    new_units: i64,
) -> pharmica_pos::CompletedSale {
    let line = line_of(rig, receipt_number);
    rig.pos()
        .complete_sale(&SaleInput {
            exchange: Some(ExchangeCredit {
                receipt_number: receipt_number.to_string(),
                lines: vec![ReturnLineInput {
                    original_line_id: line,
                    quantity_base_units: units,
                }],
            }),
            ..Rig::sale_of(new_units)
        })
        .expect("exchange")
}

/// Three sales; one unit of the first back, two of the second exchanged for five new, the third
/// cancelled.
struct Day {
    rig: Rig,
    a: pharmica_pos::CompletedSale,
    b: pharmica_pos::CompletedSale,
    c: pharmica_pos::CompletedSale,
    ret: pharmica_pos::CompletedRefund,
    exch: pharmica_pos::CompletedSale,
    cancel: pharmica_pos::CompletedRefund,
}

fn day() -> Day {
    let mut rig = Rig::at_t0();
    let a = rig.sell(3);
    let b = rig.sell(2);
    let c = rig.sell(1);
    let ret = give_back(&mut rig, &a.receipt_number, 1);
    let exch = exchange(&mut rig, &b.receipt_number, 2, 5);
    let cancel = rig
        .pos()
        .cancel_sale(CASHIER_USER_ID, &c.receipt_number, "Typed the wrong pack")
        .expect("cancel");
    Day {
        rig,
        a,
        b,
        c,
        ret,
        exch,
        cancel,
    }
}

#[test]
fn test_RET_1_bills_list_includes_returns_exchanges_and_reversals() {
    let mut d = day();
    let rows: Vec<(String, String, i64, Option<String>)> = d
        .rig
        .pos()
        .bills()
        .unwrap()
        .into_iter()
        .map(|b| {
            (
                b.receipt_number,
                b.kind,
                b.total_paisa,
                b.against_receipt_number,
            )
        })
        .collect();
    assert_eq!(
        rows,
        vec![
            (
                d.cancel.receipt_number.clone(),
                "cancel".into(),
                -100,
                Some(d.c.receipt_number.clone())
            ),
            (
                d.exch.receipt_number.clone(),
                "exchange".into(),
                300,
                Some(d.b.receipt_number.clone())
            ),
            (
                d.ret.receipt_number.clone(),
                "return".into(),
                -100,
                Some(d.a.receipt_number.clone())
            ),
            (d.c.receipt_number.clone(), "sale".into(), 100, None),
            (d.b.receipt_number.clone(), "sale".into(), 200, None),
            (d.a.receipt_number.clone(), "sale".into(), 300, None),
        ]
    );
}

#[test]
fn test_RET_1_bill_detail_shows_history() {
    let mut d = day();

    let a = d.rig.pos().bill_detail(&d.a.doc_id).unwrap();
    assert_eq!(a.kind, "sale");
    let history: Vec<(String, Option<String>, i64, i64)> = a
        .history
        .iter()
        .map(|h| {
            (
                h.kind.clone(),
                h.receipt_number.clone(),
                h.units,
                h.amount_paisa,
            )
        })
        .collect();
    assert_eq!(
        history,
        vec![("return".into(), Some(d.ret.receipt_number.clone()), 1, -100)]
    );
    assert_eq!(a.history[0].doc_id.as_deref(), Some(d.ret.doc_id.as_str()));

    let b = d.rig.pos().bill_detail(&d.b.doc_id).unwrap();
    assert_eq!(
        b.history
            .iter()
            .map(|h| (h.kind.clone(), h.units, h.amount_paisa))
            .collect::<Vec<_>>(),
        vec![("exchange".to_string(), 2, -200)]
    );
    let c = d.rig.pos().bill_detail(&d.c.doc_id).unwrap();
    assert_eq!(
        c.history
            .iter()
            .map(|h| (h.kind.clone(), h.units, h.amount_paisa))
            .collect::<Vec<_>>(),
        vec![("cancel".to_string(), 1, -100)]
    );

    // The exchange: against bill B, two units back, five new.
    let x = d.rig.pos().bill_detail(&d.exch.doc_id).unwrap();
    assert_eq!(x.kind, "exchange");
    assert_eq!(
        x.against_receipt_number.as_deref(),
        Some(d.b.receipt_number.as_str())
    );
    assert_eq!(
        x.returned_lines
            .iter()
            .map(|l| (l.quantity_base_units, l.amount_paisa))
            .collect::<Vec<_>>(),
        vec![(2, -200)]
    );
    assert_eq!(
        x.lines
            .iter()
            .map(|l| (l.quantity_base_units, l.amount_paisa))
            .collect::<Vec<_>>(),
        vec![(5, 500)]
    );
    assert_eq!(x.total_paisa, 300);
    let r = d.rig.pos().bill_detail(&d.ret.doc_id).unwrap();
    assert_eq!(r.kind, "return");
    assert!(r.lines.is_empty());
    assert_eq!(r.total_paisa, -100);

    // Units another counter took back show as one entry: the server has posted this counter's
    // return and says 2 of bill A's 3 came back, so 1 was taken back elsewhere.
    d.rig.pos().sync().unwrap();
    let epoch = d.rig.pos().identity().unwrap().unwrap().install_epoch;
    let through = d.ret.device_sequence;
    d.rig.server.with(|s| {
        s.posted_through = json!([{ "device_id": DEVICE_ID, "install_epoch": epoch, "device_sequence": through }])
    });
    let line = line_of(&mut d.rig, &d.a.receipt_number);
    let a_bill = json!({
        "doc_id": d.a.doc_id,
        "device_id": DEVICE_ID,
        "receipt_number": d.a.receipt_number,
        "occurred_at": "2026-12-10T09:00:00+05:00",
        "customer_id": null,
        "total_paisa": 300,
        "udhaar_paisa": 0,
        "voided": false,
        "lines": [{
            "line_id": line,
            "product_id": PRODUCT_ID,
            "pack_units": 10,
            "quantity_base_units": 3,
            "paid_paisa": 300,
            "returned_base_units": 2
        }]
    });
    d.rig.server.with(|s| s.changes["bills"] = json!([a_bill]));
    d.rig.pos().sync().unwrap();
    let a = d.rig.pos().bill_detail(&d.a.doc_id).unwrap();
    let kinds: Vec<(String, i64)> = a
        .history
        .iter()
        .map(|h| (h.kind.clone(), h.units))
        .collect();
    assert_eq!(
        kinds,
        vec![("return".to_string(), 1), ("elsewhere".to_string(), 1)]
    );
}

#[test]
fn test_RET_1_today_sales_net_of_refunds() {
    let mut d = day();
    let today = d.rig.pos().today_sales().unwrap();
    // Sales 300 + 200 + 100, the exchange +300, refunds 100 (return) + 100 (cancel).
    assert_eq!(today.bill_count, 4, "three sales and one exchange");
    assert_eq!(today.refund_paisa, 200);
    assert_eq!(today.total_paisa, 700);
    let cash = today.tenders.iter().find(|t| t.method == "cash").unwrap();
    assert_eq!(cash.amount_paisa, 700, "cash net of refunds");
}

#[test]
fn test_SYN_3_find_own_bill_by_short_number() {
    let mut rig = Rig::at_t0();
    let first = rig.sell(1);
    let second = rig.sell(2);
    let sequence = |r: &str| r.rsplit('-').next().unwrap().parse::<i64>().unwrap();

    for typed in [
        sequence(&second.receipt_number).to_string(),
        format!("{:06}", sequence(&second.receipt_number)),
        format!(" #{} ", sequence(&second.receipt_number)),
    ] {
        let found = rig
            .pos()
            .find_bill(&typed)
            .unwrap()
            .expect("found by its short number");
        assert_eq!(found.receipt_number, second.receipt_number, "{typed}");
    }
    let found = rig
        .pos()
        .find_bill(&sequence(&first.receipt_number).to_string())
        .unwrap()
        .unwrap();
    assert_eq!(found.receipt_number, first.receipt_number);
    assert!(rig.pos().find_bill("999").unwrap().is_none());
}
