//! Slice 10: one customer per phone and a name on the bill, on the shell (ACC-1; Q-128, Q-149,
//! Q-150; sync-api.yaml CreditLimitItem; sale.schema.json `customer`, `bill_name`).
//!
//! API under test (existing unless marked new):
//! - `Pos::create_customer`, `Pos::search_customers`, `Pos::complete_sale`, `Pos::sync`.
//! - Linking by phone (Q-149): a customer created offline whose phone already belonged to a
//!   customer on the server never arrives in `credit_limits` with its `client_uuid` (the server
//!   posted its sales against the existing customer). When a pull brings a `credit_limits` item
//!   whose `phone` has the same digits as the phone of a local customer created offline (spaces,
//!   dashes and other non-digits ignored on both sides), the shell links that local customer to
//!   the item's `customer_id`, exactly as it does by `client_uuid`: search shows it once, as the
//!   existing customer with the server's name, limit and balance, and every later sale sends kind
//!   `existing`, also through a held-over `CustomerInput::New` reference.
//! - New: `SaleInput` gains `bill_name: Option<String>` (None: no bill name). It is sent in the
//!   sale body as `bill_name` (sale.schema.json: 1 to 80 characters; a longer one is refused with
//!   `Error::Invalid` and nothing is saved or printed) and printed on the receipt. With None the
//!   body has no `bill_name`.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{CustomerInput, CustomerSummary, Error, SaleInput};
use serde_json::{json, Value};
use support::*;

const BILAL: i64 = 42;
const IMRAN_ON_SERVER: i64 = 90;

fn synced_customers() -> Vec<Value> {
    vec![credit_limit_item(
        BILAL,
        "Bilal Ahmed",
        Some("03211234567"),
        None,
        5_000,
        1_000,
    )]
}

fn offline_rig_with(customers: Vec<Value>) -> Rig {
    let mut rig = Rig::ready();
    serve_customers(&rig.server, customers);
    rig.pos().sync().expect("pull customers");
    go_offline(&mut rig);
    rig
}

fn go_offline(rig: &mut Rig) {
    rig.server.with(|s| s.online = false);
    let _ = rig.pos().sync();
}

fn go_online(rig: &mut Rig) {
    rig.server.with(|s| s.online = true);
}

fn search(rig: &mut Rig, query: &str) -> Vec<CustomerSummary> {
    let mut found = rig.pos().search_customers(query).expect("search customers");
    found.sort_by(|a, b| a.name.cmp(&b.name));
    found
}

fn only(found: Vec<CustomerSummary>, why: &str) -> CustomerSummary {
    assert_eq!(found.len(), 1, "{why}: {found:?}");
    found.into_iter().next().unwrap()
}

fn existing(customer_id: i64) -> CustomerInput {
    CustomerInput::Existing { customer_id }
}

fn customer_sent(rig: &mut Rig, doc_id: &str) -> Value {
    held_document(rig.pos(), doc_id)["body"]["customer"].clone()
}

fn cash_sale(quantity: i64, customer: Option<CustomerInput>) -> SaleInput {
    tendered_sale(
        quantity,
        vec![tender("cash", quantity * 100, None)],
        customer,
    )
}

/// +92, 0092 and 92 before a mobile number are its 0 (Q-269): one person, one account.
#[test]
fn test_ACC_1_a_number_with_92_is_the_same_mobile_number() {
    let mut rig = offline_rig_with(synced_customers());
    for (phone, stored) in [
        ("+92 333 999 8881", "03339998881"),
        ("00923339998882", "03339998882"),
        ("923339998883", "03339998883"),
        ("0333 9998884", "0333 9998884"),
    ] {
        let made = rig.pos().create_customer("Hina", phone).unwrap();
        assert_eq!(made.phone.as_deref(), Some(stored), "{phone}");
        assert_eq!(
            only(search(&mut rig, phone), phone).customer,
            made.customer,
            "found again as typed"
        );
    }
    only(search(&mut rig, "03339998881"), "found by the 03 number");
}

