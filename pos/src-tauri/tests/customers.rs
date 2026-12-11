//! Slice 6b, customer selection on the shell (SYN-1, ACC-1; sync-api.yaml CreditLimitItem with
//! name, phone and client_uuid; sale.schema.json customer; Q-008, Q-066, Q-069, Q-073, Q-074,
//! Q-075): search the synced customers and this device's offline customers, create a customer
//! offline, show the credit remaining, and link an offline customer to its server ID.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{CustomerInput, CustomerSummary, Error, SaleInput};
use serde_json::{json, Value};
use support::*;

const BILAL: i64 = 42;
const AYESHA_BIBI: i64 = 43;
const SANA: i64 = 44;
const OTHER_DEVICE_CUSTOMER: i64 = 45;
const LINKED_ID: i64 = 77;

/// Four synced customers, one of them created offline on another device.
fn synced_customers() -> Vec<Value> {
    vec![
        credit_limit_item(
            BILAL,
            "Bilal Ahmed",
            Some("03211234567"),
            None,
            5_000,
            1_000,
        ),
        credit_limit_item(AYESHA_BIBI, "AYESHA Bibi", Some("03459876543"), None, 0, 0),
        credit_limit_item(SANA, "Sana", None, None, 20_000, 0),
        credit_limit_item(
            OTHER_DEVICE_CUSTOMER,
            "Ayesha Raza",
            Some("03335550000"),
            Some("0190a6f0-0000-7000-8000-00000000abcd"),
            0,
            300,
        ),
    ]
}

/// Ready, with these customers pulled, then offline.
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

fn names(found: &[CustomerSummary]) -> Vec<String> {
    found.iter().map(|c| c.name.clone()).collect()
}

fn only(found: Vec<CustomerSummary>, why: &str) -> CustomerSummary {
    assert_eq!(found.len(), 1, "{why}: {found:?}");
    found.into_iter().next().unwrap()
}

fn existing(customer_id: i64) -> CustomerInput {
    CustomerInput::Existing { customer_id }
}

fn client_uuid_of(summary: &CustomerSummary) -> String {
    match &summary.customer {
        CustomerInput::New { client_uuid, .. } => client_uuid.clone(),
        other => panic!("expected a new customer, got {other:?}"),
    }
}

/// The sale is refused, and a refusal saves nothing.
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

fn customer_sent(rig: &mut Rig, doc_id: &str) -> Value {
    held_document(rig.pos(), doc_id)["body"]["customer"].clone()
}

#[test]
fn test_SYN_1_search_customers_by_name_or_phone() {
    let mut rig = offline_rig_with(synced_customers());

    // Case-insensitive on the name, offline.
    assert_eq!(
        names(&search(&mut rig, "ayesha")),
        vec!["AYESHA Bibi", "Ayesha Raza"]
    );
    assert_eq!(
        names(&search(&mut rig, "AYESHA")),
        vec!["AYESHA Bibi", "Ayesha Raza"]
    );
    assert_eq!(names(&search(&mut rig, "bilal")), vec!["Bilal Ahmed"]);

    // On the phone.
    assert_eq!(names(&search(&mut rig, "0321")), vec!["Bilal Ahmed"]);
    assert_eq!(names(&search(&mut rig, "03459876543")), vec!["AYESHA Bibi"]);

    // A customer without a phone is found by name; nothing matches an unknown query.
    assert_eq!(names(&search(&mut rig, "sana")), vec!["Sana"]);
    assert!(search(&mut rig, "zubair").is_empty());
    assert!(search(&mut rig, "0399").is_empty());

    // Synced customers are referenced by their server ID, including one created offline on
    // another device (its client_uuid is not this device's).
    let bilal = only(search(&mut rig, "Bilal"), "Bilal");
    assert_eq!(bilal.customer, existing(BILAL));
    assert_eq!(bilal.phone.as_deref(), Some("03211234567"));
    let raza = only(search(&mut rig, "raza"), "Ayesha Raza");
    assert_eq!(raza.customer, existing(OTHER_DEVICE_CUSTOMER));
    let sana = only(search(&mut rig, "sana"), "Sana");
    assert_eq!(sana.customer, existing(SANA));
    assert_eq!(sana.phone, None);

    // Searching never calls the server.
    let requests = rig.server.request_count();
    search(&mut rig, "a");
    assert_eq!(rig.server.request_count(), requests);
}

