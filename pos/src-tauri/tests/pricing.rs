//! SAF-2 line rounding (Q-059) and the pricing part of STK-2 (Q-060) on the shell
//! (sale.schema.json `pack_mrp_paisa`, `pack_price_paisa`, `line_amount_paisa`, `total_paisa`;
//! sync-api.yaml BatchItem and PackItem).
//!
//! Slice 13a (SAF-2, STK-2; Q-175, Q-176): an unconfirmed batch is priced from `shelf_mrps`, the
//! server's estimate, never from `batches` alone: the lowest of `lowest_mrp_paisa` (for the
//! largest pack, prorated, Q-061) and, while `reference_counts`, the pack's reference MRP. With no
//! item for the product, or neither figure, the pack's reference MRP. The shell reports
//! `X-Shell-Version` and `X-Shell-Capabilities: shelf-mrp` on every request.
//!
//! Slice 9 (PRM-2, SAF-2; Q-127): the bill discount, typed once for the whole bill in rupees or
//! percent and spread over the lines' `discount_paisa`, so the per-line sale contract stays.
//! `SaleInput` gains `bill_discount: Option<BillDiscount>` (None: no discount), where
//! `BillDiscount` (exported by the crate; serde `kind` tag, snake_case, like `CustomerInput`) is
//!   `Amount { amount_paisa }`   a discount in paisa, or
//!   `Percent { percent }`       a whole percent of the subtotal: floor(subtotal x percent / 100).
//! The subtotal is the sum of the lines' `line_amount_paisa` (before discount). Each line gets
//! floor(discount x line_amount_paisa / subtotal); the paisa left over go one each to the largest
//! lines (Q-127). The store's limit is `max_discount_percent` from /sync/state (whole percent,
//! default 0); a discount above it (discount x 100 > subtotal x limit) is refused on the counter
//! with `Error::Invalid` and saves nothing, until manager approvals are built (Q-007, Q-127).
//! The bill total is the sum of (line_amount_paisa - discount_paisa) plus cash rounding
//! (sale.schema.json total_paisa).
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{BillDiscount, Error, SaleInput, SaleLineInput};
use serde_json::{json, Value};
use support::*;

const OTHER_PRODUCT_ID: i64 = 12;
const OTHER_PACK_ID: i64 = 22;

