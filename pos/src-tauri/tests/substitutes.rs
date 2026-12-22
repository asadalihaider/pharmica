//! Slice 24: substitutes by salt at the counter (SAF-3, PRM-3; Q-249 to Q-252; sale.v3.schema.json
//! line `substitution`; sync-api.yaml ProductItem `ingredients`, `strength`, `substitute_concept_id`).
//!
//! API under test:
//! - `CatalogPack.salt` (ingredients and strength, for the search) and `substitute_concept_id`.
//! - `substitutes(product_id) -> Vec<Substitute { product_id, name, stock }>`: the other products of
//!   the same verified concept, those in stock first; `stock` is None for an uncounted product.
//! - `confirm_substitute(requested_product_id, product_id, user_id, pin) -> String`: a qualified
//!   person's confirmation, offline. `pin` may be None only for the QP who is signed in.
//! - `SaleLineInput.substitution`: that confirmation, for a line of `product_id`.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{
    Error, ExchangeCredit, LineBatch, PrescriptionInput, ReturnLineInput, SaleInput, SaleLineInput,
};
use serde_json::{json, Value};
use support::*;

const CALPOL: i64 = 31;
const FEBROL: i64 = 32;
const DISPROL: i64 = 33;
const PANADOL_EXTRA: i64 = 34;
const UNCLASSIFIED: i64 = 35;
const XANAX: i64 = 36;
const ALP: i64 = 37;

const PARACETAMOL: i64 = 501;
const ALPRAZOLAM: i64 = 503;

const QP_USER_ID: i64 = 9;
const QP_PIN: &str = MANAGER_PIN;

fn pack_of(product_id: i64) -> i64 {
    if product_id == PRODUCT_ID {
        PACK_ID
    } else {
        product_id + 100
    }
}

/// Panadol (PRODUCT_ID, stock 100) and three brands of the same verified concept: Calpol not
/// counted, Febrol with none in stock and Disprol with 40; Panadol Extra is another strength.
fn rig() -> Rig {
    let mut rig = Rig::at_t0();
    rig.server.with(|s| {
        s.changes["products"][0]["ingredients"] = json!("paracetamol");
        s.changes["products"][0]["strength"] = json!("500mg");
        s.changes["products"][0]["substitute_concept_id"] = json!(PARACETAMOL);
        for (id, name, salt, strength, concept, level) in [
            (CALPOL, "Calpol 500mg", "paracetamol", "500mg", Some(PARACETAMOL), "none"),
            (FEBROL, "Febrol 500mg", "paracetamol", "500mg", Some(PARACETAMOL), "none"),
            (DISPROL, "Disprol 500mg", "paracetamol", "500mg", Some(PARACETAMOL), "none"),
            (PANADOL_EXTRA, "Panadol Extra", "paracetamol, caffeine", "500mg/65mg", Some(502), "none"),
            (UNCLASSIFIED, "Brufen 400mg", "ibuprofen", "400mg", None, "acknowledgement"),
            (XANAX, "Xanax 0.5mg", "alprazolam", "0.5mg", Some(ALPRAZOLAM), "full_record"),
            (ALP, "Alp 0.5mg", "alprazolam", "0.5mg", Some(ALPRAZOLAM), "full_record"),
        ] {
            s.changes["products"].as_array_mut().unwrap().push(json!({
                "id": id, "name": name, "linked": true, "capture_level": level, "controlled": level == "full_record",
                "ingredients": salt, "strength": strength, "substitute_concept_id": concept
            }));
            s.changes["packs"].as_array_mut().unwrap().push(json!({
                "id": pack_of(id), "product_id": id, "gtin": null, "pack_units": 10, "conversion_version": 1,
                "reference_mrp_paisa": 1000, "pack_name": null
            }));
        }
        for (id, units) in [(FEBROL, 0), (DISPROL, 40)] {
            s.changes["stock_snapshot"].as_array_mut().unwrap().push(json!({
                "product_id": id, "stock_state": "saleable", "quantity_base_units": units, "counted": true
            }));
        }
        s.changes["batches"] = json!([
            { "batch_id": 1, "product_id": ALP, "number": "A-1", "expiry": "2028-06-30", "printed_mrp_paisa": 2000,
              "presumed_gone": false, "confirmed_gone": false, "recalled": false }
        ]);
    });
    serve_cashiers(
        &rig.server,
        vec![
            cashier_item(CASHIER_USER_ID, "Sana", "cashier", PIN_HASH),
            cashier_item(MANAGER_USER_ID, "Bilal", "manager", PIN_1357_HASH),
            cashier_item(QP_USER_ID, "Imran", "qp", PIN_1357_HASH),
        ],
    );
    rig.pos().sync().expect("pull");
    rig
}

