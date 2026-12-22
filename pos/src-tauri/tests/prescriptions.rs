//! Slice 22b: what the counter captures before a sale (RX-1, RX-4, SAF-4, SAF-5, PRM-3; Q-234 to
//! Q-239; sale.v2.schema.json `rx`, `dispensed_by_user_id`; sync-api.yaml PrescriberItem).
//!
//! API under test:
//! - `CatalogPack.capture_level` and `controlled`; `batch_question` is always true for a controlled
//!   product.
//! - `SaleInput.medicines_checked`: the one tap. `complete_sale` refuses with
//!   `Error::MedicinesNotChecked` ("medicines_not_checked") while a line needs it.
//! - `SaleInput.prescription` for every line that needs one, or `SaleLineInput.prescription` for a
//!   line with its own: `PrescriptionInput { prescriber_name, registration_number,
//!   prescription_number, patient_name, patient_address, directions, original_reference }`. Refused
//!   with `Error::PrescriptionRequired { product_ids }` ("prescription_required: ...") when missing
//!   or incomplete for what the line needs.
//! - `LineBatch::Typed { number, expiry }`: typed from the pack, sent as `picked`; only for a
//!   controlled product. `NotListed` is refused for one.
//! - `confirm_dispenser(user_id, pin)` lets the next sale name that user in
//!   `SaleInput.dispensed_by_user_id`; else it is the cashier.
//! - `search_prescribers(query) -> Vec<Prescriber { name, registration_number }>`, offline.
#![allow(non_snake_case)]

mod support;

use std::time::Duration;

use pharmica_pos::{
    Error, ExchangeCredit, LineBatch, PrescriptionInput, ReturnLineInput, SaleInput, SaleLineInput,
};
use serde_json::{json, Value};
use support::*;

const TONIC: i64 = 21;
const ANTIBIOTIC: i64 = 22;
const DROPS: i64 = 23;
const CONTROLLED: i64 = 24;

/// The pack of each product above.
fn pack_of(product_id: i64) -> i64 {
    product_id + 100
}

fn rig() -> Rig {
    let mut rig = Rig::at_t0();
    rig.server.with(|s| {
        for (id, name, level) in [
            (TONIC, "Unknown tonic", "acknowledgement"),
            (ANTIBIOTIC, "Augmentin 625mg", "prescription_reference"),
            (DROPS, "Ciplox drops", "prescription_reference"),
            (CONTROLLED, "Xanax 0.5mg", "full_record"),
        ] {
            s.changes["products"].as_array_mut().unwrap().push(json!({
                "id": id, "name": name, "linked": true, "capture_level": level, "controlled": level == "full_record"
            }));
            s.changes["packs"].as_array_mut().unwrap().push(json!({
                "id": pack_of(id), "product_id": id, "gtin": null, "pack_units": 10, "conversion_version": 1,
                "reference_mrp_paisa": 1000, "pack_name": null
            }));
        }
        s.changes["batches"] = json!([
            { "batch_id": 1, "product_id": CONTROLLED, "number": "X-1", "expiry": "2028-06-30", "printed_mrp_paisa": 2000,
              "presumed_gone": false, "confirmed_gone": false, "recalled": false }
        ]);
        s.changes["prescribers"] = json!([
            { "id": 1, "name": "Dr Saima Akhtar", "registration_number": "12345-P" },
            { "id": 2, "name": "Dr Imran Qureshi", "registration_number": "777-N" }
        ]);
        s.recalls = Some(json!([{ "recall_id": 5, "product_id": CONTROLLED, "number": "BAD-1", "to_pull": false }]));
    });
    rig.pos().sync().expect("pull");
    rig
}

fn line(product_id: i64) -> SaleLineInput {
    SaleLineInput {
        pack_id: if product_id == PRODUCT_ID {
            PACK_ID
        } else {
            pack_of(product_id)
        },
        quantity_base_units: 5,
        batch: (product_id == CONTROLLED).then_some(LineBatch::Picked { batch_id: 1 }),
        ..Default::default()
    }
}

fn sale(lines: Vec<SaleLineInput>) -> SaleInput {
    SaleInput {
        lines,
        ..Rig::sale_of(5)
    }
}

fn reference() -> PrescriptionInput {
    PrescriptionInput {
        prescriber_name: " Dr Saima Akhtar ".into(),
        prescription_number: "OPD-4411".into(),
        ..Default::default()
    }
}