/// Synced state: product 11 (pack of 10, reference MRP `reference_mrp_paisa`) with `batches`,
/// and another product 12 whose cheap batch must never price product 11. No branch pack
/// prices, so the device sells at MRP.
fn changes(reference_mrp_paisa: i64, batches: Vec<Value>) -> Value {
    let mut all = batches;
    all.push(batch(91, OTHER_PRODUCT_ID, 100, false));
    json!({
        "products": [
            { "id": PRODUCT_ID, "name": "Panadol 500mg", "linked": true, "capture_level": "none", "controlled": false },
            { "id": OTHER_PRODUCT_ID, "name": "Brufen 400mg", "linked": true, "capture_level": "none", "controlled": false }
        ],
        "packs": [
            { "id": PACK_ID, "product_id": PRODUCT_ID, "gtin": "08901234567890", "pack_units": 10, "conversion_version": 1, "reference_mrp_paisa": reference_mrp_paisa },
            { "id": OTHER_PACK_ID, "product_id": OTHER_PRODUCT_ID, "gtin": "08901234567891", "pack_units": 10, "conversion_version": 1, "reference_mrp_paisa": 500 }
        ],
        "pack_prices": [],
        "batches": all,
        "stock_snapshot": [
            { "product_id": PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": 100 },
            { "product_id": OTHER_PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": 100 }
        ],
        "shelf_mrps": [],
        "credit_limits": [],
        "deletions": []
    })
}

/// Adds product 11's `shelf_mrps` item to a state from `changes` (Q-176).
fn with_shelf(mut state: Value, lowest_mrp_paisa: Option<i64>, reference_counts: bool) -> Value {
    state["shelf_mrps"] = json!([{
        "product_id": PRODUCT_ID,
        "lowest_mrp_paisa": lowest_mrp_paisa,
        "reference_counts": reference_counts
    }]);
    state
}

fn batch(batch_id: i64, product_id: i64, printed_mrp_paisa: i64, presumed_gone: bool) -> Value {
    json!({
        "batch_id": batch_id,
        "product_id": product_id,
        "number": format!("B{batch_id}"),
        "expiry": "2099-12-31",
        "printed_mrp_paisa": printed_mrp_paisa,
        "presumed_gone": presumed_gone,
        "recalled": false
    })
}

/// Registered and synced once with `state` as the full state.
fn rig_with(state: Value) -> Rig {
    let mut rig = Rig::fresh();
    // Every state carries cashiers since slice 7 (Q-079); the shell opens locked (Q-085).
    let mut state = state;
    state["cashiers"] = default_cashiers();
    rig.server.with(|s| s.changes = state);
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
    rig.unlock_if_possible();
    rig
}

/// The body of the only saved sale document.
fn saved_body(rig: &mut Rig) -> Value {
    let held = rig.pos().held_documents().unwrap();
    assert_eq!(held.len(), 1);
    let doc: Value = serde_json::from_slice(&held[0].bytes).expect("document bytes are JSON");
    doc["body"].clone()
}

#[test]
fn test_SAF_2_line_amount_rounds_down() {
    // Pack of 10 at Rs 10.06: 3 units are exactly 301.8 paisa and 8 units 804.8 paisa.
    let mut rig = rig_with(changes(1006, vec![]));

    let sale = rig
        .pos()
        .complete_sale(&SaleInput {
            cashier_user_id: CASHIER_USER_ID,
            lines: vec![
                SaleLineInput {
                    pack_id: PACK_ID,
                    quantity_base_units: 3,
                    batch: None,
                    ..Default::default()
                },
                SaleLineInput {
                    pack_id: PACK_ID,
                    quantity_base_units: 8,
                    batch: None,
                    ..Default::default()
                },
            ],
            ..SaleInput::default()
        })
        .expect("complete the sale");

    let body = saved_body(&mut rig);
    let lines = body["lines"].as_array().unwrap();
    assert_eq!(lines.len(), 2);
    let amounts: Vec<(Value, Value, Value)> = lines
        .iter()
        .map(|l| {
            (
                l["quantity_base_units"].clone(),
                l["pack_price_paisa"].clone(),
                l["line_amount_paisa"].clone(),
            )
        })
        .collect();
    assert_eq!(
        amounts,
        vec![
            (json!(3), json!(1006), json!(301)),
            (json!(8), json!(1006), json!(804)),
        ],
        "intdiv(quantity_base_units x pack_price_paisa, pack_units): never above the exact amount"
    );
    for l in lines {
        let exact =
            l["quantity_base_units"].as_i64().unwrap() * l["pack_price_paisa"].as_i64().unwrap();
        let units = l["pack_units"].as_i64().unwrap();
        assert_eq!(l["line_amount_paisa"].as_i64().unwrap(), exact / units);
    }

    // The bill total is the sum of the rounded-down lines, with no cash rounding here.
    assert_eq!(body["cash_rounding_paisa"], json!(0));
    assert_eq!(body["total_paisa"], json!(1105));
    assert_eq!(sale.total_paisa, 1105);
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 1105 }])
    );
}