#[test]
fn test_SYN_1_search_shows_credit_remaining() {
    let mut rig = offline_rig_with(synced_customers());

    let bilal = only(search(&mut rig, "bilal"), "Bilal");
    assert_eq!(bilal.name, "Bilal Ahmed");
    assert_eq!(bilal.limit_paisa, 5_000);
    assert_eq!(bilal.balance_paisa, 1_000);
    assert_eq!(bilal.credit_remaining_paisa, 4_000, "5,000 - 1,000");

    let sana = only(search(&mut rig, "sana"), "Sana");
    assert_eq!(
        (
            sana.limit_paisa,
            sana.balance_paisa,
            sana.credit_remaining_paisa
        ),
        (20_000, 0, 20_000)
    );

    let bibi = only(search(&mut rig, "bibi"), "AYESHA Bibi");
    assert_eq!(
        (
            bibi.limit_paisa,
            bibi.balance_paisa,
            bibi.credit_remaining_paisa
        ),
        (0, 0, 0)
    );

    // The figure shown is the one udhaar is checked against: exactly the remaining credit
    // is allowed, a paisa more is refused (SYN-1).
    assert_refused(
        &mut rig,
        &tendered_sale(
            41,
            vec![tender("udhaar", 4_001, None), tender("cash", 99, None)],
            Some(bilal.customer.clone()),
        ),
        "4,001 is over the 4,000 remaining",
    );
    rig.pos()
        .complete_sale(&tendered_sale(
            40,
            vec![tender("udhaar", 4_000, None)],
            Some(bilal.customer.clone()),
        ))
        .expect("4,000 is the credit remaining");

    // A raised limit from the next pull shows at once.
    go_online(&mut rig);
    let mut raised = synced_customers();
    raised[2] = credit_limit_item(SANA, "Sana", None, None, 30_000, 2_500);
    serve_customers(&rig.server, raised);
    rig.pos().sync().unwrap();
    let sana = only(search(&mut rig, "sana"), "Sana");
    assert_eq!(
        (
            sana.limit_paisa,
            sana.balance_paisa,
            sana.credit_remaining_paisa
        ),
        (30_000, 2_500, 27_500)
    );
}

#[test]
fn test_SYN_1_credit_remaining_counts_own_unsynced_udhaar() {
    let mut rig = offline_rig_with(synced_customers());

    // Limit 5,000 with 1,000 owed; this device sells 1,500 on credit offline.
    let first = rig
        .pos()
        .complete_sale(&tendered_sale(
            15,
            vec![tender("udhaar", 1_500, None)],
            Some(existing(BILAL)),
        ))
        .unwrap();
    let bilal = only(search(&mut rig, "bilal"), "Bilal");
    assert_eq!(bilal.limit_paisa, 5_000);
    assert_eq!(
        bilal.credit_remaining_paisa, 2_500,
        "5,000 - 1,000 - own unsynced 1,500"
    );

    // A cash sale for the customer changes nothing.
    rig.pos()
        .complete_sale(&tendered_sale(
            2,
            vec![tender("cash", 200, None)],
            Some(existing(BILAL)),
        ))
        .unwrap();
    assert_eq!(
        only(search(&mut rig, "bilal"), "Bilal").credit_remaining_paisa,
        2_500
    );

    // Synced and acknowledged but not yet posted: still counted, as the cached balance does
    // not include it yet.
    go_online(&mut rig);
    rig.pos().sync().unwrap();
    assert_eq!(
        only(search(&mut rig, "bilal"), "Bilal").credit_remaining_paisa,
        2_500
    );

    // Once posted, the server's balance includes it; it is not counted twice.
    let mut posted = synced_customers();
    posted[0] = credit_limit_item(
        BILAL,
        "Bilal Ahmed",
        Some("03211234567"),
        None,
        5_000,
        2_500,
    );
    serve_customers(&rig.server, posted);
    rig.server.with(|s| {
        s.posted_through = json!([{ "device_id": DEVICE_ID, "install_epoch": 2, "device_sequence": first.device_sequence + 1 }])
    });
    rig.pos().sync().unwrap();
    let bilal = only(search(&mut rig, "bilal"), "Bilal");
    assert_eq!(bilal.balance_paisa, 2_500);
    assert_eq!(bilal.credit_remaining_paisa, 2_500, "5,000 - 2,500");

    // Another udhaar offline lowers it again; the shown figure is still what is allowed.
    go_offline(&mut rig);
    rig.pos()
        .complete_sale(&tendered_sale(
            10,
            vec![tender("udhaar", 1_000, None)],
            Some(existing(BILAL)),
        ))
        .unwrap();
    let bilal = only(search(&mut rig, "bilal"), "Bilal");
    assert_eq!(bilal.credit_remaining_paisa, 1_500);
    assert_refused(
        &mut rig,
        &tendered_sale(
            16,
            vec![tender("udhaar", 1_501, None), tender("cash", 99, None)],
            Some(existing(BILAL)),
        ),
        "1,501 is over the 1,500 remaining",
    );
}

