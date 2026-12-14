//! Slice 9, added round (CAT-1; Q-136, owner 2026-12-14): the counter's product panel order and
//! the dosage form on each product, from `/sync/state` (sync-api.yaml ProductItem `form` and
//! `pinned_at`).
//!
//! API under test: `Pos::catalog() -> Result<Vec<CatalogPack>, Error>` (existing). It keeps one
//! entry per pack, with the packs of one product together in pack ID order (as before), and:
//!   - orders products pinned first (`pinned_at` not null), oldest `pinned_at` first, compared as
//!     instants (a date-time may carry any UTC offset), then the unpinned products by name;
//!   - `CatalogPack` gains `form: Option<String>`: the product's `form` from state (None when the
//!     state sends null: a product with no concept).
//!
//! A later sync that re-sends a product with another `pinned_at` (or null) changes the order.
//! The screen limits how many products it shows; the shell lists them all.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::CatalogPack;
use serde_json::{json, Value};
use support::*;

const ZYRTEC: i64 = 12;
const AMOXIL: i64 = 13;
const BRUFEN: i64 = 14;
const CALPOL: i64 = 15;
const VENTOLIN: i64 = 16;

fn product(id: i64, name: &str, form: Option<&str>, pinned_at: Option<&str>) -> Value {
    json!({
        "id": id, "name": name, "linked": form.is_some(), "capture_level": "none", "controlled": false,
        "form": form, "pinned_at": pinned_at
    })
}

fn pack(id: i64, product_id: i64, pack_units: i64, mrp: i64) -> Value {
    json!({
        "id": id, "product_id": product_id, "gtin": format!("0890123456{id:04}"), "pack_units": pack_units,
        "conversion_version": 1, "reference_mrp_paisa": mrp
    })
}

/// Six products: three pinned (Amoxil the oldest at 03:00Z, Ventolin at 09:30+05:00 = 04:30Z,
/// Zyrtec at 05:00Z) and three not (Brufen, Calpol, Panadol). Zyrtec has two packs.
fn pinned_state(products: Vec<Value>) -> Value {
    let ids = [PRODUCT_ID, ZYRTEC, AMOXIL, BRUFEN, CALPOL, VENTOLIN];
    json!({
        "products": products,
        "packs": [
            pack(PACK_ID, PRODUCT_ID, 10, 1000),
            pack(22, ZYRTEC, 10, 4500),
            pack(23, ZYRTEC, 1, 450),
            pack(24, AMOXIL, 1, 18000),
            pack(25, BRUFEN, 10, 900),
            pack(26, CALPOL, 1, 12000),
            pack(27, VENTOLIN, 1, 65000)
        ],
        "pack_prices": [],
        "batches": [],
        "stock_snapshot": ids.iter().map(|id| json!(
            { "product_id": id, "stock_state": "saleable", "quantity_base_units": 100 }
        )).collect::<Vec<_>>(),
        "credit_limits": [],
        "cashiers": default_cashiers(),
        "deletions": []
    })
}

fn first_products() -> Vec<Value> {
    vec![
        product(PRODUCT_ID, "Panadol 500mg", Some("tablet"), None),
        product(
            ZYRTEC,
            "Zyrtec 10mg",
            Some("tablet"),
            Some("2026-12-14T05:00:00Z"),
        ),
        product(
            AMOXIL,
            "Amoxil syrup",
            Some("syrup"),
            Some("2026-12-14T03:00:00Z"),
        ),
        product(BRUFEN, "Brufen 400mg", None, None),
        product(CALPOL, "Calpol 120mg", Some("syrup"), None),
        product(
            VENTOLIN,
            "Ventolin inhaler",
            Some("inhaler"),
            Some("2026-12-14T09:30:00+05:00"),
        ),
    ]
}

/// Registered and synced once with `state`, unlocked.
fn rig_with(state: Value) -> Rig {
    let mut rig = Rig::fresh();
    rig.server.with(|s| s.changes = state);
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
    rig.unlock_if_possible();
    rig
}