#[test]
fn test_STK_2_unconfirmed_batch_priced_at_lowest_mrp_on_hand() {
    // Batches of product 11 with different printed MRPs; the cheapest (Rs 9) is presumed gone,
    // so the lowest MRP that may be on hand is Rs 11, below the pack's reference MRP of Rs 13.
    // From slice 13a the server's shelf_mrps carries that figure (Q-176).
    let mut rig = rig_with(with_shelf(
        changes(
            1300,
            vec![
                batch(81, PRODUCT_ID, 1200, false),
                batch(82, PRODUCT_ID, 900, true),
                batch(83, PRODUCT_ID, 1100, false),
                batch(84, PRODUCT_ID, 1250, false),
            ],
        ),
        Some(1100),
        false,
    ));

    let sale = rig.sell(3);

    let body = saved_body(&mut rig);
    let line = &body["lines"][0];
    assert_eq!(line["batch_source"], json!("unconfirmed"));
    assert!(
        line.get("batch").is_none(),
        "no batch is sent for an unconfirmed batch"
    );
    assert_eq!(
        line["pack_mrp_paisa"],
        json!(1100),
        "lowest printed MRP among the product's batches not presumed gone"
    );
    assert_eq!(
        line["pack_price_paisa"],
        json!(1100),
        "no branch price: sold at MRP"
    );
    assert_eq!(line["line_amount_paisa"], json!(330));
    assert_eq!(body["total_paisa"], json!(330));
    assert_eq!(sale.total_paisa, 330);
}

#[test]
fn test_STK_2_falls_back_to_reference_mrp() {
    // Product 11 has no synced batch (only product 12 does, at a lower MRP).
    let mut rig = rig_with(changes(1300, vec![]));

    let sale = rig.sell(3);

    let body = saved_body(&mut rig);
    let line = &body["lines"][0];
    assert_eq!(line["batch_source"], json!("unconfirmed"));
    assert_eq!(
        line["pack_mrp_paisa"],
        json!(1300),
        "the pack's reference MRP"
    );
    assert_eq!(line["pack_price_paisa"], json!(1300));
    assert_eq!(line["line_amount_paisa"], json!(390));
    assert_eq!(body["total_paisa"], json!(390));
    assert_eq!(sale.total_paisa, 390);
}

#[test]
fn test_STK_2_batch_mrp_prorated_from_largest_pack() {
    // Q-061: a batch's printed MRP is for the product's largest current pack. Product 11 has a
    // strip of 10 (pack 21) and a box of 100 (pack 23). The lowest printed MRP among its batches
    // not presumed gone is Rs 123.45 (a cheaper batch is presumed gone).
    const BOX_PACK_ID: i64 = 23;
    let mut state = with_shelf(
        changes(
            1300,
            vec![
                batch(81, PRODUCT_ID, 12500, false),
                batch(82, PRODUCT_ID, 11000, true),
                batch(83, PRODUCT_ID, 12345, false),
            ],
        ),
        Some(12345),
        false,
    );
    state["packs"].as_array_mut().unwrap().push(json!({
        "id": BOX_PACK_ID, "product_id": PRODUCT_ID, "gtin": "08901234567892",
        "pack_units": 100, "conversion_version": 1, "reference_mrp_paisa": 13000
    }));
    let mut rig = rig_with(state);

    let sale = rig
        .pos()
        .complete_sale(&SaleInput {
            cashier_user_id: CASHIER_USER_ID,
            lines: vec![
                SaleLineInput {
                    pack_id: PACK_ID,
                    quantity_base_units: 3,
                    batch: None,
                    ..Default::default()
                },
                SaleLineInput {
                    pack_id: BOX_PACK_ID,
                    quantity_base_units: 30,
                    batch: None,
                    ..Default::default()
                },
            ],
            ..SaleInput::default()
        })
        .expect("complete the sale");

    let body = saved_body(&mut rig);
    let lines = body["lines"].as_array().unwrap();
    assert_eq!(lines.len(), 2);

    let strip = lines
        .iter()
        .find(|l| l["item"]["pack_id"] == json!(PACK_ID))
        .expect("strip line");
    assert_eq!(strip["batch_source"], json!("unconfirmed"));
    assert_eq!(strip["pack_units"], json!(10));
    assert_eq!(
        strip["pack_mrp_paisa"],
        json!(1234),
        "intdiv(12345 x 10, 100), rounded down: the batch MRP prorated from the largest pack"
    );
    assert_eq!(
        strip["pack_price_paisa"],
        json!(1234),
        "no branch price: sold at MRP"
    );
    // Q-059: intdiv(3 x 1234, 10) = 370 (exactly 370.2).
    assert_eq!(strip["line_amount_paisa"], json!(370));

    let boxed = lines
        .iter()
        .find(|l| l["item"]["pack_id"] == json!(BOX_PACK_ID))
        .expect("box line");
    assert_eq!(boxed["batch_source"], json!("unconfirmed"));
    assert_eq!(boxed["pack_units"], json!(100));
    assert_eq!(
        boxed["pack_mrp_paisa"],
        json!(12345),
        "the largest pack carries the batch's printed MRP unchanged"
    );
    assert_eq!(boxed["pack_price_paisa"], json!(12345));
    // Q-059: intdiv(30 x 12345, 100) = 3703 (exactly 3703.5).
    assert_eq!(boxed["line_amount_paisa"], json!(3703));

    assert_eq!(body["total_paisa"], json!(4073));
    assert_eq!(sale.total_paisa, 4073);
}