fn full() -> PrescriptionInput {
    PrescriptionInput {
        prescriber_name: "Dr Saima Akhtar".into(),
        registration_number: "12345-P".into(),
        prescription_number: "OPD-4411".into(),
        patient_name: "Zubaida Khatoon".into(),
        patient_address: "14 Canal Road, Lahore".into(),
        directions: "One at night".into(),
        original_reference: "REG-88".into(),
    }
}

/// Completes the sale and returns the saved document's lines.
fn lines_of(rig: &mut Rig, sale: &SaleInput) -> Vec<Value> {
    let done = rig.pos().complete_sale(sale).expect("sale");
    let body = held_document(rig.pos(), &done.doc_id)["body"].clone();
    let key = if body.get("new_lines").is_some() {
        "new_lines"
    } else {
        "lines"
    };
    body[key].as_array().unwrap().clone()
}

/// The sale is refused and nothing is saved; the error.
fn refused(rig: &mut Rig, sale: &SaleInput) -> Error {
    let before = rig.pos().held_documents().unwrap().len();
    let error = rig.pos().complete_sale(sale).expect_err("refused");
    assert_eq!(rig.pos().held_documents().unwrap().len(), before);
    error
}

fn assert_prescription_required(rig: &mut Rig, sale: &SaleInput, products: &[i64]) {
    let error = refused(rig, sale);
    assert!(error.to_string().starts_with("prescription_required: "));
    match error {
        Error::PrescriptionRequired { product_ids } => assert_eq!(product_ids, products),
        other => panic!("{other:?}"),
    }
}

#[test]
fn test_RX_1_acknowledgement_needed_and_sent() {
    let mut rig = rig();
    let pack = |rig: &mut Rig, id: i64| {
        let all = rig.pos().catalog().unwrap();
        all.into_iter().find(|p| p.product_id == id).unwrap()
    };
    assert_eq!(pack(&mut rig, TONIC).capture_level, "acknowledgement");
    assert!(!pack(&mut rig, TONIC).controlled);

    let unchecked = SaleInput {
        medicines_checked: false,
        ..sale(vec![line(PRODUCT_ID), line(TONIC)])
    };
    let error = refused(&mut rig, &unchecked);
    assert!(matches!(error, Error::MedicinesNotChecked));
    assert_eq!(error.to_string(), "medicines_not_checked");

    // The one tap covers every line that needs it; a line that needs nothing says so.
    let lines = lines_of(
        &mut rig,
        &sale(vec![line(PRODUCT_ID), line(TONIC), line(TONIC)]),
    );
    assert_eq!(lines[0]["rx"], json!({ "capture_level": "none" }));
    for l in &lines[1..] {
        assert_eq!(
            l["rx"],
            json!({ "capture_level": "acknowledgement", "acknowledged": true })
        );
    }

    // A bill where nothing needs it completes without the tap.
    let none = SaleInput {
        medicines_checked: false,
        ..sale(vec![line(PRODUCT_ID)])
    };
    lines_of(&mut rig, &none);

    // An item outside the catalog needs it too.
    let item = pharmica_pos::ProvisionalLineInput {
        name: Some("Loose balm".into()),
        quantity_base_units: 1,
        mrp_paisa: 500,
        ..Default::default()
    };
    let provisional = |checked| SaleInput {
        medicines_checked: checked,
        provisional_lines: vec![item.clone()],
        ..sale(vec![])
    };
    assert!(matches!(
        refused(&mut rig, &provisional(false)),
        Error::MedicinesNotChecked
    ));
    assert_eq!(
        lines_of(&mut rig, &provisional(true))[0]["rx"]["acknowledged"],
        json!(true)
    );
}