fn offline(rig: &Rig) {
    rig.server.with(|s| s.online = false);
}

fn line(product_id: i64, confirmation: Option<&str>) -> SaleLineInput {
    SaleLineInput {
        pack_id: pack_of(product_id),
        quantity_base_units: 5,
        substitution: confirmation.map(str::to_string),
        ..Default::default()
    }
}

fn sale(lines: Vec<SaleLineInput>) -> SaleInput {
    SaleInput {
        lines,
        ..Rig::sale_of(5)
    }
}

/// The QP confirms `product_id` in place of Panadol with their PIN.
fn confirm(rig: &mut Rig, product_id: i64) -> String {
    rig.pos()
        .confirm_substitute(PRODUCT_ID, product_id, QP_USER_ID, Some(QP_PIN))
        .expect("the QP confirms")
}

fn document_of(rig: &mut Rig, sale: &SaleInput) -> Value {
    let done = rig.pos().complete_sale(sale).expect("sale");
    held_document(rig.pos(), &done.doc_id)
}

/// The sale is refused and nothing is saved.
fn refused(rig: &mut Rig, sale: &SaleInput) -> Error {
    let before = rig.pos().held_documents().unwrap().len();
    let error = rig.pos().complete_sale(sale).expect_err("refused");
    assert_eq!(rig.pos().held_documents().unwrap().len(), before);
    error
}

fn substitute_names(rig: &mut Rig, product_id: i64) -> Vec<String> {
    let found = rig.pos().substitutes(product_id).unwrap();
    found.into_iter().map(|s| s.name).collect()
}

#[test]
fn test_SAF_3_catalog_carries_the_salt() {
    let mut rig = rig();
    offline(&rig);
    let packs = rig.pos().catalog().unwrap();
    let of = |id: i64| packs.iter().find(|p| p.product_id == id).unwrap();

    assert_eq!(of(CALPOL).salt.as_deref(), Some("paracetamol 500mg"));
    assert_eq!(of(CALPOL).substitute_concept_id, Some(PARACETAMOL));
    assert_eq!(of(UNCLASSIFIED).salt.as_deref(), Some("ibuprofen 400mg"));
    assert_eq!(of(UNCLASSIFIED).substitute_concept_id, None);

    // A server from before slice 24 sends none of it: no salt, no substitutes.
    let mut old = Rig::at_t0();
    let pack = old.pos().catalog().unwrap().remove(0);
    assert_eq!((pack.salt, pack.substitute_concept_id), (None, None));
    assert!(old.pos().substitutes(PRODUCT_ID).unwrap().is_empty());
}

#[test]
fn test_SAF_3_substitutes_are_other_brands_of_the_same_verified_concept() {
    let mut rig = rig();
    offline(&rig);

    let mut names = substitute_names(&mut rig, PRODUCT_ID);
    names.sort();
    assert_eq!(names, ["Calpol 500mg", "Disprol 500mg", "Febrol 500mg"]);
    assert!(
        substitute_names(&mut rig, PANADOL_EXTRA).is_empty(),
        "another strength is no substitute"
    );
    assert!(substitute_names(&mut rig, UNCLASSIFIED).is_empty());
    assert!(substitute_names(&mut rig, 999).is_empty());
}

#[test]
fn test_SAF_3_substitutes_in_stock_come_first() {
    let mut rig = rig();
    let found: Vec<(i64, Option<i64>)> = rig
        .pos()
        .substitutes(PRODUCT_ID)
        .unwrap()
        .into_iter()
        .map(|s| (s.product_id, s.stock))
        .collect();
    assert_eq!(
        found,
        [(DISPROL, Some(40)), (CALPOL, None), (FEBROL, Some(0))],
        "in stock, then unknown, then none"
    );
}