// ---------------------------------------------------------------- slice 9: bill discount (Q-127)

/// Product 13 with three packs: a tablet (1), a strip of 10 and a box of 100, each with its own
/// reference MRP and no batch, so each pack sells at its own reference MRP.
const MULTI_PRODUCT_ID: i64 = 13;
const TABLET_PACK_ID: i64 = 31;
const STRIP_PACK_ID: i64 = 32;
const BOX_PACK_ID: i64 = 33;

/// Synced state for the discount tests: product 11 (pack 21 of 10 at Rs 10.00: 100 paisa a
/// unit), product 12 (pack 22 of 10 at Rs 5.00: 50 paisa a unit) and product 13 with three
/// packs, no batches and no branch prices.
fn discount_changes() -> Value {
    let mut state = changes(1000, vec![]);
    // No batches at all: every pack sells at its own reference MRP.
    state["batches"] = json!([]);
    state["products"].as_array_mut().unwrap().push(json!(
        { "id": MULTI_PRODUCT_ID, "name": "Disprin 300mg", "linked": true, "capture_level": "none", "controlled": false }
    ));
    for (id, units, mrp, gtin) in [
        (TABLET_PACK_ID, 1, 30, "08901234567901"),
        (STRIP_PACK_ID, 10, 250, "08901234567902"),
        (BOX_PACK_ID, 100, 2400, "08901234567903"),
    ] {
        state["packs"].as_array_mut().unwrap().push(json!({
            "id": id, "product_id": MULTI_PRODUCT_ID, "gtin": gtin, "pack_units": units,
            "conversion_version": 1, "reference_mrp_paisa": mrp
        }));
    }
    state["stock_snapshot"].as_array_mut().unwrap().push(json!(
        { "product_id": MULTI_PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": 1000 }
    ));
    state
}

/// Registered, synced once with the store's limit `max_discount_percent` and unlocked.
fn rig_with_limit(max_discount_percent: i64) -> Rig {
    let mut rig = Rig::fresh();
    let mut state = discount_changes();
    state["cashiers"] = default_cashiers();
    rig.server.with(|s| {
        s.changes = state;
        s.max_discount_percent = Some(max_discount_percent);
    });
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
    rig.unlock_if_possible();
    rig
}

fn line(pack_id: i64, quantity_base_units: i64) -> SaleLineInput {
    SaleLineInput {
        pack_id,
        quantity_base_units,
        batch: None,
        ..Default::default()
    }
}

/// A sale of these lines with this bill discount, paid in cash (no tenders entered).
fn discounted(lines: Vec<SaleLineInput>, bill_discount: Option<BillDiscount>) -> SaleInput {
    SaleInput {
        cashier_user_id: CASHIER_USER_ID,
        lines,
        bill_discount,
        ..SaleInput::default()
    }
}

/// Three lines of pack 21 at 100 paisa a unit: Rs 3.00, Rs 5.00 and Rs 2.00 (subtotal Rs 10.00),
/// with the largest line in the middle.
fn three_lines() -> Vec<SaleLineInput> {
    vec![line(PACK_ID, 3), line(PACK_ID, 5), line(PACK_ID, 2)]
}

/// The newest saved document's body.
fn last_body(rig: &mut Rig) -> Value {
    let docs = held_documents_json(rig.pos());
    docs.last().expect("a saved document")["body"].clone()
}

/// (line_amount_paisa, discount_paisa) of each line, in bill order.
fn amounts_and_discounts(body: &Value) -> Vec<(i64, i64)> {
    body["lines"]
        .as_array()
        .unwrap()
        .iter()
        .map(|l| {
            (
                l["line_amount_paisa"].as_i64().unwrap(),
                l["discount_paisa"].as_i64().unwrap(),
            )
        })
        .collect()
}

/// sale.schema.json total_paisa: the lines less their discounts, plus cash rounding, and the
/// tenders cover exactly that.
fn assert_total_consistent(body: &Value) {
    let lines: i64 = amounts_and_discounts(body)
        .iter()
        .map(|(amount, discount)| amount - discount)
        .sum();
    let total = body["total_paisa"].as_i64().unwrap();
    assert_eq!(
        total,
        lines + body["cash_rounding_paisa"].as_i64().unwrap(),
        "total_paisa is the lines less their discounts plus cash rounding"
    );
    let tendered: i64 = body["tenders"]
        .as_array()
        .unwrap()
        .iter()
        .map(|t| t["amount_paisa"].as_i64().unwrap())
        .sum();
    assert_eq!(tendered, total, "the tenders cover the discounted total");
}

/// The sale is refused with `Error::Invalid`, and a refusal saves nothing.
fn assert_discount_refused(rig: &mut Rig, sale: &SaleInput, why: &str) {
    let held_before = rig.pos().held_documents().unwrap().len();
    let printed_before = rig.printer.printed().len();
    match rig.pos().complete_sale(sale) {
        Err(Error::Invalid(_)) => {}
        other => panic!("{why}: expected Error::Invalid, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held_before,
        "{why}: nothing saved"
    );
    assert_eq!(
        rig.printer.printed().len(),
        printed_before,
        "{why}: nothing printed"
    );
}

#[test]
fn test_PRM_2_bill_discount_spread_in_proportion_leftover_to_largest_lines() {
    let mut rig = rig_with_limit(10);

    // Rs 0.09 off a Rs 10.00 bill of Rs 3.00, Rs 5.00 and Rs 2.00:
    // 9 x 300 / 1000 = 2.7 -> 2, 9 x 500 / 1000 = 4.5 -> 4, 9 x 200 / 1000 = 1.8 -> 1; 7 spread,
    // the 2 paisa left over go one each to the two largest lines (Rs 5.00, then Rs 3.00), not to
    // the largest remainders (which would favour Rs 2.00).
    let sale = rig
        .pos()
        .complete_sale(&discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 9 }),
        ))
        .expect("a discount within the store's limit is accepted");

    let body = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&body),
        vec![(300, 3), (500, 5), (200, 1)],
        "line amounts stay before discount; the discount is spread over discount_paisa"
    );
    assert_eq!(body["total_paisa"], json!(991));
    assert_eq!(sale.total_paisa, 991);
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 991 }])
    );
    assert_total_consistent(&body);

    // A discount that divides exactly leaves nothing over.
    rig.pos()
        .complete_sale(&discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 100 }),
        ))
        .expect("Rs 1.00 off Rs 10.00 is 10%, the limit itself");
    let body = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&body),
        vec![(300, 30), (500, 50), (200, 20)]
    );
    assert_eq!(body["total_paisa"], json!(900));
    assert_total_consistent(&body);

    // No discount: every line's discount_paisa is 0, as before.
    rig.pos()
        .complete_sale(&discounted(three_lines(), None))
        .expect("no discount");
    let body = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&body),
        vec![(300, 0), (500, 0), (200, 0)]
    );
    assert_eq!(body["total_paisa"], json!(1000));
}

