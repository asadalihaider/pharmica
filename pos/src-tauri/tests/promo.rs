//! Slice 10: promo codes on the shell (PRM-2; Q-127, Q-129, Q-150; sync-api.yaml
//! StateChanges.promo_codes and PromoCodeItem; sale.schema.json `promo_code`).
//!
//! API under test:
//! - The shell keeps `/sync/state` `promo_codes` (every code of the store, active or not; a
//!   re-sent code replaces the one kept). New: `Pos::promo_codes(&self) -> Result<Vec<PromoCode>, Error>`
//!   with `PromoCode { id: i64, code: String, percent_off: i64, cap_paisa: i64, valid_from: String,
//!   valid_to: String, active: bool }` (dates "YYYY-MM-DD"), for the screen.
//! - New: `SaleInput` gains `promo_code: Option<String>` (the code as stored, upper case; the
//!   screen upper-cases and trims what is typed). The shell applies it offline: the code must be
//!   kept, active, and the sale's business date must be from valid_from to valid_to inclusive;
//!   otherwise `Error::Invalid` and nothing is saved or printed.
//!   promo = min(cap_paisa, floor((subtotal − bill discount) × percent_off / 100)), where the
//!   bill discount is the `bill_discount` typed (Q-127). The promo is added to the bill discount
//!   and the sum is spread over the lines' `discount_paisa` exactly as Q-127 spreads a bill
//!   discount (floor per line, leftover paisa one each to the largest lines). The store's limit
//!   `max_discount_percent` checks the typed bill discount only, never the promo. The sale body
//!   carries `promo_code`; a sale without one has no `promo_code`.
//!
//! The rig runs on the fake clock at T0, so the business date is 2026-12-10.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{BillDiscount, Error, SaleInput, SaleLineInput};
use serde_json::{json, Value};
use support::*;

const BUSINESS_DATE: &str = "2026-12-10";

fn promo(id: i64, code: &str, percent: i64, cap: i64, from: &str, to: &str, active: bool) -> Value {
    json!({
        "id": id, "code": code, "percent_off": percent, "cap_paisa": cap,
        "valid_from": from, "valid_to": to, "active": active
    })
}

fn codes() -> Vec<Value> {
    vec![
        promo(1, "PILOT10", 10, 10_000, "2026-12-01", "2026-12-31", true),
        promo(2, "HALF", 50, 400, "2026-12-01", "2026-12-31", true),
        promo(3, "OFF5", 5, 1_000, "2026-12-01", "2026-12-31", false),
        promo(4, "NOV10", 10, 1_000, "2026-11-01", "2026-11-30", true),
        promo(5, "SOON", 10, 1_000, "2026-12-11", "2026-12-31", true),
        promo(6, "STARTS", 20, 1_000, "2026-12-10", "2026-12-20", true),
        promo(7, "ENDS", 30, 1_000, "2026-12-01", "2026-12-10", true),
        promo(8, "ODD", 1, 6, "2026-12-01", "2026-12-31", true),
    ]
}

/// Registered on the T0 clock, synced with one product (pack 21 of 10 at Rs 10.00: 100 paisa a
/// unit, no batches), these promo codes and the store's limit, and unlocked.
fn rig_with(max_discount_percent: i64, promo_codes: Vec<Value>) -> Rig {
    let mut rig = Rig::fresh_at(FakeClock::at(t0()));
    let mut state = catalog_changes(1_000);
    state["promo_codes"] = json!(promo_codes);
    rig.server.with(|s| {
        s.changes = state;
        s.max_discount_percent = Some(max_discount_percent);
    });
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
    rig.unlock_if_possible();
    rig
}

fn line(quantity_base_units: i64) -> SaleLineInput {
    SaleLineInput {
        pack_id: PACK_ID,
        quantity_base_units,
        batch: None,
        ..Default::default()
    }
}

/// Rs 3.00, Rs 5.00 and Rs 2.00 (subtotal Rs 10.00), the largest line in the middle.
fn three_lines() -> Vec<SaleLineInput> {
    vec![line(3), line(5), line(2)]
}

fn sale(bill_discount: Option<BillDiscount>, promo_code: Option<&str>) -> SaleInput {
    SaleInput {
        cashier_user_id: CASHIER_USER_ID,
        lines: three_lines(),
        bill_discount,
        promo_code: promo_code.map(str::to_string),
        ..SaleInput::default()
    }
}

