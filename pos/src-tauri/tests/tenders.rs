//! ACC-4 tenders, pay-outs and cash rounding, ACC-1 udhaar against the cached credit limit and
//! SYN-5 credit_limits from /sync/state on the shell (sale.schema.json tenders, customer,
//! cash_rounding_paisa; payout.schema.json; sync-api.yaml CreditLimitItem; SYN-1; Q-008, Q-021,
//! Q-063, Q-066).
#![allow(non_snake_case)]

mod support;

use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use pharmica_pos::{CustomerInput, Error, PayoutInput, SaleInput};
use serde_json::{json, Value};
use support::*;

const CUSTOMER_ID: i64 = 42;

fn verifies(public_key: &[u8], bytes: &[u8], signature: &[u8]) -> bool {
    let key = VerifyingKey::from_bytes(public_key.try_into().expect("32-byte public key")).unwrap();
    let signature = Signature::from_slice(signature).expect("64-byte signature");
    key.verify(bytes, &signature).is_ok()
}

fn existing(customer_id: i64) -> Option<CustomerInput> {
    Some(CustomerInput::Existing { customer_id })
}

fn new_customer(client_uuid: &str) -> Option<CustomerInput> {
    Some(CustomerInput::New {
        client_uuid: client_uuid.to_string(),
        name: "Ayesha".to_string(),
        phone: "03001234567".to_string(),
    })
}

