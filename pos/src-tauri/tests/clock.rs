//! SYN-8 (Q-071, Q-081): dates and clocks. At shift open the PC clock looks wrong if it is earlier
//! than the last server time, or more than 10 minutes from the last server time plus the
//! monotonic time since (no restart in between), or more than 14 days after the last server time
//! (after a restart). The cashier then confirms today's date, which becomes the shift's business
//! date and the date on its receipts. A wrong clock never blocks selling. Closings are sent as
//! `shift_close` schema_version 2 with `closed_at` and `clock_confirmation`.
//!
//! The test-facing API is described at the top of `support/mod.rs` (slice 7).
#![allow(non_snake_case)]

mod support;

use std::time::Duration;

use pharmica_pos::{Error, PayoutInput};
use serde_json::{json, Value};
use support::*;

/// Asserts the clock looks wrong and `open_shift` asks for a confirmation, opening nothing.
fn assert_needs_confirmation(rig: &mut Rig, why: &str) {
    let check = rig.pos().check_clock().unwrap();
    assert!(check.looks_wrong, "{why}: {check:?}");
    let opened = rig.pos().open_shift(1_000);
    assert!(
        matches!(opened, Err(Error::ClockConfirmationNeeded { .. })),
        "{why}: {opened:?}"
    );
    assert_eq!(rig.pos().current_shift().unwrap(), None, "{why}");
}

fn assert_looks_right(rig: &mut Rig, why: &str) {
    let check = rig.pos().check_clock().unwrap();
    assert!(!check.looks_wrong, "{why}: {check:?}");
}

#[test]
fn test_SYN_8_clock_before_last_server_time_needs_confirmation() {
    let mut rig = Rig::at_t0();
    rig.wake();
    assert_looks_right(&mut rig, "the clock agrees with the server");

    // The PC clock is an hour behind the last server time.
    rig.clock().set_skew(-3600);
    assert_needs_confirmation(&mut rig, "behind the last server time");
    let check = rig.pos().check_clock().unwrap();
    assert!(
        check.device_time.starts_with("2026-12-10T08:00"),
        "{}",
        check.device_time
    );
    assert_eq!(check.device_date, "2026-12-10");

    // Also after a restart.
    rig.restart();
    rig.wake();
    assert_needs_confirmation(&mut rig, "behind the last server time after a restart");

    let shift = rig
        .pos()
        .open_shift_confirmed(1_000, "2026-12-10")
        .expect("opens once the date is confirmed");
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift));
}

#[test]
fn test_SYN_8_clock_far_off_needs_confirmation() {
    let mut rig = Rig::at_t0();
    rig.advance(HOUR);
    rig.wake();
    assert_looks_right(
        &mut rig,
        "an hour later, the clock moved with the monotonic clock",
    );

    rig.clock().set_skew(11 * 60);
    assert_needs_confirmation(&mut rig, "11 minutes fast");
    rig.clock().set_skew(9 * 60);
    assert_looks_right(&mut rig, "9 minutes fast");
    rig.clock().set_skew(-11 * 60);
    assert_needs_confirmation(
        &mut rig,
        "11 minutes slow, though after the last server time",
    );
    rig.clock().set_skew(-9 * 60);
    assert_looks_right(&mut rig, "9 minutes slow");

    // After a restart there is no monotonic reference: only more than 14 days after the last
    // server time looks wrong.
    rig.clock().set_skew(0);
    rig.restart();
    rig.advance(12 * DAY);
    rig.wake();
    assert_looks_right(
        &mut rig,
        "12 days after the last server time, after a restart",
    );
    rig.clock().set_skew(3 * 86_400);
    assert_needs_confirmation(
        &mut rig,
        "15 days after the last server time, after a restart",
    );
}

