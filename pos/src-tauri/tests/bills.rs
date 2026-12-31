//! Slice 9 (SYN-5, ACC-4; Q-126): the bills list with reprint, and today's sales, both from the
//! documents the shell keeps (SYN-5: every document until acknowledged, then 14 days).
//!
//! API under test (exported by the crate):
//!   `Pos::bills() -> Result<Vec<Bill>, Error>`: the sale documents held on this device, newest
//!     first by device sequence (SYN-8: bills are ordered by device sequence, never by time);
//!     pay-outs and shift closings are not bills.
//!   `Bill { doc_id, receipt_number, total_paisa, synced, .. }`: `synced` is true once the
//!     server's inbox has acknowledged the document.
//!   `Pos::reprint(doc_id: &str) -> Result<(), Error>`: prints the stored bill again (its own
//!     receipt number, business date, time, lines and total); saves no document, uses no
//!     sequence and needs no server. An unknown doc_id is an error.
//!   `Pos::today_sales() -> Result<TodaySales, Error>`: the sales made on this counter today
//!     (the counter's local date), from its own documents, acknowledged or not.
//!   `TodaySales { bill_count, total_paisa, tenders: Vec<TenderTotal> }`: tenders totalled by
//!     method (sale.schema.json tender methods); methods with nothing may be left out.
#![allow(non_snake_case)]

mod support;

use std::collections::BTreeMap;
use std::time::Duration;

use pharmica_pos::{Bill, Error, PayoutInput};
use serde_json::Value;
use support::*;

fn payout(amount_paisa: i64) -> PayoutInput {
    PayoutInput {
        cashier_user_id: CASHIER_USER_ID,
        amount_paisa,
        reason: "expense".to_string(),
        note: None,
    }
}

fn summary(bills: &[Bill]) -> Vec<(String, String, i64, bool)> {
    bills
        .iter()
        .map(|b| {
            (
                b.doc_id.clone(),
                b.receipt_number.clone(),
                b.total_paisa,
                b.synced,
            )
        })
        .collect()
}

/// Non-zero tender totals by method.
fn by_method(tenders: &[pharmica_pos::TenderTotal]) -> BTreeMap<String, i64> {
    let mut totals = BTreeMap::new();
    for t in tenders.iter().filter(|t| t.amount_paisa != 0) {
        *totals.entry(t.method.clone()).or_insert(0) += t.amount_paisa;
    }
    totals
}

#[test]
fn test_SYN_5_bills_listed_from_local_documents_newest_first() {
    let mut rig = Rig::ready();

    // Bill A is synced (acknowledged by the inbox); the rest are made offline.
    let a = rig.sell(3);
    rig.pos().sync().expect("sync bill A");
    rig.server.with(|s| s.online = false);
    rig.pos().record_payout(&payout(150)).expect("a pay-out");
    let b = rig.sell(5);
    let c = rig
        .pos()
        .complete_sale(&tendered_sale(
            2,
            vec![tender("card", 200, Some("CARD-9"))],
            None,
        ))
        .expect("bill C");
    rig.pos()
        .close_shift(CASHIER_USER_ID, 650)
        .expect("close the shift");

    let expected = vec![
        (c.doc_id.clone(), c.receipt_number.clone(), 200, false),
        (b.doc_id.clone(), b.receipt_number.clone(), 500, false),
        (a.doc_id.clone(), a.receipt_number.clone(), 300, true),
    ];
    assert_eq!(
        summary(&rig.pos().bills().expect("bills")),
        expected,
        "sales only (no pay-out or closing), newest first, with what is still waiting"
    );

    // The list comes from the saved documents, so it survives a restart.
    rig.reopen();
    assert_eq!(summary(&rig.pos().bills().unwrap()), expected);

    // Once the rest are acknowledged they show as synced.
    rig.server.with(|s| s.online = true);
    rig.pos().sync().expect("sync the rest");
    let synced: Vec<bool> = rig
        .pos()
        .bills()
        .unwrap()
        .iter()
        .map(|b| b.synced)
        .collect();
    assert_eq!(synced, vec![true, true, true]);
}