/// The sale is refused, and a refusal saves nothing: no new document and no sequence used.
fn assert_refused(rig: &mut Rig, sale: &SaleInput, why: &str) {
    let held_before = rig.pos().held_documents().unwrap().len();
    match rig.pos().complete_sale(sale) {
        Err(Error::Invalid(_)) => {}
        other => panic!("{why}: expected Error::Invalid, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held_before,
        "{why}"
    );
}

/// Offline, with customer credit limits pulled earlier (customer_id, limit, balance).
fn offline_rig_with_limits(limits: &[(i64, i64, i64)]) -> Rig {
    let mut rig = Rig::ready();
    serve_credit_limits(&rig.server, limits);
    rig.pos().sync().expect("pull credit limits");
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();
    rig
}

#[test]
fn test_ACC_4_payout_document_signed_and_saved_offline() {
    let mut rig = Rig::ready();
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();
    let requests_before = rig.server.request_count();
    let shift = rig.pos().open_shift(10_000).unwrap();

    let done = rig
        .pos()
        .record_payout(&PayoutInput {
            cashier_user_id: CASHIER_USER_ID,
            amount_paisa: 2_500,
            reason: "supplier".to_string(),
            note: Some("Milk delivery".to_string()),
        })
        .expect("a pay-out is recorded offline");

    assert_eq!(
        rig.server.request_count(),
        requests_before,
        "no server needed"
    );
    assert_eq!(done.shift_id, shift.shift_id);
    rig.reopen();
    let held = rig.pos().held_documents().unwrap();
    assert_eq!(held.len(), 1);
    let saved = &held[0];
    assert_eq!(saved.doc_id, done.doc_id);
    assert!(!saved.acknowledged);
    assert!(verifies(
        &registered_public_key(&rig.server),
        &saved.bytes,
        &saved.signature
    ));

    let doc: Value = serde_json::from_slice(&saved.bytes).unwrap();
    assert_eq!(doc["doc_type"], json!("payout"));
    assert_eq!(doc["schema_version"], json!(1));
    assert_eq!(doc["device_sequence"], json!(1));
    assert_eq!(done.device_sequence, 1);
    assert_eq!(doc["receipt_number"], json!("B2-W3-E2-000001"));
    assert_eq!(done.receipt_number, "B2-W3-E2-000001");
    assert_eq!(doc["captured_offline"], json!(true));
    assert_eq!(doc["shift_id"], json!(shift.shift_id));
    let body = doc["body"].as_object().unwrap();
    assert_eq!(body["cashier_user_id"], json!(CASHIER_USER_ID));
    assert_eq!(body["amount_paisa"], json!(2_500));
    assert_eq!(body["reason"], json!("supplier"));
    assert_eq!(body["note"], json!("Milk delivery"));
    // No approval in R1 (Q-063): approval_id is null or absent.
    assert!(body.get("approval_id").is_none_or(Value::is_null));
    for key in body.keys() {
        assert!(
            [
                "cashier_user_id",
                "amount_paisa",
                "reason",
                "note",
                "approval_id"
            ]
            .contains(&key.as_str()),
            "{key} is not in payout.schema.json"
        );
    }

    // Without a note there is no note field (minLength 1); a zero amount is refused.
    let plain = rig
        .pos()
        .record_payout(&PayoutInput {
            cashier_user_id: CASHIER_USER_ID,
            amount_paisa: 100,
            reason: "owner_drawing".to_string(),
            note: None,
        })
        .unwrap();
    assert!(held_document(rig.pos(), &plain.doc_id)["body"]
        .get("note")
        .is_none());
    for (amount, reason) in [(0, "expense"), (-5, "expense"), (100, "tea")] {
        let refused = rig.pos().record_payout(&PayoutInput {
            cashier_user_id: CASHIER_USER_ID,
            amount_paisa: amount,
            reason: reason.to_string(),
            note: None,
        });
        assert!(
            matches!(refused, Err(Error::Invalid(_))),
            "{amount} {reason}"
        );
    }
    assert_eq!(rig.pos().held_documents().unwrap().len(), 2);

    // Synced like a sale, with doc_type payout in clear text.
    rig.server.with(|s| s.online = true);
    rig.pos().sync().unwrap();
    let types = sent_doc_types(&rig.server.requests());
    assert_eq!(types.get(&done.doc_id).map(String::as_str), Some("payout"));
}

#[test]
fn test_ACC_4_sale_records_split_tenders_with_references() {
    let mut rig = Rig::ready();
    // Non-cash tenders are recorded offline too.
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();

    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            10,
            vec![
                tender("cash", 300, None),
                tender("card", 250, Some("CARD-4471")),
                tender("jazzcash", 150, Some("JC-1")),
                tender("easypaisa", 100, Some("EP-1")),
                tender("raast", 200, Some("RA-1")),
            ],
            None,
        ))
        .expect("a split-tender sale offline");

    let doc = held_document(rig.pos(), &sale.doc_id);
    assert_eq!(doc["captured_offline"], json!(true));
    assert_eq!(doc["body"]["total_paisa"], json!(1_000));
    assert_eq!(
        doc["body"]["tenders"],
        json!([
            { "method": "cash", "amount_paisa": 300 },
            { "method": "card", "amount_paisa": 250, "reference": "CARD-4471" },
            { "method": "jazzcash", "amount_paisa": 150, "reference": "JC-1" },
            { "method": "easypaisa", "amount_paisa": 100, "reference": "EP-1" },
            { "method": "raast", "amount_paisa": 200, "reference": "RA-1" }
        ]),
        "tenders as entered, a reference only on non-cash tenders"
    );

    // With no tenders entered, the whole bill is cash (as in slice 4).
    let plain = rig.sell(3);
    assert_eq!(
        held_document(rig.pos(), &plain.doc_id)["body"]["tenders"],
        json!([{ "method": "cash", "amount_paisa": 300 }])
    );
}

#[test]
fn test_ACC_4_non_cash_tender_without_reference_refused() {
    let mut rig = Rig::ready();

    for method in ["card", "jazzcash", "easypaisa", "raast"] {
        for reference in [None, Some("")] {
            assert_refused(
                &mut rig,
                &tendered_sale(
                    3,
                    vec![tender("cash", 100, None), tender(method, 200, reference)],
                    None,
                ),
                &format!("{method} with reference {reference:?}"),
            );
        }
    }
    // An unknown method is refused as well.
    assert_refused(
        &mut rig,
        &tendered_sale(3, vec![tender("cheque", 300, Some("CHQ-1"))], None),
        "cheque",
    );
    assert!(rig.pos().held_documents().unwrap().is_empty());

    // The same tender with a reference completes, and the sequence has no gap.
    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            3,
            vec![
                tender("cash", 100, None),
                tender("card", 200, Some("CARD-9")),
            ],
            None,
        ))
        .unwrap();
    assert_eq!(sale.device_sequence, 1);
}

