//! Slice 22a: the batch pick and expiry block at the counter (SAF-1, STK-2; Q-190, Q-199 to Q-204;
//! sync-api.yaml StateResponse.expiry_margin_days and BatchItem.confirmed_gone; sale.v2.schema.json
//! line `batch` and `batch_source`).
//!
//! API under test:
//! - `/sync/state` `expiry_margin_days` (default 90 when absent) and each batch's `confirmed_gone`
//!   (false when absent) are kept.
//! - The trusted date is the local date of the later of the PC clock and the trusted time (the
//!   last server time or checkpoint plus monotonic time since).
//! - `CatalogPack.batch_question`: the product has a synced batch, not `confirmed_gone`, whose
//!   expiry is on or before the trusted date plus the margin. `presumed_gone` is ignored (Q-190).
//! - `Pos::batches_for_pick(product_id) -> Vec<PickBatch>`: the product's batches not confirmed
//!   gone, soonest expiry first (then batch_id), each with `batch_id`, `number`, `expiry`,
//!   `printed_mrp_paisa`, `expired` (expiry before the trusted date) and `expiring` (not expired,
//!   expiry on or before the trusted date plus the margin).
//! - `SaleLineInput.batch: Option<LineBatch>`, `LineBatch` a serde `kind` tag, snake_case:
//!   `Picked { batch_id }`, `Scanned { number, expiry }`, `NotListed`.
//! - `complete_sale` refuses with `Error::BatchRequired { product_ids }` a line of a product with
//!   `batch_question` and no `batch`, and with `Error::ExpiredBatch { product_ids }` a line whose
//!   picked or scanned batch's expiry is before the trusted date; nothing is saved. A picked batch
//!   must be a synced batch of the line's product (else `Error::Invalid`).
//! - A picked batch, or a scanned one whose number and expiry match a synced batch of the
//!   product, prices the line at its own printed MRP, prorated from the largest pack (Q-061), and
//!   is sent as `batch: {batch_id}` with `batch_source` `picked` or `scanned`. An unknown scanned
//!   batch is sent as `batch: {number, expiry}`, `scanned`, priced as an unconfirmed line.
//!   `NotListed` and no batch are sent `unconfirmed` without `batch`.
//! - The receipt prints `Batch <number> Exp <MM/YYYY>` under each line with a batch.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{Error, LineBatch, SaleInput, SaleLineInput};
use serde_json::{json, Value};
use support::*;

/// A sync-api.yaml BatchItem of the test product (largest pack 10).
fn batch(
    batch_id: i64,
    expiry: &str,
    mrp: i64,
    presumed_gone: bool,
    confirmed_gone: bool,
) -> Value {
    json!({
        "batch_id": batch_id,
        "product_id": PRODUCT_ID,
        "number": format!("B{batch_id}"),
        "expiry": expiry,
        "printed_mrp_paisa": mrp,
        "presumed_gone": presumed_gone,
        "confirmed_gone": confirmed_gone,
        "recalled": false
    })
}

/// A ready counter at T0 (2026-12-10 09:00 Karachi) that has synced these batches of the test
/// product (reference MRP Rs 10 a pack of 10) and, when given, the store's margin.
fn rig_with(batches: Vec<Value>, margin: Option<i64>) -> Rig {
    let mut rig = Rig::at_t0();
    rig.server.with(|s| {
        s.changes["batches"] = json!(batches);
        s.expiry_margin_days = margin;
    });
    rig.pos().sync().expect("pull batches");
    rig
}

fn asks(rig: &mut Rig) -> bool {
    rig.pos()
        .catalog()
        .unwrap()
        .iter()
        .find(|p| p.pack_id == PACK_ID)
        .expect("the test pack")
        .batch_question
}

fn sale_with(quantity: i64, batch: Option<LineBatch>) -> SaleInput {
    SaleInput {
        lines: vec![SaleLineInput {
            pack_id: PACK_ID,
            quantity_base_units: quantity,
            batch,
            ..Default::default()
        }],
        ..Rig::sale_of(quantity)
    }
}

fn first_line(rig: &mut Rig, doc_id: &str) -> Value {
    held_document(rig.pos(), doc_id)["body"]["lines"][0].clone()
}