#[test]
fn test_SYN_5_reprint_prints_stored_bill_without_new_document() {
    let mut rig = Rig::at_t0();

    // Sold at 09:00 on 10 December, then acknowledged by the server.
    let sale = rig.sell(3);
    rig.pos().sync().expect("sync");
    assert_eq!(rig.printer.printed().len(), 1, "printed once at the sale");
    let held_before: Vec<(String, Vec<u8>)> = rig
        .pos()
        .held_documents()
        .unwrap()
        .into_iter()
        .map(|d| (d.doc_id, d.bytes))
        .collect();

    // Two hours later, offline, the cashier reprints it.
    rig.advance(2 * HOUR);
    rig.wake();
    rig.server.with(|s| s.online = false);
    let requests_before = rig.server.request_count();
    rig.pos().reprint(&sale.doc_id).expect("reprint");

    let prints = rig.printer.printed();
    assert_eq!(prints.len(), 2, "printed again");
    let again = &prints[1];
    for text in [
        sale.receipt_number.as_str(),
        "2026-12-10 09:00",
        "Panadol 500mg x3  Rs 3.00",
        "TOTAL  Rs 3.00",
    ] {
        assert!(
            contains(again, text.as_bytes()),
            "the reprint shows the stored bill: {text}"
        );
    }
    assert!(
        !contains(again, b"11:00"),
        "the stored bill's time, not the time of the reprint"
    );

    // No new document, no change to the stored one, no server.
    let held_after: Vec<(String, Vec<u8>)> = rig
        .pos()
        .held_documents()
        .unwrap()
        .into_iter()
        .map(|d| (d.doc_id, d.bytes))
        .collect();
    assert_eq!(held_after, held_before);
    assert_eq!(rig.server.request_count(), requests_before);
    let next = rig.sell(1);
    assert_eq!(
        next.device_sequence,
        sale.device_sequence + 1,
        "the reprint used no sequence"
    );

    // A bill this counter does not hold cannot be reprinted.
    let printed = rig.printer.printed().len();
    assert!(rig
        .pos()
        .reprint("0190a6f0-0000-7000-8000-000000000000")
        .is_err());
    assert_eq!(rig.printer.printed().len(), printed);
}

#[test]
fn test_ACC_4_today_sales_total_by_tender() {
    let mut rig = Rig::at_t0();

    // Yesterday (10 December): one cash bill, in a shift closed that day.
    rig.sell(4);
    rig.pos()
        .close_shift(CASHIER_USER_ID, 400)
        .expect("close yesterday's shift");

    // Today (11 December): cash, card, and a split of JazzCash and cash, plus a pay-out. The
    // first bill is synced, the others wait; both count.
    rig.advance(Duration::from_secs(86_400));
    rig.wake();
    rig.pos()
        .complete_sale(&tendered_sale(3, vec![tender("cash", 300, None)], None))
        .expect("cash bill");
    rig.pos().sync().expect("sync the first bill");
    rig.wake();
    rig.server.with(|s| s.online = false);
    rig.pos()
        .complete_sale(&tendered_sale(
            5,
            vec![tender("card", 500, Some("CARD-1"))],
            None,
        ))
        .expect("card bill");
    rig.pos()
        .complete_sale(&tendered_sale(
            3,
            vec![
                tender("jazzcash", 200, Some("JC-77")),
                tender("cash", 100, None),
            ],
            None,
        ))
        .expect("split bill");
    rig.pos().record_payout(&payout(150)).expect("a pay-out");

    let today = rig.pos().today_sales().expect("today's sales");
    assert_eq!(today.bill_count, 3, "today's bills only");
    assert_eq!(today.total_paisa, 1_100);
    let expected: BTreeMap<String, i64> = [("cash", 400), ("card", 500), ("jazzcash", 200)]
        .into_iter()
        .map(|(m, a)| (m.to_string(), a))
        .collect();
    assert_eq!(by_method(&today.tenders), expected);
    assert_eq!(
        by_method(&today.tenders).values().sum::<i64>(),
        today.total_paisa,
        "the tenders add up to the total"
    );

    // From the counter's own documents: the same after a restart, offline.
    rig.reopen();
    let again = rig.pos().today_sales().unwrap();
    assert_eq!(again.bill_count, 3);
    assert_eq!(again.total_paisa, 1_100);
    assert_eq!(by_method(&again.tenders), expected);

    // The tender totals come from the saved bills themselves.
    let from_documents: i64 = held_documents_json(rig.pos())
        .iter()
        .filter(|d| d["doc_type"] == "sale" && d["business_date"] == "2026-12-11")
        .map(|d: &Value| d["body"]["total_paisa"].as_i64().unwrap())
        .sum();
    assert_eq!(from_documents, today.total_paisa);
}

#[test]
fn test_SYN_5_reprint_without_a_printer_names_the_printer() {
    let mut rig = Rig::at_t0();
    let sale = rig.sell(1);
    rig.printer
        .fail_with(Some("The printer name is invalid. (0x80070709)"));

    let refused = rig.pos().reprint(&sale.doc_id).unwrap_err();

    // The screens turn "receipt printer: ..." into plain words (LOC-2).
    assert!(matches!(refused, Error::Printer(_)));
    assert!(refused.to_string().starts_with("receipt printer: "));
}