#[test]
fn test_PRM_2_bill_discount_in_percent_spread_the_same_way() {
    let mut rig = rig_with_limit(5);

    // Rs 4.50 (9 units of pack 22 at 50 paisa), Rs 7.00 (7 units of pack 21) and Rs 8.50
    // (17 units of pack 22): subtotal Rs 20.00. 3% of it is 60 paisa:
    // 60 x 450 / 2000 = 13.5 -> 13, 60 x 700 / 2000 = 21, 60 x 850 / 2000 = 25.5 -> 25; 59 spread,
    // the 1 paisa left over goes to the largest line (Rs 8.50).
    rig.pos()
        .complete_sale(&discounted(
            vec![
                line(OTHER_PACK_ID, 9),
                line(PACK_ID, 7),
                line(OTHER_PACK_ID, 17),
            ],
            Some(BillDiscount::Percent { percent: 3 }),
        ))
        .expect("3% is within the store's 5%");

    let body = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&body),
        vec![(450, 13), (700, 21), (850, 26)]
    );
    assert_eq!(body["total_paisa"], json!(1940));
    assert_total_consistent(&body);

    // The same bill with the same discount typed in rupees is spread identically.
    rig.pos()
        .complete_sale(&discounted(
            vec![
                line(OTHER_PACK_ID, 9),
                line(PACK_ID, 7),
                line(OTHER_PACK_ID, 17),
            ],
            Some(BillDiscount::Amount { amount_paisa: 60 }),
        ))
        .expect("Rs 0.60 off Rs 20.00");
    let in_rupees = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&in_rupees),
        amounts_and_discounts(&body)
    );
    assert_eq!(in_rupees["total_paisa"], body["total_paisa"]);
}

