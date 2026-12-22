//! Slice 18: provisional items at the counter (CAT-3; Q-214; sale.v2.schema.json provisional_item).
//!
//! API under test:
//! - `SaleInput.provisional_lines`: items not in the catalog, each `ProvisionalLineInput` with
//!   `scan_code` and/or `name`, `mrp_paisa` (per piece) and `quantity_base_units`. They follow the
//!   catalog lines in the sent document as `item.kind = "provisional"` with a new `client_uuid`,
//!   `pack_units` 1, pack MRP and price the MRP entered, and no share of the bill discount.
//! - A scan code that is a synced pack's GTIN is refused (`Error::Invalid`): a known scan is always
//!   sold as its product.
//! - Name-only lines (no scan code) are capped at 5 per shift: a sale that would pass the cap is
//!   refused with `Error::NameOnlyCapReached { left }` and nothing is saved.
//! - Provisional lines are not kept for returns: the bill's lines from `find_bill` are its catalog
//!   lines only.
//! - `Pos::bill_detail` and `Pos::reprint` show a provisional line by its name, or by its scan code
//!   when it has no name, as the first receipt does.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{BillDiscount, Error, ProvisionalLineInput, SaleInput};
use serde_json::{json, Value};
use support::*;

fn provisional(
    scan_code: Option<&str>,
    name: Option<&str>,
    quantity: i64,
    mrp_paisa: i64,
) -> ProvisionalLineInput {
    ProvisionalLineInput {
        scan_code: scan_code.map(str::to_string),
        name: name.map(str::to_string),
        quantity_base_units: quantity,
        mrp_paisa,
    }
}

fn sale_with(catalog_quantity: i64, items: Vec<ProvisionalLineInput>) -> SaleInput {
    let mut sale = Rig::sale_of(catalog_quantity.max(1));
    if catalog_quantity == 0 {
        sale.lines.clear();
    }
    sale.provisional_lines = items;
    sale
}

fn lines_of(rig: &mut Rig, sale: &SaleInput) -> Vec<Value> {
    let done = rig.pos().complete_sale(sale).expect("sale completes");
    held_document(rig.pos(), &done.doc_id)["body"]["lines"]
        .as_array()
        .unwrap()
        .clone()
}

#[test]
fn test_CAT_3_provisional_scan_line_sent_as_provisional() {
    let mut rig = Rig::ready();

    let lines = lines_of(
        &mut rig,
        &sale_with(
            2,
            vec![provisional(
                Some("8961234567890"),
                Some("Imported cream"),
                3,
                25000,
            )],
        ),
    );

    assert_eq!(lines.len(), 2);
    assert_eq!(lines[0]["item"]["kind"], json!("product"));
    let line = &lines[1];
    assert_eq!(line["item"]["kind"], json!("provisional"));
    assert_eq!(line["item"]["scan_code"], json!("8961234567890"));
    assert_eq!(line["item"]["name"], json!("Imported cream"));
    let uuid = line["item"]["client_uuid"].as_str().expect("client_uuid");
    assert_eq!(uuid.len(), 36);
    assert_eq!(line["quantity_base_units"], json!(3));
    assert_eq!(line["pack_units"], json!(1));
    assert_eq!(line["pack_mrp_paisa"], json!(25000));
    assert_eq!(line["pack_price_paisa"], json!(25000));
    assert_eq!(line["line_amount_paisa"], json!(75000));
    assert_eq!(line["discount_paisa"], json!(0));
    assert!(line.get("batch").is_none());

    // Name only: no scan_code at all in the item.
    let lines = lines_of(
        &mut rig,
        &sale_with(0, vec![provisional(None, Some("Desi ghutti"), 1, 12000)]),
    );
    assert_eq!(lines.len(), 1, "a bill of provisional items only");
    assert!(lines[0]["item"].get("scan_code").is_none());
    assert_eq!(lines[0]["item"]["name"], json!("Desi ghutti"));

    // Neither a scan code nor a name, or a bad MRP or quantity, is refused.
    for bad in [
        provisional(None, None, 1, 100),
        provisional(None, Some("  "), 1, 100),
        provisional(Some("896"), None, 0, 100),
        provisional(Some("896"), None, 1, -1),
    ] {
        assert!(
            matches!(
                rig.pos().complete_sale(&sale_with(1, vec![bad.clone()])),
                Err(Error::Invalid(_))
            ),
            "{bad:?}"
        );
    }
}