#[test]
fn test_SYN_1_create_customer_offline_has_zero_credit() {
    let mut rig = offline_rig_with(synced_customers());
    let requests = rig.server.request_count();

    let created = rig
        .pos()
        .create_customer("Zainab Malik", "03007654321")
        .expect("a customer is created offline");

    assert_eq!(
        rig.server.request_count(),
        requests,
        "no server needed (SYN-1)"
    );
    let client_uuid = client_uuid_of(&created);
    let parsed = uuid::Uuid::parse_str(&client_uuid).expect("client_uuid is a UUID");
    assert_eq!(
        client_uuid,
        parsed.hyphenated().to_string(),
        "lowercase hyphenated (sale.schema.json uuid)"
    );
    assert_eq!(
        created.customer,
        CustomerInput::New {
            client_uuid: client_uuid.clone(),
            name: "Zainab Malik".to_string(),
            phone: "03007654321".to_string(),
        }
    );
    assert_eq!(created.name, "Zainab Malik");
    assert_eq!(created.phone.as_deref(), Some("03007654321"));
    assert_eq!(
        (
            created.limit_paisa,
            created.balance_paisa,
            created.credit_remaining_paisa
        ),
        (0, 0, 0),
        "a customer created offline has a credit limit of 0 (Q-008)"
    );

    // Udhaar for them is refused offline; a cash sale goes through with them inline.
    assert_refused(
        &mut rig,
        &tendered_sale(
            1,
            vec![tender("udhaar", 1, None), tender("cash", 99, None)],
            Some(created.customer.clone()),
        ),
        "no credit for a new customer",
    );
    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();
    assert_eq!(
        customer_sent(&mut rig, &sale.doc_id),
        json!({ "kind": "new", "client_uuid": client_uuid, "name": "Zainab Malik", "phone": "03007654321" })
    );

    // Each created customer gets its own client_uuid, even with the same name and phone.
    let again = rig
        .pos()
        .create_customer("Zainab Malik", "03007654321")
        .unwrap();
    assert_ne!(client_uuid_of(&again), client_uuid);
}

