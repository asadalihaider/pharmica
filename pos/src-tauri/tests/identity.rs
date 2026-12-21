//! SYN-3: registration, install epochs, device sequence and receipt numbers
//! (sync-api.yaml RegisterRequest and RegisterResponse; envelope.md; sale.schema.json; Q-049).
#![allow(non_snake_case)]

mod support;

use ed25519_dalek::{Signature, SigningKey, Verifier, VerifyingKey};
use serde_json::{json, Value};
use support::*;

fn verifies(public_key: &[u8], bytes: &[u8], signature: &[u8]) -> bool {
    let key = VerifyingKey::from_bytes(public_key.try_into().expect("32-byte public key")).unwrap();
    let signature = Signature::from_slice(signature).expect("64-byte signature");
    key.verify(bytes, &signature).is_ok()
}

fn document(bytes: &[u8]) -> Value {
    serde_json::from_slice(bytes).expect("document bytes are JSON")
}

fn is_uuid(text: &str) -> bool {
    let parts: Vec<&str> = text.split('-').collect();
    parts.iter().map(|p| p.len()).collect::<Vec<_>>() == vec![8, 4, 4, 4, 12]
        && parts.iter().all(|p| {
            p.chars()
                .all(|c| c.is_ascii_digit() || ('a'..='f').contains(&c))
        })
}

#[test]
fn test_SYN_3_registration_stores_identity_and_device_key() {
    let mut rig = Rig::fresh();

    let identity = rig.pos().register("ABCD2345").expect("register");

    assert_eq!(identity.device_id, DEVICE_ID);
    assert_eq!(identity.branch_code, "B2");
    assert_eq!(identity.device_code, "W3");
    assert_eq!(identity.install_epoch, 2);
    assert_eq!(
        identity.device_token,
        "1.Zm9yLXRlc3RzLW9ubHktbm90LWEtcmVhbC10b2tlbi0xMjM0NTY3OA"
    );

    // The request carries only the code and a 32-byte Ed25519 public key, with no token.
    let requests = rig.server.requests();
    assert_eq!(requests.len(), 1);
    let request = &requests[0];
    assert_eq!(request.method, "POST");
    assert!(request.path.ends_with("/devices/register"));
    assert_eq!(request.bearer, None);
    let body: Value = serde_json::from_slice(request.body.as_deref().unwrap()).unwrap();
    assert_eq!(body.as_object().unwrap().len(), 2);
    assert_eq!(body["enrolment_code"], json!("ABCD2345"));
    let public_key = unb64url(body["public_key"].as_str().unwrap());
    assert_eq!(public_key.len(), 32);

    // The private key is in secure storage, next to the database key.
    let private = rig
        .keys
        .snapshot()
        .into_iter()
        .filter(|(_, secret)| secret != &rig.db_key)
        .find(|(_, secret)| {
            secret.len() >= 32
                && SigningKey::from_bytes(secret[..32].try_into().unwrap())
                    .verifying_key()
                    .to_bytes()
                    .as_slice()
                    == public_key.as_slice()
        });
    let (_, private) = private.expect("the device's Ed25519 private key is in the key store");
    rig.pos = None;
    assert!(
        !contains(&rig.dir.all_bytes(), &private[..32]),
        "the private key is not on disk"
    );

    // The identity survives a restart.
    rig.reopen();
    let stored = rig.pos().identity().unwrap().expect("identity stored");
    assert_eq!(
        (
            stored.device_id,
            stored.branch_code.as_str(),
            stored.device_code.as_str(),
            stored.install_epoch
        ),
        (DEVICE_ID, "B2", "W3", 2)
    );
    assert_eq!(stored.device_token, identity.device_token);
}

#[test]
fn test_SYN_3_receipt_number_is_branch_device_epoch_sequence() {
    let mut rig = Rig::ready();

    let first = rig.sell(1);
    let second = rig.sell(2);

    assert_eq!(first.receipt_number, "B2-W3-E2-000001");
    assert_eq!(second.receipt_number, "B2-W3-E2-000002");

    let held = rig.pos().held_documents().unwrap();
    let numbers: Vec<_> = held.iter().map(|d| d.receipt_number.clone()).collect();
    assert_eq!(numbers, vec!["B2-W3-E2-000001", "B2-W3-E2-000002"]);
    for d in &held {
        assert_eq!(
            document(&d.bytes)["receipt_number"],
            json!(d.receipt_number)
        );
    }

    let printed = rig.printer.printed();
    assert!(contains(&printed[0], b"B2-W3-E2-000001"));
    assert!(contains(&printed[1], b"B2-W3-E2-000002"));
}