#[test]
fn test_ACC_4_cash_rounding_recorded_on_bill() {
    let mut rig = Rig::ready();
    // A pack of 10 at Rs 10.06: 3 units are 301 paisa, rounded down by 1 to a bill of 300.
    rig.server
        .with(|s| s.changes["packs"][0]["reference_mrp_paisa"] = json!(1006));
    rig.pos().sync().unwrap();

    let sale = rig
        .pos()
        .complete_sale(&SaleInput {
            cash_rounding_paisa: -1,
            ..tendered_sale(3, vec![tender("cash", 300, None)], None)
        })
        .unwrap();

    let body = held_document(rig.pos(), &sale.doc_id)["body"].clone();
    assert_eq!(body["lines"][0]["line_amount_paisa"], json!(301));
    assert_eq!(body["cash_rounding_paisa"], json!(-1));
    assert_eq!(body["total_paisa"], json!(300));
    assert_eq!(sale.total_paisa, 300);
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 300 }])
    );

    // The receipt shows why its lines and its total differ.
    assert!(contains(
        rig.printer.printed().last().unwrap(),
        b"ROUNDING  -Rs 0.01"
    ));

    // Rounded down, by less than a rupee, and only with cash (Q-268).
    for (rounding, tenders) in [
        (1, vec![tender("cash", 302, None)]),
        (-100, vec![tender("cash", 201, None)]),
        (-1, vec![tender("card", 300, Some("A-1"))]),
    ] {
        let refused = rig.pos().complete_sale(&SaleInput {
            cash_rounding_paisa: rounding,
            ..tendered_sale(3, tenders, None)
        });
        assert!(
            matches!(refused, Err(Error::Invalid(_))),
            "{rounding}: {refused:?}"
        );
    }

    // A bill without rounding records 0.
    let plain = rig.sell(2);
    assert_eq!(
        held_document(rig.pos(), &plain.doc_id)["body"]["cash_rounding_paisa"],
        json!(0)
    );
}

#[test]
fn test_ACC_1_udhaar_requires_customer() {
    let mut rig = offline_rig_with_limits(&[(CUSTOMER_ID, 100_000, 0)]);

    assert_refused(
        &mut rig,
        &tendered_sale(
            3,
            vec![tender("cash", 100, None), tender("udhaar", 200, None)],
            None,
        ),
        "udhaar without a customer",
    );

    // With a customer it completes, and the customer travels in the sale.
    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            3,
            vec![tender("cash", 100, None), tender("udhaar", 200, None)],
            existing(CUSTOMER_ID),
        ))
        .unwrap();
    let body = held_document(rig.pos(), &sale.doc_id)["body"].clone();
    assert_eq!(
        body["customer"],
        json!({ "kind": "existing", "customer_id": CUSTOMER_ID })
    );
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 100 }, { "method": "udhaar", "amount_paisa": 200 }])
    );
    assert_eq!(sale.device_sequence, 1);
}

#[test]
fn test_ACC_1_udhaar_refused_beyond_cached_credit_limit() {
    // Limit Rs 50, Rs 10 already owed: at most 4,000 paisa more on credit.
    let mut rig = offline_rig_with_limits(&[(CUSTOMER_ID, 5_000, 1_000)]);

    assert_refused(
        &mut rig,
        &tendered_sale(
            41,
            vec![tender("udhaar", 4_001, None), tender("cash", 99, None)],
            existing(CUSTOMER_ID),
        ),
        "1,000 + 4,001 is over the limit of 5,000",
    );

    // Up to the limit exactly is allowed.
    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            40,
            vec![tender("udhaar", 4_000, None)],
            existing(CUSTOMER_ID),
        ))
        .expect("1,000 + 4,000 is within the limit");
    assert_eq!(
        held_document(rig.pos(), &sale.doc_id)["body"]["tenders"],
        json!([{ "method": "udhaar", "amount_paisa": 4_000 }])
    );

    // A customer the device has no credit limit for gets no credit offline.
    assert_refused(
        &mut rig,
        &tendered_sale(
            1,
            vec![tender("udhaar", 100, None)],
            existing(CUSTOMER_ID + 1),
        ),
        "no cached credit limit",
    );
}