#[test]
fn test_PRM_2_bill_discount_above_store_limit_refused() {
    let mut rig = rig_with_limit(10);

    // The limit is 10% of Rs 10.00: Rs 1.00. One paisa more is above it.
    assert_discount_refused(
        &mut rig,
        &discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 101 }),
        ),
        "Rs 1.01 off Rs 10.00 is above 10%",
    );
    assert_discount_refused(
        &mut rig,
        &discounted(three_lines(), Some(BillDiscount::Percent { percent: 11 })),
        "11% is above 10%",
    );
    assert_discount_refused(
        &mut rig,
        &discounted(three_lines(), Some(BillDiscount::Percent { percent: 100 })),
        "100% is above 10%",
    );

    // At the limit itself: accepted, and the device sequence was not used by the refusals.
    let sale = rig
        .pos()
        .complete_sale(&discounted(
            three_lines(),
            Some(BillDiscount::Percent { percent: 10 }),
        ))
        .expect("10% is the limit itself");
    assert_eq!(sale.device_sequence, 1, "refusals used no sequence");
    assert_eq!(sale.total_paisa, 900);

    // A later sync lowering the limit applies to the next bill (sync-api.yaml getState).
    rig.server.with(|s| s.max_discount_percent = Some(5));
    rig.pos().sync().expect("sync the new limit");
    rig.wake();
    assert_discount_refused(
        &mut rig,
        &discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 100 }),
        ),
        "Rs 1.00 off Rs 10.00 is above the new 5%",
    );
    rig.pos()
        .complete_sale(&discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 50 }),
        ))
        .expect("Rs 0.50 off Rs 10.00 is the new limit itself");
}

#[test]
fn test_PRM_2_any_bill_discount_refused_when_limit_is_zero() {
    let mut rig = rig_with_limit(0);

    assert_discount_refused(
        &mut rig,
        &discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 1 }),
        ),
        "one paisa off with a limit of 0",
    );
    assert_discount_refused(
        &mut rig,
        &discounted(three_lines(), Some(BillDiscount::Percent { percent: 1 })),
        "1% off with a limit of 0",
    );

    // A bill with no discount still sells.
    let sale = rig
        .pos()
        .complete_sale(&discounted(three_lines(), None))
        .expect("no discount needs no limit");
    assert_eq!(sale.total_paisa, 1000);
    let body = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&body),
        vec![(300, 0), (500, 0), (200, 0)]
    );
}