#[test]
fn test_SYN_8_confirmed_date_is_business_date() {
    let mut rig = Rig::at_t0();
    rig.wake();
    // The PC thinks it is 8 December; it is 10 December.
    rig.clock().set_skew(-2 * 86_400);
    let check = rig.pos().check_clock().unwrap();
    assert!(check.looks_wrong);
    assert_eq!(check.device_date, "2026-12-08");

    let shift = rig.pos().open_shift_confirmed(5_000, "2026-12-10").unwrap();
    let sale = rig.sell(2);
    let payout = rig
        .pos()
        .record_payout(&PayoutInput {
            cashier_user_id: CASHIER_USER_ID,
            amount_paisa: 100,
            reason: "expense".to_string(),
            note: None,
        })
        .unwrap();

    for doc_id in [&sale.doc_id, &payout.doc_id] {
        let doc = held_document(rig.pos(), doc_id);
        assert_eq!(doc["business_date"], json!("2026-12-10"));
        assert_eq!(doc["shift_id"], json!(shift.shift_id));
    }

    // The receipt carries the confirmed date, not the PC's.
    let receipt = &rig.printer.printed()[0];
    assert!(
        contains(receipt, b"2026-12-10"),
        "{}",
        String::from_utf8_lossy(receipt)
    );
    assert!(
        !contains(receipt, b"2026-12-08"),
        "{}",
        String::from_utf8_lossy(receipt)
    );

    // The closing records the confirmation (shift_close.v2.schema.json).
    let closing = rig.pos().close_shift(CASHIER_USER_ID, 5_100).unwrap();
    let doc = held_document(rig.pos(), &closing.doc_id);
    assert_eq!(doc["business_date"], json!("2026-12-10"));
    let confirmation = &doc["body"]["clock_confirmation"];
    assert_eq!(confirmation["confirmed_date"], json!("2026-12-10"));
    let device_time = confirmation["device_time"].as_str().expect("device_time");
    assert!(device_time.starts_with("2026-12-08T09:00"), "{device_time}");
    let mut keys: Vec<&str> = confirmation
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    keys.sort();
    assert_eq!(keys, vec!["confirmed_date", "device_time"]);
}

#[test]
fn test_SYN_8_wrong_clock_never_blocks_sale() {
    let mut rig = Rig::at_t0();
    rig.wake();
    rig.clock().set_skew(-3 * 86_400);
    assert!(rig.pos().check_clock().unwrap().looks_wrong);

    // No shift open: the sale opens one and completes without any confirmation.
    let sale = rig
        .pos()
        .complete_sale(&Rig::sale_of(2))
        .expect("a wrong clock never blocks a sale");
    assert!(sale.printed);
    rig.pos()
        .record_payout(&PayoutInput {
            cashier_user_id: CASHIER_USER_ID,
            amount_paisa: 50,
            reason: "other".to_string(),
            note: None,
        })
        .expect("nor a pay-out");
    assert!(rig.pos().current_shift().unwrap().is_some());

    // The clock jumps far ahead in the middle of the shift: still selling, in device sequence.
    rig.clock().set_skew(40 * 86_400);
    let next = rig.sell(1);
    assert_eq!(next.device_sequence, sale.device_sequence + 2);
    assert_eq!(rig.printer.printed().len(), 2);
}

#[test]
fn test_SYN_8_shift_close_sent_as_v2() {
    let mut rig = Rig::at_t0();
    rig.wake();
    let shift = rig.pos().open_shift(2_000).expect("the clock looks right");

    // The shift runs past midnight: its bills keep its business date (Q-071).
    rig.advance(16 * HOUR); // 01:00 on 11 December in Karachi
    rig.wake();
    let late_sale = rig.sell(1);
    assert_eq!(
        held_document(rig.pos(), &late_sale.doc_id)["business_date"],
        json!("2026-12-10")
    );
    rig.advance(Duration::from_secs(30 * 60));
    rig.wake();
    let closing = rig.pos().close_shift(CASHIER_USER_ID, 2_100).unwrap();

    let doc = held_document(rig.pos(), &closing.doc_id);
    assert_eq!(doc["doc_type"], json!("shift_close"));
    // Version 4 since slice 12 (Q-162); closed_at and clock_confirmation as in version 2.
    assert_eq!(doc["schema_version"], json!(4));
    assert_eq!(doc["business_date"], json!("2026-12-10"));
    assert_eq!(doc["shift_id"], json!(shift.shift_id));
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
    assert_eq!(body["closed_at"], json!("2026-12-11T01:30:00+05:00"));
    assert_eq!(body["clock_confirmation"], Value::Null);
    assert_eq!(body["opened_at"], json!("2026-12-10T09:00:00+05:00"));

    // Sent with schema_version 4 in clear text; sales at 2 since slice 21 (Q-198).
    rig.pos().sync().unwrap();
    let mut versions = std::collections::BTreeMap::new();
    for batch in document_batch_bodies(&rig.server.requests()) {
        for item in batch["documents"].as_array().unwrap() {
            versions.insert(
                item["doc_id"].as_str().unwrap().to_string(),
                item["schema_version"].clone(),
            );
        }
    }
    assert_eq!(versions[&closing.doc_id], json!(4));
    assert_eq!(versions[&late_sale.doc_id], json!(2));
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .all(|d| d.acknowledged));
}