fn catalog(rig: &mut Rig) -> Vec<CatalogPack> {
    rig.pos().catalog().expect("catalog")
}

/// Product IDs in catalog order, each once, failing if a product's packs are not together.
fn product_order(packs: &[CatalogPack]) -> Vec<i64> {
    let mut order: Vec<i64> = Vec::new();
    for p in packs {
        if order.last() != Some(&p.product_id) {
            assert!(
                !order.contains(&p.product_id),
                "the packs of product {} are not together",
                p.product_id
            );
            order.push(p.product_id);
        }
    }
    order
}

#[test]
fn test_CAT_1_catalog_lists_pinned_first_oldest_first_then_by_name() {
    let mut rig = rig_with(pinned_state(first_products()));

    let packs = catalog(&mut rig);
    assert_eq!(
        product_order(&packs),
        vec![AMOXIL, VENTOLIN, ZYRTEC, BRUFEN, CALPOL, PRODUCT_ID],
        "pinned oldest first (by instant, not by text), then the rest by name"
    );
    let zyrtec_packs: Vec<i64> = packs
        .iter()
        .filter(|p| p.product_id == ZYRTEC)
        .map(|p| p.pack_id)
        .collect();
    assert_eq!(
        zyrtec_packs,
        vec![22, 23],
        "a product's packs in pack ID order"
    );
    assert_eq!(
        packs.len(),
        7,
        "every pack is listed; the screen does the limiting"
    );

    // A later sync re-sends Amoxil unpinned and Panadol pinned now: the order follows.
    let mut products = first_products();
    products[0] = product(
        PRODUCT_ID,
        "Panadol 500mg",
        Some("tablet"),
        Some("2026-12-14T06:00:00Z"),
    );
    products[2] = product(AMOXIL, "Amoxil syrup", Some("syrup"), None);
    rig.server.with(|s| {
        s.changes = pinned_state(vec![products[0].clone(), products[2].clone()]);
    });
    rig.pos().sync().expect("second sync");

    assert_eq!(
        product_order(&catalog(&mut rig)),
        vec![VENTOLIN, ZYRTEC, PRODUCT_ID, AMOXIL, BRUFEN, CALPOL],
        "after the re-sent products"
    );

    // The order is kept in the device database.
    rig.reopen();
    assert_eq!(
        product_order(&catalog(&mut rig)),
        vec![VENTOLIN, ZYRTEC, PRODUCT_ID, AMOXIL, BRUFEN, CALPOL],
        "after reopening"
    );
}

#[test]
fn test_CAT_1_catalog_carries_form() {
    let mut rig = rig_with(pinned_state(first_products()));

    let forms: Vec<(i64, Option<String>)> = catalog(&mut rig)
        .into_iter()
        .map(|p| (p.pack_id, p.form))
        .collect();
    let form_of = |pack_id: i64| {
        forms
            .iter()
            .find(|(id, _)| *id == pack_id)
            .unwrap_or_else(|| panic!("pack {pack_id} listed"))
            .1
            .clone()
    };
    assert_eq!(form_of(PACK_ID), Some("tablet".to_string()));
    assert_eq!(
        form_of(22),
        Some("tablet".to_string()),
        "every pack of the product"
    );
    assert_eq!(
        form_of(23),
        Some("tablet".to_string()),
        "every pack of the product"
    );
    assert_eq!(form_of(24), Some("syrup".to_string()));
    assert_eq!(form_of(27), Some("inhaler".to_string()));
    assert_eq!(form_of(25), None, "a product with no concept has no form");

    // A re-sent product's new form replaces the old one.
    rig.server.with(|s| {
        s.changes = pinned_state(vec![product(BRUFEN, "Brufen 400mg", Some("tablet"), None)]);
    });
    rig.pos().sync().expect("second sync");
    let brufen: Vec<Option<String>> = catalog(&mut rig)
        .into_iter()
        .filter(|p| p.product_id == BRUFEN)
        .map(|p| p.form)
        .collect();
    assert_eq!(brufen, vec![Some("tablet".to_string())]);
}