fn assert_refused(rig: &mut Rig, sale: &SaleInput, expired: bool, why: &str) {
    let before = rig.pos().held_documents().unwrap().len();
    match (rig.pos().complete_sale(sale), expired) {
        (Err(Error::ExpiredBatch { product_ids }), true)
        | (Err(Error::BatchRequired { product_ids }), false) => {
            assert_eq!(product_ids, vec![PRODUCT_ID], "{why}")
        }
        (other, _) => panic!("{why}: expected a refusal, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        before,
        "{why}: nothing saved"
    );
}

#[test]
fn test_SAF_1_state_applies_margin_and_confirmed_gone() {
    // Expires 2027-01-31: 52 days after T0.
    let mut rig = rig_with(vec![batch(1, "2027-01-31", 1000, false, false)], Some(30));
    assert!(!asks(&mut rig), "beyond a 30-day margin");

    rig.server.with(|s| s.expiry_margin_days = Some(90));
    rig.pos().sync().unwrap();
    assert!(asks(&mut rig), "within a 90-day margin");

    rig.server
        .with(|s| s.changes["batches"] = json!([batch(1, "2027-01-31", 1000, false, true)]));
    rig.pos().sync().unwrap();
    assert!(!asks(&mut rig), "confirmed gone: no question");
}

#[test]
fn test_SAF_1_sale_refused_without_batch_when_question_applies() {
    // No margin sent: 90 days by default.
    let mut rig = rig_with(vec![batch(1, "2026-12-31", 1000, false, false)], None);
    assert!(asks(&mut rig));
    assert_refused(
        &mut rig,
        &sale_with(5, None),
        false,
        "the question cannot be skipped",
    );
}

#[test]
fn test_SAF_1_no_question_for_confirmed_gone_or_beyond_margin() {
    let mut rig = rig_with(
        vec![
            batch(1, "2026-12-31", 1000, false, true),
            batch(2, "2028-06-30", 1000, false, false),
        ],
        Some(90),
    );
    assert!(!asks(&mut rig));
    let done = rig
        .pos()
        .complete_sale(&sale_with(5, None))
        .expect("sells as before");
    let line = first_line(&mut rig, &done.doc_id);
    assert_eq!(line["batch_source"], "unconfirmed");
    assert!(line.get("batch").is_none());
}

#[test]
fn test_SAF_1_presumed_gone_batch_still_asks() {
    let mut rig = rig_with(vec![batch(1, "2026-12-31", 1000, true, false)], Some(90));
    assert!(asks(&mut rig), "the estimate is ignored (Q-190)");
    assert_refused(
        &mut rig,
        &sale_with(5, None),
        false,
        "presumed gone still asks",
    );
}

#[test]
fn test_SAF_1_picked_expired_batch_blocked() {
    let mut rig = rig_with(
        vec![
            batch(1, "2026-12-09", 1000, false, false),
            batch(2, "2026-12-10", 1000, false, false),
        ],
        Some(90),
    );
    assert_refused(
        &mut rig,
        &sale_with(5, Some(LineBatch::Picked { batch_id: 1 })),
        true,
        "expired yesterday",
    );
    assert_refused(
        &mut rig,
        &sale_with(
            5,
            Some(LineBatch::Scanned {
                number: "ZZ".into(),
                expiry: "2026-11-30".into(),
            }),
        ),
        true,
        "a scanned batch past its printed expiry",
    );
    rig.pos()
        .complete_sale(&sale_with(5, Some(LineBatch::Picked { batch_id: 2 })))
        .expect("expires today: still sellable");
}

#[test]
fn test_SAF_1_expiry_uses_later_of_pc_clock_and_server_time() {
    let mut rig = rig_with(
        vec![
            batch(1, "2026-12-01", 1000, false, false),
            batch(2, "2026-12-31", 1000, false, false),
        ],
        Some(90),
    );
    rig.pos()
        .complete_sale(&sale_with(5, Some(LineBatch::Picked { batch_id: 2 })))
        .expect("opens the shift");

    // The PC clock is 30 days behind: by it batch 1 has not expired; by the server time it has.
    rig.clock().set_skew(-30 * 86_400);
    assert_refused(
        &mut rig,
        &sale_with(5, Some(LineBatch::Picked { batch_id: 1 })),
        true,
        "PC clock behind",
    );

    // The PC clock is 40 days ahead: batch 2 (2026-12-31) has expired by it.
    rig.clock().set_skew(40 * 86_400);
    assert_refused(
        &mut rig,
        &sale_with(5, Some(LineBatch::Picked { batch_id: 2 })),
        true,
        "PC clock ahead",
    );
}

#[test]
fn test_SAF_1_not_listed_sells_unconfirmed() {
    let mut rig = rig_with(vec![batch(1, "2026-12-31", 1200, false, false)], Some(90));
    let done = rig
        .pos()
        .complete_sale(&sale_with(5, Some(LineBatch::NotListed)))
        .expect("not in this list sells");
    let line = first_line(&mut rig, &done.doc_id);
    assert_eq!(line["batch_source"], "unconfirmed");
    assert!(line.get("batch").is_none(), "the server flags it (Q-202)");
    assert_eq!(line["pack_mrp_paisa"], 1000, "priced as before");
}

#[test]
fn test_STK_2_picked_batch_priced_at_its_mrp_and_sent() {
    let mut rig = rig_with(vec![batch(1, "2026-12-31", 1200, false, false)], Some(90));
    let done = rig
        .pos()
        .complete_sale(&sale_with(5, Some(LineBatch::Picked { batch_id: 1 })))
        .expect("picked");
    let line = first_line(&mut rig, &done.doc_id);
    assert_eq!(line["batch"], json!({ "batch_id": 1 }));
    assert_eq!(line["batch_source"], "picked");
    assert_eq!(line["pack_mrp_paisa"], 1200, "the batch's own printed MRP");
    assert_eq!(line["line_amount_paisa"], 600);

    assert!(
        matches!(
            rig.pos()
                .complete_sale(&sale_with(5, Some(LineBatch::Picked { batch_id: 999 }))),
            Err(Error::Invalid(_))
        ),
        "a batch the counter does not have for this product"
    );
}

#[test]
fn test_STK_2_scanned_batch_known_and_unknown() {
    let mut rig = rig_with(vec![batch(1, "2027-06-30", 1200, false, false)], Some(90));
    let known = rig
        .pos()
        .complete_sale(&sale_with(
            5,
            Some(LineBatch::Scanned {
                number: "B1".into(),
                expiry: "2027-06-30".into(),
            }),
        ))
        .expect("scanned known");
    let line = first_line(&mut rig, &known.doc_id);
    assert_eq!(line["batch"], json!({ "batch_id": 1 }));
    assert_eq!(line["batch_source"], "scanned");
    assert_eq!(line["pack_mrp_paisa"], 1200);

    let unknown = rig
        .pos()
        .complete_sale(&sale_with(
            5,
            Some(LineBatch::Scanned {
                number: "N77".into(),
                expiry: "2028-01-31".into(),
            }),
        ))
        .expect("scanned unknown");
    let line = first_line(&mut rig, &unknown.doc_id);
    assert_eq!(
        line["batch"],
        json!({ "number": "N77", "expiry": "2028-01-31" })
    );
    assert_eq!(line["batch_source"], "scanned");
    assert_eq!(
        line["pack_mrp_paisa"], 1000,
        "no known MRP: priced as unconfirmed"
    );
}

#[test]
fn test_SAF_1_pick_list_soonest_first_with_marks() {
    let mut rig = rig_with(
        vec![
            batch(3, "2028-06-30", 1300, false, false),
            batch(1, "2026-12-31", 1100, true, false),
            batch(2, "2026-11-30", 1000, false, false),
            batch(4, "2026-12-15", 900, false, true),
        ],
        Some(90),
    );
    let list = rig.pos().batches_for_pick(PRODUCT_ID).unwrap();
    let rows: Vec<(i64, &str, i64, bool, bool)> = list
        .iter()
        .map(|b| {
            (
                b.batch_id,
                b.expiry.as_str(),
                b.printed_mrp_paisa,
                b.expired,
                b.expiring,
            )
        })
        .collect();
    assert_eq!(
        rows,
        vec![
            (2, "2026-11-30", 1000, true, false),
            (1, "2026-12-31", 1100, false, true),
            (3, "2028-06-30", 1300, false, false),
        ],
        "confirmed gone left out; presumed gone kept"
    );
    assert_eq!(list[1].number, "B1");
}

#[test]
fn test_SAF_1_receipt_prints_batch_and_expiry() {
    let mut rig = rig_with(vec![batch(1, "2027-03-31", 1000, false, false)], Some(180));
    rig.pos()
        .complete_sale(&sale_with(5, Some(LineBatch::Picked { batch_id: 1 })))
        .expect("picked");
    let printed = rig.printer.printed();
    let text = String::from_utf8_lossy(printed.last().expect("a receipt"));
    assert!(text.contains("Batch B1 Exp 03/2027"), "printed: {text}");

    rig.pos()
        .complete_sale(&sale_with(5, Some(LineBatch::NotListed)))
        .unwrap();
    let printed = rig.printer.printed();
    let text = String::from_utf8_lossy(printed.last().unwrap());
    assert!(!text.contains("Batch"), "no batch, no batch line: {text}");
}