#[test]
fn test_SYN_1_offline_customer_found_by_search_before_sync() {
    let mut rig = offline_rig_with(synced_customers());
    let created = rig
        .pos()
        .create_customer("Ayesha Khan", "03001112222")
        .unwrap();
    let client_uuid = client_uuid_of(&created);

    // Found by name, case-insensitively, among the synced customers, and by phone.
    let found = search(&mut rig, "AYESHA");
    assert_eq!(
        names(&found),
        vec!["AYESHA Bibi", "Ayesha Khan", "Ayesha Raza"]
    );
    let khan = found.into_iter().find(|c| c.name == "Ayesha Khan").unwrap();
    assert_eq!(khan.customer, created.customer);
    assert_eq!(
        (
            khan.limit_paisa,
            khan.balance_paisa,
            khan.credit_remaining_paisa
        ),
        (0, 0, 0)
    );
    assert_eq!(
        only(search(&mut rig, "0300111"), "by phone").customer,
        created.customer
    );

    // Kept in the device database: found after a restart, still unlinked.
    rig.reopen();
    let khan = only(search(&mut rig, "khan"), "after reopen");
    assert_eq!(client_uuid_of(&khan), client_uuid);
    assert_eq!(khan.phone.as_deref(), Some("03001112222"));

    // A pull that does not carry it (not posted yet), even a full one, does not lose it.
    let full_pulls = |rig: &Rig| {
        state_requests(&rig.server.requests())
            .iter()
            .filter(|r| cursor_of(r).is_none())
            .count()
    };
    go_online(&mut rig);
    rig.pos().sync().unwrap();
    let before = full_pulls(&rig);
    // A server epoch change makes the shell pull full state again (SYN-5).
    rig.server.with(|s| s.server_epoch = 2);
    rig.pos().sync().unwrap();
    assert!(full_pulls(&rig) > before, "a full pull happened");
    let khan = only(search(&mut rig, "khan"), "after a full pull");
    assert_eq!(client_uuid_of(&khan), client_uuid);
}

#[test]
fn test_ACC_1_offline_customer_sent_inline_until_linked() {
    let mut rig = offline_rig_with(synced_customers());
    let created = rig
        .pos()
        .create_customer("Ayesha Khan", "03001112222")
        .unwrap();
    let client_uuid = client_uuid_of(&created);
    let inline = json!({ "kind": "new", "client_uuid": client_uuid, "name": "Ayesha Khan", "phone": "03001112222" });

    let first = rig
        .pos()
        .complete_sale(&tendered_sale(
            2,
            vec![tender("cash", 200, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();
    let second = rig
        .pos()
        .complete_sale(&tendered_sale(
            3,
            vec![tender("cash", 300, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &first.doc_id), inline);
    assert_eq!(customer_sent(&mut rig, &second.doc_id), inline);

    // Synced, acknowledged, and the pull does not carry the customer yet (not posted): the next
    // sale still sends it inline with the same client_uuid (Q-069, Q-075).
    go_online(&mut rig);
    rig.pos().sync().unwrap();
    let sent = sent_batches(&rig.server.requests())
        .concat()
        .into_iter()
        .map(|(doc_id, _, _)| doc_id)
        .collect::<Vec<_>>();
    assert!(sent.contains(&first.doc_id) && sent.contains(&second.doc_id));
    let third = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &third.doc_id), inline);

    // Picked again from search, it is still the same new customer.
    let picked = only(search(&mut rig, "khan"), "Ayesha Khan");
    let fourth = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            Some(picked.customer),
        ))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &fourth.doc_id), inline);
}