#[test]
fn test_SAF_3_qp_confirms_with_their_own_pin_offline() {
    let mut rig = rig();
    offline(&rig);
    let confirmation = confirm(&mut rig, DISPROL);
    let doc = document_of(
        &mut rig,
        &sale(vec![line(DISPROL, Some(&confirmation)), line(CALPOL, None)]),
    );

    assert_eq!(doc["schema_version"], json!(3));
    let lines = doc["body"]["lines"].as_array().unwrap();
    assert_eq!(lines[0]["item"]["product_id"], json!(DISPROL));
    assert_eq!(
        lines[0]["substitution"],
        json!({ "requested_product_id": PRODUCT_ID, "confirmed_by_user_id": QP_USER_ID })
    );
    assert!(
        lines[1].get("substitution").is_none(),
        "added by itself, not in place of a brand"
    );
    assert!(lines[1].get("dispensed_by_user_id").is_none());
    assert_eq!(
        rig.pos().current_user_id().unwrap(),
        Some(CASHIER_USER_ID),
        "the cashier stays signed in"
    );
}

#[test]
fn test_SAF_3_signed_in_qp_confirms_without_a_pin() {
    let mut rig = rig();
    assert!(
        rig.pos()
            .confirm_substitute(PRODUCT_ID, DISPROL, QP_USER_ID, None)
            .is_err(),
        "the cashier is signed in, not the QP"
    );

    rig.unlock_as(QP_USER_ID, QP_PIN);
    let confirmation = rig
        .pos()
        .confirm_substitute(PRODUCT_ID, DISPROL, QP_USER_ID, None)
        .expect("one tap");
    let doc = document_of(
        &mut rig,
        &SaleInput {
            cashier_user_id: QP_USER_ID,
            ..sale(vec![line(DISPROL, Some(&confirmation))])
        },
    );
    assert_eq!(
        doc["body"]["lines"][0]["substitution"]["confirmed_by_user_id"],
        json!(QP_USER_ID)
    );
}

#[test]
fn test_SAF_3_only_a_qp_confirms() {
    let mut rig = rig();
    let mut attempt = |user_id, pin| {
        rig.pos()
            .confirm_substitute(PRODUCT_ID, DISPROL, user_id, pin)
            .expect_err("refused")
    };
    // The right PIN, the wrong role (Q-251).
    assert!(matches!(
        attempt(MANAGER_USER_ID, Some(MANAGER_PIN)),
        Error::Forbidden(_)
    ));
    assert!(matches!(
        attempt(CASHIER_USER_ID, Some(PIN)),
        Error::Forbidden(_)
    ));
    assert!(matches!(
        attempt(CASHIER_USER_ID, None),
        Error::Forbidden(_)
    ));
    assert!(matches!(attempt(999, Some(QP_PIN)), Error::Forbidden(_)));
    assert!(attempt(QP_USER_ID, Some("0000"))
        .to_string()
        .contains("PIN"));

    rig.pos().lock().unwrap();
    assert!(matches!(
        rig.pos()
            .confirm_substitute(PRODUCT_ID, DISPROL, QP_USER_ID, Some(QP_PIN)),
        Err(Error::Locked)
    ));

    // Wrong PINs count with the lock's (SYN-7).
    rig.unlock_as(CASHIER_USER_ID, PIN);
    for _ in 0..5 {
        assert!(rig
            .pos()
            .confirm_substitute(PRODUCT_ID, DISPROL, QP_USER_ID, Some("0000"))
            .is_err());
    }
    let error = rig
        .pos()
        .confirm_substitute(PRODUCT_ID, DISPROL, QP_USER_ID, Some(QP_PIN))
        .unwrap_err();
    assert!(error.to_string().contains("too many wrong PINs"));
}

#[test]
fn test_SAF_3_confirmation_is_for_that_pair_only() {
    let mut rig = rig();
    // Never a different medicine, an unverified one, or the brand itself.
    for (requested, product) in [
        (PRODUCT_ID, PANADOL_EXTRA),
        (UNCLASSIFIED, DISPROL),
        (UNCLASSIFIED, UNCLASSIFIED),
        (PRODUCT_ID, PRODUCT_ID),
        (PRODUCT_ID, 999),
    ] {
        assert!(matches!(
            rig.pos()
                .confirm_substitute(requested, product, QP_USER_ID, Some(QP_PIN)),
            Err(Error::Invalid(_))
        ));
    }

    let confirmation = confirm(&mut rig, DISPROL);
    for wrong in [
        line(CALPOL, Some(&confirmation)),
        line(DISPROL, Some("0192f3a1-7b2c-7d3e-8f40-123456789abc")),
    ] {
        let error = refused(&mut rig, &sale(vec![wrong]));
        assert!(matches!(error, Error::Forbidden(_)));
        assert!(error.to_string().contains("must confirm the substitute"));
    }
}