#[test]
fn test_SAF_2_line_discount_never_exceeds_line_amount() {
    let mut rig = rig_with_limit(100);

    // Rs 9.99 off Rs 10.00: 2997 / 10 -> 299, 4995 / 10 -> 499, 1998 / 10 -> 199; the 2 paisa
    // left over go to the largest lines (Rs 5.00, then Rs 3.00), each still at most its amount.
    rig.pos()
        .complete_sale(&discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 999 }),
        ))
        .expect("within a 100% limit");
    let body = last_body(&mut rig);
    assert_eq!(
        amounts_and_discounts(&body),
        vec![(300, 300), (500, 500), (200, 199)]
    );
    assert_eq!(body["total_paisa"], json!(1));
    assert_total_consistent(&body);

    // The whole bill off, in rupees or percent: each line's discount is exactly its amount.
    for discount in [
        BillDiscount::Amount { amount_paisa: 1000 },
        BillDiscount::Percent { percent: 100 },
    ] {
        rig.pos()
            .complete_sale(&discounted(three_lines(), Some(discount.clone())))
            .unwrap_or_else(|e| panic!("{discount:?}: the whole bill within a 100% limit: {e}"));
        let body = last_body(&mut rig);
        assert_eq!(
            amounts_and_discounts(&body),
            vec![(300, 300), (500, 500), (200, 200)],
            "{discount:?}"
        );
        assert_eq!(body["total_paisa"], json!(0), "{discount:?}");
    }

    // More than the bill: refused, or held to the bill; never a line discount above its amount
    // or a negative total.
    let held_before = rig.pos().held_documents().unwrap().len();
    if rig
        .pos()
        .complete_sale(&discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: 1001 }),
        ))
        .is_ok()
    {
        let body = last_body(&mut rig);
        for (amount, discount) in amounts_and_discounts(&body) {
            assert!(
                (0..=amount).contains(&discount),
                "discount {discount} on a line of {amount}"
            );
        }
        assert!(body["total_paisa"].as_i64().unwrap() >= 0);
        assert_total_consistent(&body);
    } else {
        assert_eq!(rig.pos().held_documents().unwrap().len(), held_before);
    }

    // A negative discount is never accepted.
    assert_discount_refused(
        &mut rig,
        &discounted(
            three_lines(),
            Some(BillDiscount::Amount { amount_paisa: -1 }),
        ),
        "a negative discount",
    );
}

#[test]
fn test_SAF_2_whole_packs_sold_as_base_units_priced_from_chosen_pack() {
    let mut rig = rig_with_limit(0);

    // The sale screen sells whole packs of the pack the cashier chose; the shell gets base units
    // and the chosen pack. Each pack has its own MRP (a box of 100 is cheaper per tablet).
    let packs: Vec<(i64, i64, i64)> = rig
        .pos()
        .catalog()
        .unwrap()
        .into_iter()
        .filter(|p| p.product_id == MULTI_PRODUCT_ID)
        .map(|p| (p.pack_id, p.pack_units, p.pack_price_paisa))
        .collect();
    assert_eq!(
        packs,
        vec![
            (TABLET_PACK_ID, 1, 30),
            (STRIP_PACK_ID, 10, 250),
            (BOX_PACK_ID, 100, 2400)
        ],
        "every pack of the product is offered with its own price"
    );
    let stock_before = rig.pos().stock(MULTI_PRODUCT_ID).unwrap();

    // 3 strips (30 tablets), 1 box (100 tablets) and 7 single tablets.
    let sale = rig
        .pos()
        .complete_sale(&discounted(
            vec![
                line(STRIP_PACK_ID, 3 * 10),
                line(BOX_PACK_ID, 100),
                line(TABLET_PACK_ID, 7),
            ],
            None,
        ))
        .expect("complete the sale");

    let body = last_body(&mut rig);
    let sold: Vec<(Value, Value, Value, Value)> = body["lines"]
        .as_array()
        .unwrap()
        .iter()
        .map(|l| {
            (
                l["item"]["pack_id"].clone(),
                l["quantity_base_units"].clone(),
                l["pack_units"].clone(),
                l["line_amount_paisa"].clone(),
            )
        })
        .collect();
    assert_eq!(
        sold,
        vec![
            (json!(STRIP_PACK_ID), json!(30), json!(10), json!(750)),
            (json!(BOX_PACK_ID), json!(100), json!(100), json!(2400)),
            (json!(TABLET_PACK_ID), json!(7), json!(1), json!(210)),
        ],
        "quantity in base units, priced intdiv(quantity x pack price, pack_units) from the chosen pack"
    );
    for l in body["lines"].as_array().unwrap() {
        assert_eq!(
            l["item"]["product_id"],
            json!(MULTI_PRODUCT_ID),
            "one product"
        );
    }
    assert_eq!(body["total_paisa"], json!(3360));
    assert_eq!(sale.total_paisa, 3360);
    assert_eq!(
        rig.pos().stock(MULTI_PRODUCT_ID).unwrap(),
        stock_before - 137,
        "stock moves in base units whichever pack was sold"
    );
}