#[test]
fn test_SYN_3_sequence_starts_at_1_and_has_no_gaps() {
    let mut rig = Rig::ready();

    let mut sequences = Vec::new();
    for i in 0..5 {
        // A print failure in the middle does not skip a number.
        rig.printer
            .fail_with(if i == 2 { Some("jam") } else { None });
        sequences.push(rig.sell(1).device_sequence);
    }
    assert_eq!(sequences, vec![1, 2, 3, 4, 5]);

    let held: Vec<i64> = rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .map(|d| d.device_sequence)
        .collect();
    assert_eq!(held, vec![1, 2, 3, 4, 5]);

    // The sequence continues after a restart.
    rig.reopen();
    rig.printer.fail_with(None);
    let next = rig.sell(1);
    assert_eq!(next.device_sequence, 6);
    assert_eq!(next.receipt_number, "B2-W3-E2-000006");
    assert_eq!(
        document(&rig.pos().held_documents().unwrap()[5].bytes)["device_sequence"],
        json!(6)
    );
}

#[test]
fn test_SYN_3_sequence_restarts_at_1_for_new_epoch() {
    let mut rig = Rig::fresh();
    rig.server
        .with(|s| s.register_reply["install_epoch"] = json!(1));
    rig.pos().register("ABCD2345").unwrap();
    rig.pos().sync().unwrap();
    // The shell opens locked (Q-085); the synced cashier unlocks it.
    rig.unlock_if_possible();
    let first_key = registered_public_key(&rig.server);
    rig.sell(1);
    rig.sell(1);

    // A restore: the same disk re-enrols with a bound code and gets epoch 2 for the same device.
    rig.server
        .with(|s| s.register_reply["install_epoch"] = json!(2));
    let identity = rig.pos().register("WXYZ6789").expect("re-register");
    assert_eq!(
        (
            identity.device_id,
            identity.device_code.as_str(),
            identity.install_epoch
        ),
        (DEVICE_ID, "W3", 2)
    );
    let second_key = registered_public_key(&rig.server);
    assert_ne!(first_key, second_key, "each install generates a new key");

    rig.unlock_if_possible();
    let sale = rig.sell(1);
    assert_eq!(sale.device_sequence, 1);
    assert_eq!(sale.receipt_number, "B2-W3-E2-000001");

    let held = rig.pos().held_documents().unwrap();
    let keys: Vec<(i64, i64, String)> = held
        .iter()
        .map(|d| (d.install_epoch, d.device_sequence, d.receipt_number.clone()))
        .collect();
    assert_eq!(
        keys,
        vec![
            (1, 1, "B2-W3-E1-000001".to_string()),
            (1, 2, "B2-W3-E1-000002".to_string()),
            (2, 1, "B2-W3-E2-000001".to_string()),
        ]
    );

    // Each document stays signed by its own epoch's key.
    for d in &held {
        let key = if d.install_epoch == 1 {
            &first_key
        } else {
            &second_key
        };
        assert!(verifies(key, &d.bytes, &d.signature));
        assert_eq!(document(&d.bytes)["install_epoch"], json!(d.install_epoch));
    }
}