#[test]
fn test_SAF_3_confirmation_lasts_one_bill_and_survives_a_lock() {
    let mut rig = rig();
    let confirmation = confirm(&mut rig, DISPROL);
    let bill = sale(vec![line(DISPROL, Some(&confirmation))]);

    // The bill stays on the screen while the counter is locked (SYN-7), and so does its confirmation.
    rig.pos().lock().unwrap();
    rig.unlock_as(CASHIER_USER_ID, PIN);
    // A refused bill keeps it too.
    let unpaid = SaleInput {
        tenders: vec![tender("card", 500, None)],
        ..bill.clone()
    };
    refused(&mut rig, &unpaid);
    document_of(&mut rig, &bill);

    assert!(
        matches!(refused(&mut rig, &bill), Error::Forbidden(_)),
        "one bill only"
    );
}

#[test]
fn test_PRM_3_substitute_line_names_who_dispensed() {
    let mut rig = rig();
    let confirmation = confirm(&mut rig, DISPROL);
    let doc = document_of(&mut rig, &sale(vec![line(DISPROL, Some(&confirmation))]));
    assert_eq!(
        doc["body"]["lines"][0]["dispensed_by_user_id"],
        json!(CASHIER_USER_ID)
    );

    let confirmation = confirm(&mut rig, DISPROL);
    let by_manager = SaleInput {
        dispensed_by_user_id: Some(MANAGER_USER_ID),
        ..sale(vec![line(DISPROL, Some(&confirmation))])
    };
    assert!(
        matches!(refused(&mut rig, &by_manager), Error::Forbidden(_)),
        "not without their PIN"
    );
    rig.pos()
        .confirm_dispenser(MANAGER_USER_ID, MANAGER_PIN)
        .unwrap();
    let doc = document_of(&mut rig, &by_manager);
    assert_eq!(
        doc["body"]["lines"][0]["dispensed_by_user_id"],
        json!(MANAGER_USER_ID)
    );
}

#[test]
fn test_SAF_3_no_substitutes_on_an_exchange() {
    let mut rig = rig();
    let sold = rig.sell(5);
    let bill = rig
        .pos()
        .find_bill(&sold.receipt_number)
        .unwrap()
        .expect("the bill");
    let confirmation = confirm(&mut rig, DISPROL);
    let exchange = SaleInput {
        exchange: Some(ExchangeCredit {
            receipt_number: sold.receipt_number,
            lines: vec![ReturnLineInput {
                original_line_id: bill.lines[0].line_id.clone(),
                quantity_base_units: 5,
            }],
        }),
        ..sale(vec![line(DISPROL, Some(&confirmation))])
    };
    let error = refused(&mut rig, &exchange);
    assert!(matches!(error, Error::Invalid(_)));
    assert!(error.to_string().contains("exchange has no substitutes"));
}

#[test]
fn test_SAF_3_controlled_substitute_still_needs_batch_and_full_record() {
    let mut rig = rig();
    let confirmation = rig
        .pos()
        .confirm_substitute(XANAX, ALP, QP_USER_ID, Some(QP_PIN))
        .unwrap();
    let mut alp = line(ALP, Some(&confirmation));
    assert!(matches!(
        refused(&mut rig, &sale(vec![alp.clone()])),
        Error::BatchRequired { .. }
    ));
    alp.batch = Some(LineBatch::Picked { batch_id: 1 });
    assert!(matches!(
        refused(&mut rig, &sale(vec![alp.clone()])),
        Error::PrescriptionRequired { .. }
    ));

    let doc = document_of(
        &mut rig,
        &SaleInput {
            prescription: Some(PrescriptionInput {
                prescriber_name: "Dr Saima Akhtar".into(),
                registration_number: "12345-P".into(),
                patient_name: "Zubaida Khatoon".into(),
                patient_address: "14 Canal Road, Lahore".into(),
                directions: "One at night".into(),
                original_reference: "REG-88".into(),
                ..Default::default()
            }),
            ..sale(vec![alp])
        },
    );
    let sent = &doc["body"]["lines"][0];
    assert_eq!(sent["rx"]["capture_level"], json!("full_record"));
    assert_eq!(sent["substitution"]["requested_product_id"], json!(XANAX));
}