fn last_document(rig: &mut Rig) -> Value {
    held_documents_json(rig.pos())
        .last()
        .expect("a saved document")
        .clone()
}

fn discounts(body: &Value) -> Vec<i64> {
    body["lines"]
        .as_array()
        .unwrap()
        .iter()
        .map(|l| l["discount_paisa"].as_i64().unwrap())
        .collect()
}

fn assert_refused(rig: &mut Rig, sale: &SaleInput, why: &str) {
    let held = rig.pos().held_documents().unwrap().len();
    let prints = rig.printer.printed().len();
    match rig.pos().complete_sale(sale) {
        Err(Error::Invalid(_)) => {}
        other => panic!("{why}: expected Error::Invalid, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held,
        "{why}: nothing saved"
    );
    assert_eq!(
        rig.printer.printed().len(),
        prints,
        "{why}: nothing printed"
    );
}

#[test]
fn test_PRM_2_promo_applied_after_bill_discount_capped() {
    let mut rig = rig_with(10, codes());

    // Rs 1.00 off Rs 10.00, then PILOT10: 10% of Rs 9.00 = 90 paisa. 190 spread as Q-127:
    // 190 x 300 / 1000 = 57, 190 x 500 / 1000 = 95, 190 x 200 / 1000 = 38.
    let done = rig
        .pos()
        .complete_sale(&sale(
            Some(BillDiscount::Amount { amount_paisa: 100 }),
            Some("PILOT10"),
        ))
        .expect("PILOT10 is active on 2026-12-10");
    let doc = last_document(&mut rig);
    assert_eq!(doc["business_date"], json!(BUSINESS_DATE));
    let body = &doc["body"];
    assert_eq!(body["promo_code"], json!("PILOT10"));
    assert_eq!(discounts(body), vec![57, 95, 38]);
    assert_eq!(body["total_paisa"], json!(810));
    assert_eq!(done.total_paisa, 810);
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 810 }])
    );

    // Capped: HALF would take Rs 5.00 of Rs 10.00 but takes at most Rs 4.00.
    rig.pos()
        .complete_sale(&sale(None, Some("HALF")))
        .expect("HALF");
    let body = last_document(&mut rig)["body"].clone();
    assert_eq!(discounts(&body), vec![120, 200, 80]);
    assert_eq!(body["total_paisa"], json!(600));

    // In percent, and with the leftover to the largest lines: Rs 0.03 typed as an amount, then
    // ODD (1%, at most 6 paisa): min(6, floor(997 x 1 / 100) = 9) = 6; 9 in all:
    // 2.7 -> 2, 4.5 -> 4, 1.8 -> 1, the 2 left over to Rs 5.00 then Rs 3.00.
    rig.pos()
        .complete_sale(&sale(
            Some(BillDiscount::Amount { amount_paisa: 3 }),
            Some("ODD"),
        ))
        .expect("ODD");
    let body = last_document(&mut rig)["body"].clone();
    assert_eq!(discounts(&body), vec![3, 5, 1]);
    assert_eq!(body["total_paisa"], json!(991));

    // A percent bill discount first: 10% of Rs 10.00, then PILOT10 on the Rs 9.00 left.
    rig.pos()
        .complete_sale(&sale(
            Some(BillDiscount::Percent { percent: 10 }),
            Some("PILOT10"),
        ))
        .expect("10% then PILOT10");
    let body = last_document(&mut rig)["body"].clone();
    assert_eq!(discounts(&body), vec![57, 95, 38]);
    assert_eq!(body["total_paisa"], json!(810));
}

#[test]
fn test_PRM_2_promo_not_counted_against_store_discount_limit() {
    let mut rig = rig_with(10, codes());

    // Rs 1.00 is the store's 10%; HALF adds Rs 4.00 more: 50% off in all, accepted.
    rig.pos()
        .complete_sale(&sale(
            Some(BillDiscount::Amount { amount_paisa: 100 }),
            Some("HALF"),
        ))
        .expect("the promo does not count against the limit");
    let body = last_document(&mut rig)["body"].clone();
    assert_eq!(body["total_paisa"], json!(500));

    // The typed discount is still checked on its own.
    assert_refused(
        &mut rig,
        &sale(
            Some(BillDiscount::Amount { amount_paisa: 101 }),
            Some("HALF"),
        ),
        "Rs 1.01 typed is above 10%, promo or not",
    );

    // With a limit of 0, a promo alone still applies.
    let mut zero = rig_with(0, codes());
    zero.pos()
        .complete_sale(&sale(None, Some("PILOT10")))
        .expect("a promo needs no discount limit");
    let body = last_document(&mut zero)["body"].clone();
    assert_eq!(body["total_paisa"], json!(900));
    assert_refused(
        &mut zero,
        &sale(
            Some(BillDiscount::Amount { amount_paisa: 1 }),
            Some("PILOT10"),
        ),
        "any typed discount with a limit of 0",
    );
}