/// The line's pack MRP when 3 units of product 11's strip are sold with `state`.
fn strip_mrp(state: Value) -> Value {
    let mut rig = rig_with(state);
    rig.sell(3);
    saved_body(&mut rig)["lines"][0]["pack_mrp_paisa"].clone()
}

#[test]
fn test_SAF_2_unconfirmed_batch_priced_at_shelf_mrp() {
    // A cheaper batch the server has not presumed gone does not price the line by itself: the
    // server's estimate says what may be on the shelf (Q-176).
    let state = with_shelf(
        changes(1300, vec![batch(81, PRODUCT_ID, 900, false)]),
        Some(1100),
        false,
    );
    assert_eq!(strip_mrp(state), json!(1100));
}

#[test]
fn test_SAF_2_reference_mrp_in_price_when_it_counts() {
    // Old stock without a batch may still be on the shelf: the reference MRP takes part (Q-175).
    let cheaper_reference = with_shelf(changes(1000, vec![]), Some(1100), true);
    assert_eq!(strip_mrp(cheaper_reference), json!(1000));

    let dearer_reference = with_shelf(changes(1300, vec![]), Some(1100), true);
    assert_eq!(strip_mrp(dearer_reference), json!(1100));

    let only_reference = with_shelf(changes(1300, vec![]), None, true);
    assert_eq!(strip_mrp(only_reference), json!(1300));

    let nothing_reached = with_shelf(changes(1300, vec![]), None, false);
    assert_eq!(
        strip_mrp(nothing_reached),
        json!(1300),
        "neither figure: the reference MRP"
    );
}

#[test]
fn test_SAF_2_no_shelf_row_prices_at_reference_mrp() {
    // Batches arrived without a shelf_mrps item: the safe default keeps the reference MRP (Q-176).
    let state = changes(
        1300,
        vec![
            batch(81, PRODUCT_ID, 900, false),
            batch(82, PRODUCT_ID, 1500, false),
        ],
    );
    assert_eq!(strip_mrp(state), json!(1300));
}

#[test]
fn test_SAF_2_state_request_reports_shelf_mrp_capability() {
    let mut rig = rig_with(changes(1300, vec![]));
    rig.pos().sync().expect("sync");

    let requests = state_requests(&rig.server.requests());
    assert!(!requests.is_empty());
    for request in requests {
        let header = |name: &str| {
            request
                .headers
                .iter()
                .find(|(k, _)| k.eq_ignore_ascii_case(name))
                .map(|(_, v)| v.clone())
        };
        assert_eq!(header("X-Shell-Capabilities").as_deref(), Some("shelf-mrp"));
        assert_eq!(
            header("X-Shell-Version").as_deref(),
            Some(env!("CARGO_PKG_VERSION"))
        );
    }
}
