//! Slice 10: pack names on the shell's catalog (CAT-1; Q-146, Q-147; sync-api.yaml PackItem
//! `pack_name`).
//!
//! API under test: `Pos::catalog()` (existing). `CatalogPack` gains `pack_name: Option<String>`,
//! the pack's `pack_name` from /sync/state (None when the state sends null). A re-sent pack's
//! name replaces the one kept. The screen shows it as "<pack name> of N" (PackNames.test.tsx).
#![allow(non_snake_case)]

mod support;

use serde_json::{json, Value};
use support::*;

const STRIP_ID: i64 = 21;
const BOX_ID: i64 = 22;
const BOTTLE_ID: i64 = 23;

fn pack(id: i64, product_id: i64, units: i64, mrp: i64, pack_name: Option<&str>) -> Value {
    json!({
        "id": id, "product_id": product_id, "gtin": format!("0890123456{id:04}"), "pack_units": units,
        "conversion_version": 1, "reference_mrp_paisa": mrp, "pack_name": pack_name
    })
}

fn state(packs: Vec<Value>) -> Value {
    json!({
        "products": [
            { "id": 11, "name": "Augmentin 625mg", "linked": true, "capture_level": "none", "controlled": false, "form": "tablet", "pinned_at": null },
            { "id": 12, "name": "Brufen syrup", "linked": true, "capture_level": "none", "controlled": false, "form": "syrup", "pinned_at": null }
        ],
        "packs": packs,
        "pack_prices": [],
        "batches": [],
        "stock_snapshot": [
            { "product_id": 11, "stock_state": "saleable", "quantity_base_units": 100 },
            { "product_id": 12, "stock_state": "saleable", "quantity_base_units": 100 }
        ],
        "credit_limits": [],
        "cashiers": default_cashiers(),
        "promo_codes": [],
        "deletions": []
    })
}

fn names(rig: &mut Rig) -> Vec<(i64, Option<String>)> {
    let mut all: Vec<(i64, Option<String>)> = rig
        .pos()
        .catalog()
        .expect("catalog")
        .into_iter()
        .map(|p| (p.pack_id, p.pack_name))
        .collect();
    all.sort();
    all
}

#[test]
fn test_CAT_1_card_shows_pack_name_of_n() {
    let mut rig = Rig::fresh();
    rig.server.with(|s| {
        s.changes = state(vec![
            pack(STRIP_ID, 11, 6, 9000, Some("Strip")),
            pack(BOX_ID, 11, 24, 34000, Some("Box")),
            pack(BOTTLE_ID, 12, 60, 15000, None),
        ])
    });
    rig.pos().register("ABCD2345").expect("register");
    rig.pos().sync().expect("first sync");
    rig.unlock_if_possible();

    assert_eq!(
        names(&mut rig),
        vec![
            (STRIP_ID, Some("Strip".to_string())),
            (BOX_ID, Some("Box".to_string())),
            (BOTTLE_ID, None),
        ]
    );

    // A re-sent pack's name replaces the old one; kept across a restart.
    rig.server
        .with(|s| s.changes = state(vec![pack(BOTTLE_ID, 12, 60, 15000, Some("Bottle"))]));
    rig.pos().sync().expect("second sync");
    rig.reopen();
    assert_eq!(
        names(&mut rig),
        vec![
            (STRIP_ID, Some("Strip".to_string())),
            (BOX_ID, Some("Box".to_string())),
            (BOTTLE_ID, Some("Bottle".to_string())),
        ]
    );
}
