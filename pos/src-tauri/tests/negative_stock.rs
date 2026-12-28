//! Slice 21: negative stock at the counter (STK-5, Q-194, Q-198; sale.v3.schema.json;
//! sync-api.yaml StockItem.counted, StateResponse.sell_through, ApprovalRequest stock_override).
//!
//! API under test:
//! - `/sync/state` `stock_snapshot` items carry `counted`; a missing `counted` means uncounted.
//!   `sell_through` is kept from every state response (default false).
//! - `Pos::complete_sale` refuses, with `Error::NotEnoughStock { product_ids }` and nothing saved,
//!   a sale that takes a counted product's saleable stock (the snapshot less this device's own
//!   unposted sales) below zero, when the counter is online, the store's sell-through is off and
//!   the sale has no `stock_override_approval_id`. Offline nothing is refused (the server flags
//!   it), and an uncounted product is never refused.
//! - `SaleInput.stock_override_approval_id`: the approval from
//!   `Pos::request_approval("stock_override", approver, pin)`. Its lines that go below zero carry
//!   it as `approval_ref`; every other line has `approval_ref: null`.
//! - Sales are sent at schema_version 2.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{Error, SaleInput};
use serde_json::{json, Value};
use support::*;

/// A ready, online counter whose snapshot has `saleable` units of the test product.
fn rig_with_stock(saleable: i64, counted: bool, sell_through: Option<bool>) -> Rig {
    let mut rig = Rig::ready();
    rig.server.with(|s| {
        s.changes["stock_snapshot"] = json!([{
            "product_id": PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": saleable, "counted": counted
        }]);
        s.sell_through = sell_through;
    });
    rig.pos().sync().expect("pull stock");
    rig
}

fn assert_not_enough(rig: &mut Rig, sale: &SaleInput, why: &str) {
    let held_before = rig.pos().held_documents().unwrap().len();
    match rig.pos().complete_sale(sale) {
        Err(Error::NotEnoughStock { products }) => {
            assert_eq!(products.len(), 1, "{why}");
            assert_eq!(products[0].0, PRODUCT_ID, "{why}")
        }
        other => panic!("{why}: expected NotEnoughStock, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held_before,
        "{why}: nothing saved"
    );
}

fn sold(rig: &mut Rig, sale: &SaleInput) -> Value {
    let done = rig.pos().complete_sale(sale).expect("sale completes");
    held_document(rig.pos(), &done.doc_id)
}

#[test]
fn test_STK_5_online_sale_beyond_counted_stock_refused() {
    let mut rig = rig_with_stock(20, true, Some(false));

    assert_not_enough(&mut rig, &Rig::sale_of(30), "30 of 20 counted");
    let doc = sold(&mut rig, &Rig::sale_of(20));
    assert_eq!(doc["captured_offline"], json!(false));
    assert_eq!(
        rig.pos().stock(PRODUCT_ID).unwrap(),
        0,
        "down to exactly zero is allowed"
    );
}

#[test]
fn test_STK_5_own_unsynced_sales_count_against_stock() {
    let mut rig = rig_with_stock(20, true, None);

    sold(&mut rig, &Rig::sale_of(15));
    assert_not_enough(&mut rig, &Rig::sale_of(10), "20 - 15 unsynced leaves 5");
    let refusal = rig.pos().complete_sale(&Rig::sale_of(10)).unwrap_err();
    assert_eq!(
        refusal.to_string(),
        format!("not_enough_stock: {PRODUCT_ID} (5 left)"),
        "the counter says which medicine and how many are left"
    );
    sold(&mut rig, &Rig::sale_of(5));
}

#[test]
fn test_STK_5_sell_through_lets_line_through() {
    let mut rig = rig_with_stock(20, true, Some(true));

    let doc = sold(&mut rig, &Rig::sale_of(30));
    assert_eq!(doc["schema_version"], json!(3));
    assert_eq!(doc["body"]["lines"][0]["approval_ref"], Value::Null);

    // Switched off at the next sync: refused again.
    rig.server.with(|s| s.sell_through = Some(false));
    rig.pos().sync().unwrap();
    assert_not_enough(&mut rig, &Rig::sale_of(1), "sell-through off");
}

#[test]
fn test_STK_5_offline_sale_beyond_stock_allowed() {
    let mut rig = rig_with_stock(20, true, Some(false));
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();

    let doc = sold(&mut rig, &Rig::sale_of(30));
    assert_eq!(
        doc["captured_offline"],
        json!(true),
        "the server flags it NEGATIVE_STOCK"
    );
    assert_eq!(rig.pos().stock(PRODUCT_ID).unwrap(), -10);
}

#[test]
fn test_STK_5_uncounted_product_never_refused() {
    let mut rig = rig_with_stock(-5, false, Some(false));
    sold(&mut rig, &Rig::sale_of(30));

    // A server from before slice 21 sends no `counted`: uncounted.
    let mut old = Rig::ready();
    old.server.with(|s| s.changes["stock_snapshot"] = json!([{ "product_id": PRODUCT_ID, "stock_state": "saleable", "quantity_base_units": 0 }]));
    old.pos().sync().unwrap();
    sold(&mut old, &Rig::sale_of(30));
}

#[test]
fn test_STK_5_manager_override_lets_line_through() {
    let mut rig = rig_with_stock(20, true, Some(false));

    let approval = rig
        .pos()
        .request_approval("stock_override", MANAGER_USER_ID, MANAGER_PIN)
        .expect("approved online");
    assert_eq!(approval, APPROVAL_ID);
    let sent = rig
        .server
        .requests()
        .into_iter()
        .rfind(|r| r.path.ends_with("/approvals"))
        .expect("asked the server");
    let body: Value = serde_json::from_slice(sent.body.as_deref().unwrap()).unwrap();
    assert_eq!(body["action"], json!("stock_override"));

    let doc = sold(
        &mut rig,
        &SaleInput {
            stock_override_approval_id: Some(approval.clone()),
            ..Rig::sale_of(30)
        },
    );
    assert_eq!(doc["schema_version"], json!(3));
    assert_eq!(doc["body"]["lines"][0]["approval_ref"], json!(APPROVAL_ID));

    // A sale within stock carries no approval even when one is given.
    let mut within = rig_with_stock(20, true, Some(false));
    let doc = sold(
        &mut within,
        &SaleInput {
            stock_override_approval_id: Some(approval),
            ..Rig::sale_of(5)
        },
    );
    assert_eq!(doc["body"]["lines"][0]["approval_ref"], Value::Null);
}

#[test]
fn test_ACC_3_unregistered_receipt_has_no_tax_line() {
    let mut rig = rig_with_stock(20, true, None);
    let doc = sold(&mut rig, &Rig::sale_of(5));

    assert_eq!(
        doc["body"]["lines"][0]["tax_treatment"],
        json!({ "profile": "unregistered_retailer", "output_tax_paisa": 0 })
    );
    let printed = rig.printer.printed();
    let receipt = String::from_utf8_lossy(printed.last().expect("printed")).to_lowercase();
    for word in ["tax", "gst", "ntn", "strn"] {
        assert!(!receipt.contains(word), "the receipt shows no {word}");
    }
}