#[test]
fn test_RX_1_prescription_reference_needed_and_sent() {
    let mut rig = rig();
    let bill = |prescription| SaleInput {
        prescription,
        ..sale(vec![line(ANTIBIOTIC), line(PRODUCT_ID), line(DROPS)])
    };
    assert_prescription_required(&mut rig, &bill(None), &[ANTIBIOTIC, DROPS]);
    for incomplete in [
        PrescriptionInput {
            prescriber_name: "  ".into(),
            ..reference()
        },
        PrescriptionInput {
            prescription_number: "".into(),
            ..reference()
        },
    ] {
        assert_prescription_required(&mut rig, &bill(Some(incomplete)), &[ANTIBIOTIC, DROPS]);
    }

    let sent = json!({ "capture_level": "prescription_reference",
        "prescription_ref": { "prescriber_name": "Dr Saima Akhtar", "prescription_number": "OPD-4411" } });
    let lines = lines_of(&mut rig, &bill(Some(reference())));
    assert_eq!(lines[0]["rx"], sent);
    assert_eq!(lines[1]["rx"], json!({ "capture_level": "none" }));
    assert_eq!(lines[2]["rx"], sent);
    assert!(lines[0].get("dispensed_by_user_id").is_none());

    // A line with its own prescription uses that one.
    let own = PrescriptionInput {
        prescriber_name: "Dr Imran".into(),
        prescription_number: "2026-12-09".into(),
        ..Default::default()
    };
    let mut two = bill(Some(reference()));
    two.lines[2].prescription = Some(own);
    let lines = lines_of(&mut rig, &two);
    assert_eq!(lines[0]["rx"], sent);
    assert_eq!(
        lines[2]["rx"]["prescription_ref"],
        json!({ "prescriber_name": "Dr Imran", "prescription_number": "2026-12-09" })
    );
}

#[test]
fn test_RX_1_full_record_needed_and_sent_offline() {
    let mut rig = rig();
    rig.server.with(|s| s.online = false);
    let bill = |prescription| SaleInput {
        prescription,
        ..sale(vec![line(CONTROLLED), line(ANTIBIOTIC)])
    };

    // A reference is not enough for a controlled line.
    assert_prescription_required(&mut rig, &bill(Some(reference())), &[CONTROLLED]);
    let blank = |change: fn(&mut PrescriptionInput)| {
        let mut p = full();
        change(&mut p);
        p
    };
    for incomplete in [
        blank(|p| p.registration_number.clear()),
        blank(|p| p.patient_name.clear()),
        blank(|p| p.patient_address = " ".into()),
        blank(|p| p.directions.clear()),
        blank(|p| p.original_reference.clear()),
    ] {
        assert_prescription_required(&mut rig, &bill(Some(incomplete)), &[CONTROLLED]);
    }

    let lines = lines_of(&mut rig, &bill(Some(full())));
    let record = &lines[0]["rx"]["full_record"];
    assert_eq!(lines[0]["rx"]["capture_level"], json!("full_record"));
    assert_eq!(record["prescriber"]["kind"], json!("new"));
    assert_eq!(record["prescriber"]["name"], json!("Dr Saima Akhtar"));
    assert_eq!(
        record["prescriber"]["registration_number"],
        json!("12345-P")
    );
    assert_eq!(record["patient"]["name"], json!("Zubaida Khatoon"));
    assert_eq!(record["patient"]["address"], json!("14 Canal Road, Lahore"));
    assert_eq!(record["directions"], json!("One at night"));
    assert_eq!(record["original_reference"], json!("REG-88"));
    for person in ["prescriber", "patient"] {
        let uuid = record[person]["client_uuid"].as_str().unwrap();
        assert_eq!(uuid.len(), 36);
    }
    // The antibiotic on the same prescription carries its reference only, no patient.
    assert_eq!(
        lines[1]["rx"],
        json!({ "capture_level": "prescription_reference",
            "prescription_ref": { "prescriber_name": "Dr Saima Akhtar", "prescription_number": "OPD-4411" } })
    );
}

#[test]
fn test_RX_1_exchange_new_lines_need_the_capture() {
    let mut rig = rig();
    let bought = rig
        .pos()
        .complete_sale(&sale(vec![line(PRODUCT_ID)]))
        .unwrap();
    let line_id = rig
        .pos()
        .find_bill(&bought.receipt_number)
        .unwrap()
        .unwrap()
        .lines[0]
        .line_id
        .clone();
    let exchange = |prescription, medicines_checked| SaleInput {
        prescription,
        medicines_checked,
        exchange: Some(ExchangeCredit {
            receipt_number: bought.receipt_number.clone(),
            lines: vec![ReturnLineInput {
                original_line_id: line_id.clone(),
                quantity_base_units: 5,
            }],
        }),
        ..sale(vec![line(ANTIBIOTIC), line(TONIC)])
    };

    assert_prescription_required(&mut rig, &exchange(None, true), &[ANTIBIOTIC]);
    assert!(matches!(
        refused(&mut rig, &exchange(Some(reference()), false)),
        Error::MedicinesNotChecked
    ));
    let lines = lines_of(&mut rig, &exchange(Some(reference()), true));
    assert_eq!(
        lines[0]["rx"]["capture_level"],
        json!("prescription_reference")
    );
    assert_eq!(lines[1]["rx"]["acknowledged"], json!(true));
}