#[test]
fn test_ACC_1_local_customer_linked_by_phone_from_credit_limits() {
    let mut rig = offline_rig_with(synced_customers());

    // Offline, the counter creates "Imran" with a number the server already knows, and another
    // customer whose number nobody else has.
    let imran = rig
        .pos()
        .create_customer("Imran", "0300-123 4567")
        .expect("created offline");
    let hina = rig
        .pos()
        .create_customer("Hina", "03339998888")
        .expect("created offline");
    let first = rig
        .pos()
        .complete_sale(&cash_sale(2, Some(imran.customer.clone())))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &first.doc_id)["kind"], json!("new"));

    // Back online. The server posted that sale against its own Imran (Q-128), so credit_limits
    // carries him with his own phone and no client_uuid; Hina is not posted yet.
    go_online(&mut rig);
    let mut customers = synced_customers();
    customers.push(credit_limit_item(
        IMRAN_ON_SERVER,
        "Imran Ali",
        Some("03001234567"),
        None,
        10_000,
        200,
    ));
    serve_customers(&rig.server, customers);
    rig.server.with(|s| {
        s.posted_through = json!([{ "device_id": DEVICE_ID, "install_epoch": 2, "device_sequence": first.device_sequence }])
    });
    rig.pos().sync().unwrap();

    // Linked by the phone's digits: one entry, the existing customer, with the server's details.
    let found = only(search(&mut rig, "imran"), "Imran appears once");
    assert_eq!(found.customer, existing(IMRAN_ON_SERVER));
    assert_eq!(found.name, "Imran Ali");
    assert_eq!(
        (
            found.limit_paisa,
            found.balance_paisa,
            found.credit_remaining_paisa
        ),
        (10_000, 200, 9_800)
    );
    assert_eq!(
        only(search(&mut rig, "03001234567"), "by phone").customer,
        existing(IMRAN_ON_SERVER)
    );

    // Every later sale sends kind existing, even through the held-over new reference, and udhaar
    // is checked against the server's limit.
    let held_over = rig
        .pos()
        .complete_sale(&cash_sale(1, Some(imran.customer.clone())))
        .unwrap();
    assert_eq!(
        customer_sent(&mut rig, &held_over.doc_id),
        json!({ "kind": "existing", "customer_id": IMRAN_ON_SERVER })
    );
    rig.pos()
        .complete_sale(&tendered_sale(
            50,
            vec![tender("udhaar", 5_000, None)],
            Some(found.customer.clone()),
        ))
        .expect("udhaar within the server's limit once linked");

    // Hina's number matches no one: still the new customer, sent inline.
    let hina_sale = rig
        .pos()
        .complete_sale(&cash_sale(1, Some(hina.customer.clone())))
        .unwrap();
    assert_eq!(
        customer_sent(&mut rig, &hina_sale.doc_id)["kind"],
        json!("new")
    );

    // Kept in the device database, offline too.
    go_offline(&mut rig);
    rig.reopen();
    assert_eq!(
        only(search(&mut rig, "imran"), "after reopen").customer,
        existing(IMRAN_ON_SERVER)
    );
    let offline = rig
        .pos()
        .complete_sale(&cash_sale(1, Some(imran.customer.clone())))
        .unwrap();
    assert_eq!(
        customer_sent(&mut rig, &offline.doc_id),
        json!({ "kind": "existing", "customer_id": IMRAN_ON_SERVER })
    );

    // The first document keeps the bytes it was signed with (TXN-2).
    assert_eq!(
        held_documents_json(rig.pos())[0]["body"]["customer"]["kind"],
        json!("new")
    );
}

#[test]
fn test_ACC_1_bill_name_sent_on_sale_and_printed_on_receipt() {
    let mut rig = Rig::ready();
    serve_customers(
        &rig.server,
        vec![credit_limit_item(
            IMRAN_ON_SERVER,
            "Imran Ali",
            Some("03001234567"),
            None,
            100_000,
            0,
        )],
    );
    rig.pos().sync().expect("pull customers");

    // A daughter buys on Imran's khata: her name is sent and printed.
    let sale = rig
        .pos()
        .complete_sale(&SaleInput {
            bill_name: Some("Nadia Imran".to_string()),
            ..tendered_sale(
                3,
                vec![tender("udhaar", 300, None)],
                Some(existing(IMRAN_ON_SERVER)),
            )
        })
        .expect("a sale with a bill name");
    let body = held_document(rig.pos(), &sale.doc_id)["body"].clone();
    assert_eq!(body["bill_name"], json!("Nadia Imran"));
    assert_eq!(
        body["customer"],
        json!({ "kind": "existing", "customer_id": IMRAN_ON_SERVER })
    );
    let printed = rig.printer.printed();
    assert!(
        contains(printed.last().expect("a receipt"), b"Nadia Imran"),
        "the bill name is on the receipt"
    );

    // 80 characters is the most.
    let longest = "N".repeat(80);
    let sale = rig
        .pos()
        .complete_sale(&SaleInput {
            bill_name: Some(longest.clone()),
            ..cash_sale(1, Some(existing(IMRAN_ON_SERVER)))
        })
        .expect("80 characters");
    assert_eq!(
        held_document(rig.pos(), &sale.doc_id)["body"]["bill_name"],
        json!(longest)
    );

    // 81: refused, nothing saved or printed.
    let held = rig.pos().held_documents().unwrap().len();
    let prints = rig.printer.printed().len();
    match rig.pos().complete_sale(&SaleInput {
        bill_name: Some("N".repeat(81)),
        ..cash_sale(1, Some(existing(IMRAN_ON_SERVER)))
    }) {
        Err(Error::Invalid(_)) => {}
        other => panic!("81 characters: expected Error::Invalid, got {other:?}"),
    }
    assert_eq!(rig.pos().held_documents().unwrap().len(), held);
    assert_eq!(rig.printer.printed().len(), prints);

    // No bill name: none in the body.
    let plain = rig.pos().complete_sale(&cash_sale(1, None)).unwrap();
    let body = held_document(rig.pos(), &plain.doc_id)["body"].clone();
    assert!(
        body.get("bill_name").is_none(),
        "no bill_name without one: {body}"
    );
}