#[test]
fn test_CAT_3_known_scan_code_refused_as_provisional() {
    let mut rig = Rig::ready();
    let held = rig.pos().held_documents().unwrap().len();

    // The test pack's GTIN (support::catalog_changes).
    let result = rig.pos().complete_sale(&sale_with(
        0,
        vec![provisional(Some("08901234567890"), None, 1, 1000)],
    ));

    assert!(matches!(result, Err(Error::Invalid(_))), "{result:?}");
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held,
        "nothing saved"
    );
}

#[test]
fn test_CAT_3_name_only_capped_at_5_per_shift() {
    let mut rig = Rig::ready();
    let named = |n: usize| {
        (0..n)
            .map(|i| provisional(None, Some(&format!("Item {i}")), 1, 500))
            .collect::<Vec<_>>()
    };

    lines_of(&mut rig, &sale_with(1, named(3)));
    // Scanned items do not count.
    lines_of(
        &mut rig,
        &sale_with(1, vec![provisional(Some("8960000000001"), None, 1, 500)]),
    );
    let held = rig.pos().held_documents().unwrap().len();
    match rig.pos().complete_sale(&sale_with(1, named(3))) {
        Err(Error::NameOnlyCapReached { left }) => assert_eq!(left, 2),
        other => panic!("expected NameOnlyCapReached, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held,
        "nothing saved"
    );
    lines_of(&mut rig, &sale_with(1, named(2)));
    assert!(matches!(
        rig.pos().complete_sale(&sale_with(1, named(1))),
        Err(Error::NameOnlyCapReached { left: 0 })
    ));

    // A new shift starts again at 5.
    rig.pos()
        .close_shift(CASHIER_USER_ID, 0)
        .expect("close the shift");
    rig.pos().open_shift(0).expect("open a new shift");
    lines_of(&mut rig, &sale_with(1, named(5)));
}

#[test]
fn test_CAT_3_provisional_line_takes_no_discount() {
    let mut rig = Rig::ready();
    rig.server.with(|s| s.max_discount_percent = Some(10));
    rig.pos().sync().expect("pull the store's discount limit");
    let mut sale = sale_with(10, vec![provisional(Some("8961234567890"), None, 1, 5000)]);
    sale.bill_discount = Some(BillDiscount::Amount { amount_paisa: 100 });

    let lines = lines_of(&mut rig, &sale);

    assert_eq!(
        lines[0]["discount_paisa"],
        json!(100),
        "the catalog line takes it all"
    );
    assert_eq!(lines[1]["discount_paisa"], json!(0));
}

#[test]
fn test_CAT_3_provisional_line_not_returnable() {
    let mut rig = Rig::ready();
    let done = rig
        .pos()
        .complete_sale(&sale_with(
            2,
            vec![provisional(Some("8961234567890"), None, 1, 5000)],
        ))
        .expect("sale completes");

    let bill = rig
        .pos()
        .find_bill(&done.receipt_number)
        .unwrap()
        .expect("own bill kept");

    assert_eq!(bill.lines.len(), 1, "only the catalog line can be returned");
    assert_eq!(bill.lines[0].product_id, PRODUCT_ID);
}

/// A bill of a catalog product, a named item (scanned, with a name) and an unnamed scanned one.
fn mixed_bill(rig: &mut Rig) -> pharmica_pos::CompletedSale {
    rig.pos()
        .complete_sale(&sale_with(
            2,
            vec![
                provisional(Some("8961234567890"), Some("Imported cream"), 3, 25000),
                provisional(Some("8960000000001"), None, 1, 5000),
            ],
        ))
        .expect("sale completes")
}

#[test]
fn test_CAT_3_bill_with_an_item_not_in_the_catalog_opens() {
    let mut rig = Rig::ready();
    let done = mixed_bill(&mut rig);

    let detail = rig.pos().bill_detail(&done.doc_id).expect("the bill opens");

    assert_eq!(detail.lines.len(), 3);
    assert_eq!(
        detail.lines[1..]
            .iter()
            .map(|l| (l.name.as_str(), l.quantity_base_units, l.amount_paisa))
            .collect::<Vec<_>>(),
        vec![("Imported cream", 3, 75000), ("8960000000001", 1, 5000)]
    );
}

#[test]
fn test_CAT_3_bill_with_an_item_not_in_the_catalog_reprints() {
    let mut rig = Rig::ready();
    let done = mixed_bill(&mut rig);

    rig.pos().reprint(&done.doc_id).expect("the bill reprints");

    let prints = rig.printer.printed();
    let text = String::from_utf8_lossy(prints.last().unwrap()).into_owned();
    for line in ["Imported cream x3  ", "8960000000001 x1  "] {
        assert!(text.contains(line), "{line:?} on the reprint: {text}");
    }
}
