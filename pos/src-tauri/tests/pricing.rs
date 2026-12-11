//! SAF-2 line rounding (Q-059) and the pricing part of STK-2 (Q-060) on the shell
//! (sale.schema.json `pack_mrp_paisa`, `pack_price_paisa`, `line_amount_paisa`, `total_paisa`;
//! sync-api.yaml BatchItem and PackItem).
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{SaleInput, SaleLineInput};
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
        "credit_limits": [],
        "deletions": []
    })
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
    rig.server.with(|s| s.changes = state);
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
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
                },
                SaleLineInput {
                    pack_id: PACK_ID,
                    quantity_base_units: 8,
                },
            ],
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
    let mut rig = rig_with(changes(
        1300,
        vec![
            batch(81, PRODUCT_ID, 1200, false),
            batch(82, PRODUCT_ID, 900, true),
            batch(83, PRODUCT_ID, 1100, false),
            batch(84, PRODUCT_ID, 1250, false),
        ],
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