#[test]
fn test_SYN_3_envelope_fields_and_signature_match_contract() {
    let mut rig = Rig::ready();
    let public_key = registered_public_key(&rig.server);

    let sale = rig.sell(3);

    let held = rig.pos().held_documents().unwrap();
    assert_eq!(held.len(), 1);
    let d = &held[0];
    assert_eq!(d.signature.len(), 64);
    assert!(
        verifies(&public_key, &d.bytes, &d.signature),
        "Ed25519 over the exact bytes"
    );

    let doc = document(&d.bytes);
    let mut keys: Vec<&str> = doc
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    keys.sort();
    assert_eq!(
        keys,
        vec![
            "body",
            "business_date",
            "captured_offline",
            "device_sequence",
            "doc_id",
            "doc_type",
            "install_epoch",
            "occurred_at",
            "receipt_number",
            "schema_version",
            "shift_id"
        ]
    );
    let doc_id = doc["doc_id"].as_str().unwrap();
    assert!(
        is_uuid(doc_id) && doc_id.as_bytes()[14] == b'7',
        "UUIDv7: {doc_id}"
    );
    assert_eq!(doc_id, sale.doc_id);
    assert_eq!(doc["doc_type"], json!("sale"));
    assert_eq!(
        doc["schema_version"],
        json!(2),
        "sale.v2.schema.json since slice 21 (Q-198)"
    );
    assert_eq!(doc["install_epoch"], json!(2));
    assert_eq!(doc["device_sequence"], json!(1));
    assert_eq!(doc["receipt_number"], json!("B2-W3-E2-000001"));
    assert!(doc["captured_offline"].is_boolean());
    let occurred_at = doc["occurred_at"].as_str().unwrap();
    assert!(
        occurred_at.len() >= 25 && occurred_at.as_bytes()[10] == b'T',
        "{occurred_at}"
    );
    let offset = &occurred_at[occurred_at.len() - 6..];
    assert!(
        occurred_at.ends_with('Z')
            || (offset.starts_with(['+', '-']) && offset.as_bytes()[3] == b':'),
        "RFC 3339 with offset: {occurred_at}"
    );
    let business_date = doc["business_date"].as_str().unwrap();
    assert_eq!(business_date.len(), 10);
    assert_eq!(&business_date[4..5], "-");
    assert!(business_date.starts_with("20"));
    assert!(is_uuid(doc["shift_id"].as_str().unwrap()));

    // Body per sale.v2.schema.json: integer paisa and base units, cash tender of the total.
    let body = &doc["body"];
    assert_eq!(body["cashier_user_id"], json!(CASHIER_USER_ID));
    assert_eq!(body["lines"].as_array().unwrap().len(), 1);
    let line = &body["lines"][0];
    assert!(is_uuid(line["line_id"].as_str().unwrap()));
    assert_eq!(
        line["item"],
        json!({ "kind": "product", "product_id": PRODUCT_ID, "pack_id": PACK_ID, "conversion_version": 1 })
    );
    assert_eq!(line["quantity_base_units"], json!(3));
    assert_eq!(line["pack_units"], json!(10));
    assert_eq!(line["pack_mrp_paisa"], json!(1000));
    assert_eq!(line["pack_price_paisa"], json!(1000));
    assert_eq!(line["line_amount_paisa"], json!(300));
    assert_eq!(line["discount_paisa"], json!(0));
    assert_eq!(line["batch_source"], json!("unconfirmed"));
    assert_eq!(
        line["tax_treatment"],
        json!({ "profile": "unregistered_retailer", "output_tax_paisa": 0 })
    );
    assert_eq!(line["rx"], json!({ "capture_level": "none" }));
    assert_eq!(line["approval_ref"], Value::Null, "no stock override");
    assert_eq!(
        body["tenders"],
        json!([{ "method": "cash", "amount_paisa": 300 }])
    );
    assert_eq!(body["cash_rounding_paisa"], json!(0));
    assert_eq!(body["total_paisa"], json!(300));
    assert_eq!(sale.total_paisa, 300);
    for key in [
        "tenant_id",
        "legal_entity_id",
        "branch_id",
        "device_id",
        "posted_at",
    ] {
        assert!(
            doc.get(key).is_none() && body.get(key).is_none(),
            "{key} is never sent"
        );
    }

    // The transport item repeats the key fields in clear text next to the exact bytes.
    rig.pos().sync().unwrap();
    let request = rig
        .server
        .requests()
        .into_iter()
        .find(|r| r.path.ends_with("/sync/documents"))
        .expect("documents sent");
    assert_eq!(request.method, "POST");
    assert_eq!(
        request.bearer.as_deref(),
        Some("1.Zm9yLXRlc3RzLW9ubHktbm90LWEtcmVhbC10b2tlbi0xMjM0NTY3OA")
    );
    let batch: Value = serde_json::from_slice(request.body.as_deref().unwrap()).unwrap();
    let item = &batch["documents"][0];
    let mut item_keys: Vec<&str> = item
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    item_keys.sort();
    assert_eq!(
        item_keys,
        vec![
            "bytes",
            "device_sequence",
            "doc_id",
            "doc_type",
            "install_epoch",
            "schema_version",
            "signature"
        ]
    );
    for key in [
        "doc_id",
        "doc_type",
        "schema_version",
        "install_epoch",
        "device_sequence",
    ] {
        assert_eq!(item[key], doc[key], "clear-text {key}");
    }
    assert_eq!(unb64url(item["bytes"].as_str().unwrap()), d.bytes);
    assert_eq!(unb64url(item["signature"].as_str().unwrap()), d.signature);
    assert!(
        !item["bytes"].as_str().unwrap().contains(['+', '/', '=']),
        "base64url without padding"
    );
}