fn controlled_with(batch: Option<LineBatch>) -> SaleInput {
    SaleInput {
        prescription: Some(full()),
        ..sale(vec![SaleLineInput {
            batch,
            ..line(CONTROLLED)
        }])
    }
}

#[test]
fn test_SAF_4_controlled_product_always_asks_for_its_batch() {
    let mut rig = rig();
    let pack = rig
        .pos()
        .catalog()
        .unwrap()
        .into_iter()
        .find(|p| p.product_id == CONTROLLED)
        .unwrap();
    assert!(pack.controlled);
    assert!(pack.batch_question, "its only batch expires in 2028");

    for batch in [None, Some(LineBatch::NotListed)] {
        match refused(&mut rig, &controlled_with(batch)) {
            Error::BatchRequired { product_ids } => assert_eq!(product_ids, vec![CONTROLLED]),
            other => panic!("{other:?}"),
        }
    }
    let lines = lines_of(
        &mut rig,
        &controlled_with(Some(LineBatch::Picked { batch_id: 1 })),
    );
    assert_eq!(lines[0]["batch_source"], json!("picked"));
}

#[test]
fn test_SAF_4_typed_batch_from_the_pack() {
    let mut rig = rig();
    let typed = |number: &str, expiry: &str| {
        controlled_with(Some(LineBatch::Typed {
            number: number.into(),
            expiry: expiry.into(),
        }))
    };

    let lines = lines_of(&mut rig, &typed(" N-9 ", "2027-03-31"));
    assert_eq!(lines[0]["batch_source"], json!("picked"));
    assert_eq!(
        lines[0]["batch"],
        json!({ "number": "N-9", "expiry": "2027-03-31" })
    );
    // A batch the counter knows is sent as that batch.
    let lines = lines_of(&mut rig, &typed("X-1", "2028-06-30"));
    assert_eq!(lines[0]["batch"], json!({ "batch_id": 1 }));

    assert!(matches!(
        refused(&mut rig, &typed("N-9", "2020-01-31")),
        Error::ExpiredBatch { .. }
    ));
    assert!(matches!(
        refused(&mut rig, &typed("bad-1", "2027-03-31")),
        Error::RecalledBatch { .. }
    ));
    for (number, expiry) in [(" ", "2027-03-31"), ("N-9", "03/2027")] {
        assert!(matches!(
            refused(&mut rig, &typed(number, expiry)),
            Error::Invalid(_)
        ));
    }

    // Only a controlled product takes a typed batch.
    let other = sale(vec![SaleLineInput {
        batch: Some(LineBatch::Typed {
            number: "N-9".into(),
            expiry: "2027-03-31".into(),
        }),
        ..line(PRODUCT_ID)
    }]);
    assert!(matches!(refused(&mut rig, &other), Error::Invalid(_)));
}