#[test]
fn test_PRM_2_invalid_inactive_or_out_of_date_promo_shows_error() {
    let mut rig = rig_with(10, codes());

    // The shell keeps every code, active or not, for the screen.
    let mut kept: Vec<(String, i64, i64, String, String, bool)> = rig
        .pos()
        .promo_codes()
        .expect("promo codes")
        .into_iter()
        .map(|p| {
            (
                p.code,
                p.percent_off,
                p.cap_paisa,
                p.valid_from,
                p.valid_to,
                p.active,
            )
        })
        .collect();
    kept.sort();
    assert_eq!(kept.len(), 8);
    assert!(kept.contains(&(
        "OFF5".to_string(),
        5,
        1_000,
        "2026-12-01".to_string(),
        "2026-12-31".to_string(),
        false
    )));

    for (code, why) in [
        ("NOSUCH", "unknown"),
        ("OFF5", "inactive"),
        ("NOV10", "ended before the business date"),
        ("SOON", "starts after the business date"),
    ] {
        assert_refused(&mut rig, &sale(None, Some(code)), why);
    }

    // Both ends of the dates are included.
    rig.pos()
        .complete_sale(&sale(None, Some("STARTS")))
        .expect("valid from the business date");
    assert_eq!(last_document(&mut rig)["body"]["total_paisa"], json!(800));
    rig.pos()
        .complete_sale(&sale(None, Some("ENDS")))
        .expect("valid to the business date");
    assert_eq!(last_document(&mut rig)["body"]["total_paisa"], json!(700));

    // Retired on the server: the next pull brings it inactive, and it no longer applies.
    let mut retired = codes();
    retired[0] = promo(1, "PILOT10", 10, 10_000, "2026-12-01", "2026-12-31", false);
    rig.server
        .with(|s| s.changes["promo_codes"] = json!(retired));
    rig.pos().sync().expect("sync");
    rig.wake();
    assert_refused(&mut rig, &sale(None, Some("PILOT10")), "retired");

    // Kept in the device database: the same after a restart.
    rig.reopen();
    assert_refused(
        &mut rig,
        &sale(None, Some("OFF5")),
        "inactive, after reopen",
    );
    rig.pos()
        .complete_sale(&sale(None, Some("HALF")))
        .expect("HALF after reopen");
}

#[test]
fn test_PRM_2_promo_code_sent_on_sale_and_cleared_after_sale() {
    let mut rig = rig_with(10, codes());

    let with_promo = rig
        .pos()
        .complete_sale(&sale(None, Some("PILOT10")))
        .expect("PILOT10");
    let doc = held_document(rig.pos(), &with_promo.doc_id);
    assert_eq!(doc["body"]["promo_code"], json!("PILOT10"));

    // The next bill, with none: no promo_code and no discount carried over.
    let next = rig.pos().complete_sale(&sale(None, None)).unwrap();
    let body = held_document(rig.pos(), &next.doc_id)["body"].clone();
    assert!(body.get("promo_code").is_none(), "no promo_code: {body}");
    assert_eq!(discounts(&body), vec![0, 0, 0]);
    assert_eq!(body["total_paisa"], json!(1000));

    // The server gets the code in the signed bytes.
    rig.pos().sync().expect("sync");
    let sent: Vec<Value> = document_batch_bodies(&rig.server.requests())
        .iter()
        .flat_map(|batch| batch["documents"].as_array().cloned().unwrap_or_default())
        .map(|d| serde_json::from_slice(&decode_b64_any(d["bytes"].as_str().unwrap())).unwrap())
        .collect();
    let mine: Vec<&Value> = sent
        .iter()
        .filter(|d| d["doc_id"] == json!(with_promo.doc_id))
        .collect();
    assert_eq!(mine.len(), 1);
    assert_eq!(mine[0]["body"]["promo_code"], json!("PILOT10"));
}