#[test]
fn test_ACC_1_new_offline_customer_has_zero_limit() {
    let mut rig = offline_rig_with_limits(&[(CUSTOMER_ID, 100_000, 0)]);
    let client_uuid = uuid::Uuid::now_v7().to_string();

    assert_refused(
        &mut rig,
        &tendered_sale(
            1,
            vec![tender("udhaar", 1, None), tender("cash", 99, None)],
            new_customer(&client_uuid),
        ),
        "a new customer has a credit limit of 0 (Q-008)",
    );

    // The new customer can still buy for cash; it travels inline with its client UUID.
    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            new_customer(&client_uuid),
        ))
        .unwrap();
    assert_eq!(
        held_document(rig.pos(), &sale.doc_id)["body"]["customer"],
        json!({ "kind": "new", "client_uuid": client_uuid, "name": "Ayesha", "phone": "03001234567" })
    );
}

#[test]
fn test_SYN_5_credit_limits_applied_from_state_pull() {
    let mut rig = Rig::ready();

    // Before the device knows the customer's limit, no credit is given.
    assert_refused(
        &mut rig,
        &tendered_sale(1, vec![tender("udhaar", 100, None)], existing(CUSTOMER_ID)),
        "no credit limit pulled yet",
    );

    // A pull brings limit Rs 50 with Rs 10 owed.
    serve_credit_limits(&rig.server, &[(CUSTOMER_ID, 5_000, 1_000)]);
    rig.pos().sync().unwrap();
    assert_refused(
        &mut rig,
        &tendered_sale(
            41,
            vec![tender("udhaar", 4_100, None)],
            existing(CUSTOMER_ID),
        ),
        "1,000 + 4,100 is over 5,000",
    );
    let first = rig
        .pos()
        .complete_sale(&tendered_sale(
            40,
            vec![tender("udhaar", 4_000, None)],
            existing(CUSTOMER_ID),
        ))
        .unwrap();

    // The server posts that sale and later sends the new balance (4,500 owed after a payment
    // elsewhere) with the sale posted through; the device applies it.
    serve_credit_limits(&rig.server, &[(CUSTOMER_ID, 5_000, 4_500)]);
    rig.server.with(|s| {
        s.posted_through = json!([{ "device_id": DEVICE_ID, "install_epoch": 2, "device_sequence": first.device_sequence }])
    });
    rig.pos().sync().unwrap();
    assert_refused(
        &mut rig,
        &tendered_sale(
            6,
            vec![tender("udhaar", 501, None), tender("cash", 99, None)],
            existing(CUSTOMER_ID),
        ),
        "4,500 + 501 is over 5,000",
    );
    rig.pos()
        .complete_sale(&tendered_sale(
            5,
            vec![tender("udhaar", 500, None)],
            existing(CUSTOMER_ID),
        ))
        .expect("4,500 + 500 is within the limit");

    // A raised limit arrives with the next pull and is applied too.
    serve_credit_limits(&rig.server, &[(CUSTOMER_ID, 20_000, 5_000)]);
    rig.server.with(|s| {
        s.posted_through =
            json!([{ "device_id": DEVICE_ID, "install_epoch": 2, "device_sequence": 2 }])
    });
    rig.pos().sync().unwrap();
    rig.pos()
        .complete_sale(&tendered_sale(
            150,
            vec![tender("udhaar", 15_000, None)],
            existing(CUSTOMER_ID),
        ))
        .expect("5,000 + 15,000 is within the raised limit");
}