/// A device with a customer created offline, one sale for them synced, and the server's
/// credit_limits item for that customer (server ID LINKED_ID) served from now on.
fn linked_rig() -> (Rig, CustomerSummary) {
    let mut rig = offline_rig_with(synced_customers());
    let created = rig
        .pos()
        .create_customer("Ayesha Khan", "03001112222")
        .unwrap();
    let client_uuid = client_uuid_of(&created);
    let sale = rig
        .pos()
        .complete_sale(&tendered_sale(
            2,
            vec![tender("cash", 200, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();

    go_online(&mut rig);
    let mut customers = synced_customers();
    customers.push(credit_limit_item(
        LINKED_ID,
        "Ayesha Khan",
        Some("03001112222"),
        Some(&client_uuid),
        0,
        0,
    ));
    serve_customers(&rig.server, customers);
    rig.server.with(|s| {
        s.posted_through = json!([{ "device_id": DEVICE_ID, "install_epoch": 2, "device_sequence": sale.device_sequence }])
    });
    rig.pos().sync().unwrap();
    (rig, created)
}

#[test]
fn test_ACC_1_offline_customer_linked_by_client_uuid_from_state() {
    let (mut rig, created) = linked_rig();

    // Linked: one entry, referenced by the server ID, with the server's limit and balance.
    let khan = only(search(&mut rig, "khan"), "linked customer appears once");
    assert_eq!(khan.customer, existing(LINKED_ID));
    assert_eq!(khan.name, "Ayesha Khan");
    assert_eq!(khan.phone.as_deref(), Some("03001112222"));
    assert_eq!(
        (
            khan.limit_paisa,
            khan.balance_paisa,
            khan.credit_remaining_paisa
        ),
        (0, 0, 0)
    );
    assert_eq!(
        only(search(&mut rig, "03001112222"), "by phone").customer,
        existing(LINKED_ID)
    );

    // The owner approves a limit on the server; it arrives and applies to the linked customer.
    let mut customers = synced_customers();
    customers.push(credit_limit_item(
        LINKED_ID,
        "Ayesha Khan",
        Some("03001112222"),
        Some(&client_uuid_of(&created)),
        10_000,
        1_200,
    ));
    serve_customers(&rig.server, customers);
    rig.pos().sync().unwrap();
    let khan = only(search(&mut rig, "khan"), "after the limit is raised");
    assert_eq!(khan.customer, existing(LINKED_ID));
    assert_eq!(
        (
            khan.limit_paisa,
            khan.balance_paisa,
            khan.credit_remaining_paisa
        ),
        (10_000, 1_200, 8_800)
    );
    rig.pos()
        .complete_sale(&tendered_sale(
            50,
            vec![tender("udhaar", 5_000, None)],
            Some(khan.customer.clone()),
        ))
        .expect("udhaar within the server limit once linked");

    // The link is kept in the device database.
    rig.reopen();
    let khan = only(search(&mut rig, "khan"), "after reopen");
    assert_eq!(khan.customer, existing(LINKED_ID));
    assert_eq!(
        khan.credit_remaining_paisa, 3_800,
        "10,000 - 1,200 - own 5,000"
    );
}

#[test]
fn test_ACC_1_linked_customer_sent_as_existing() {
    let (mut rig, created) = linked_rig();
    let as_existing = json!({ "kind": "existing", "customer_id": LINKED_ID });

    // The caller still holds the new-customer reference from before the link: it is sent as
    // the existing customer (Q-075).
    let held_over = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &held_over.doc_id), as_existing);

    // Picked from search after the link.
    let picked = only(search(&mut rig, "khan"), "Ayesha Khan");
    let from_search = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            Some(picked.customer),
        ))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &from_search.doc_id), as_existing);

    // Offline and after a restart too.
    go_offline(&mut rig);
    rig.reopen();
    let offline = rig
        .pos()
        .complete_sale(&tendered_sale(
            1,
            vec![tender("cash", 100, None)],
            Some(created.customer.clone()),
        ))
        .unwrap();
    assert_eq!(customer_sent(&mut rig, &offline.doc_id), as_existing);

    // Udhaar through the held-over reference is checked against the server limit (0 here).
    assert_refused(
        &mut rig,
        &tendered_sale(
            1,
            vec![tender("udhaar", 1, None), tender("cash", 99, None)],
            Some(created.customer.clone()),
        ),
        "the linked customer's server limit is 0",
    );

    // Documents saved before the link keep the bytes first signed (TXN-2): kind new.
    let held = held_documents_json(rig.pos());
    let first = &held[0];
    assert_eq!(first["body"]["customer"]["kind"], json!("new"));
}

#[test]
fn test_SYN_1_create_customer_requires_name_and_phone() {
    let mut rig = offline_rig_with(synced_customers());

    for (name, phone, why) in [
        ("", "03001112222", "no name"),
        (
            "Ayesha Khan",
            "",
            "no phone (sale.schema.json customer.phone)",
        ),
        ("", "", "neither"),
    ] {
        match rig.pos().create_customer(name, phone) {
            Err(Error::Invalid(_)) => {}
            other => panic!("{why}: expected Error::Invalid, got {other:?}"),
        }
    }

    // Nothing was stored.
    assert!(search(&mut rig, "03001112222").is_empty());
    assert!(search(&mut rig, "khan").is_empty());

    // With both it is created.
    let created = rig
        .pos()
        .create_customer("Ayesha Khan", "03001112222")
        .unwrap();
    assert_eq!(
        only(search(&mut rig, "khan"), "created").customer,
        created.customer
    );
}