#[test]
fn test_PRM_3_dispensed_by_signed_in_user_or_a_user_with_their_pin() {
    let mut rig = rig();
    rig.server.with(|s| s.online = false);
    let by = |user| SaleInput {
        dispensed_by_user_id: user,
        ..controlled_with(Some(LineBatch::Picked { batch_id: 1 }))
    };
    let dispenser = |rig: &mut Rig, sale: &SaleInput| {
        lines_of(rig, sale)[0]["dispensed_by_user_id"]
            .as_i64()
            .unwrap()
    };

    assert_eq!(dispenser(&mut rig, &by(None)), CASHIER_USER_ID);
    assert_eq!(
        dispenser(&mut rig, &by(Some(CASHIER_USER_ID))),
        CASHIER_USER_ID
    );
    // Another user is not named without their PIN.
    assert!(matches!(
        refused(&mut rig, &by(Some(MANAGER_USER_ID))),
        Error::Forbidden(_)
    ));
    assert!(rig
        .pos()
        .confirm_dispenser(MANAGER_USER_ID, "0000")
        .is_err());
    assert!(refused(&mut rig, &by(Some(MANAGER_USER_ID)))
        .to_string()
        .starts_with("not allowed"));

    rig.pos()
        .confirm_dispenser(MANAGER_USER_ID, MANAGER_PIN)
        .expect("the right PIN");
    assert_eq!(
        rig.pos().current_user_id().unwrap(),
        Some(CASHIER_USER_ID),
        "the cashier stays signed in"
    );
    assert_eq!(
        dispenser(&mut rig, &by(Some(MANAGER_USER_ID))),
        MANAGER_USER_ID
    );
    // One PIN, one bill.
    refused(&mut rig, &by(Some(MANAGER_USER_ID)));

    // Locking forgets it, and a locked counter takes no dispenser.
    rig.pos()
        .confirm_dispenser(MANAGER_USER_ID, MANAGER_PIN)
        .unwrap();
    rig.pos().lock().unwrap();
    assert!(matches!(
        rig.pos().confirm_dispenser(MANAGER_USER_ID, MANAGER_PIN),
        Err(Error::Locked)
    ));
    rig.unlock_as(CASHIER_USER_ID, PIN);
    refused(&mut rig, &by(Some(MANAGER_USER_ID)));

    // Wrong PINs count with the lock's: after 5 every attempt waits (SYN-7).
    for _ in 0..5 {
        assert!(rig
            .pos()
            .confirm_dispenser(MANAGER_USER_ID, "0000")
            .is_err());
    }
    let error = rig
        .pos()
        .confirm_dispenser(MANAGER_USER_ID, MANAGER_PIN)
        .unwrap_err();
    assert!(error.to_string().contains("too many wrong PINs"));
    rig.advance(Duration::from_secs(61));
    rig.pos()
        .confirm_dispenser(MANAGER_USER_ID, MANAGER_PIN)
        .expect("after the wait");
}

#[test]
fn test_RX_4_prescribers_searched_offline() {
    let mut rig = rig();
    rig.server.with(|s| s.online = false);
    let search = |rig: &mut Rig, query: &str| -> Vec<(String, String)> {
        rig.pos()
            .search_prescribers(query)
            .unwrap()
            .into_iter()
            .map(|p| (p.name, p.registration_number))
            .collect()
    };
    let saima = ("Dr Saima Akhtar".to_string(), "12345-P".to_string());
    let imran = ("Dr Imran Qureshi".to_string(), "777-N".to_string());
    assert_eq!(search(&mut rig, "saima"), vec![saima.clone()]);
    assert_eq!(search(&mut rig, "777-n"), vec![imran.clone()]);
    assert_eq!(search(&mut rig, "dr "), vec![imran.clone(), saima]);
    assert!(search(&mut rig, "%").is_empty());
    assert!(search(&mut rig, " ").is_empty(), "never the whole list");

    // A full pull replaces the list.
    rig.server.with(|s| {
        s.online = true;
        s.changes["prescribers"] =
            json!([{ "id": 2, "name": "Dr Imran Q", "registration_number": "777-N" }]);
    });
    rig.pos().sync().unwrap();
    assert_eq!(
        search(&mut rig, "777"),
        vec![("Dr Imran Q".to_string(), "777-N".to_string())]
    );
}

#[test]
fn test_SAF_5_patient_not_on_receipt_or_bill() {
    let mut rig = rig();
    let done = rig
        .pos()
        .complete_sale(&controlled_with(Some(LineBatch::Picked { batch_id: 1 })))
        .unwrap();
    rig.pos().reprint(&done.doc_id).unwrap();

    let printed = rig.printer.printed();
    assert_eq!(printed.len(), 2, "the receipt and its reprint");
    let bill = format!(
        "{:?} {:?} {:?}",
        rig.pos().bill_detail(&done.doc_id).unwrap(),
        rig.pos().bills().unwrap(),
        rig.pos().find_bill(&done.receipt_number).unwrap()
    );
    for hidden in ["Zubaida", "Canal Road", "One at night", "Saima", "REG-88"] {
        for receipt in &printed {
            assert!(!contains(receipt, hidden.as_bytes()), "{hidden} printed");
        }
        assert!(!bill.contains(hidden), "{hidden} on the bill screens");
    }
}
