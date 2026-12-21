//! PRM-6 (Q-219): an unpaid store. Every /sync/state and /sync/documents response carries
//! `store_unpaid`; the shell keeps the last value it received in the device database
//! (`Pos::store_unpaid()`), and a response without the field leaves it as it was. While it is
//! true, new sales and pay-outs are refused with `Error::StoreUnpaid`, saving and printing nothing;
//! pending bills still sync. Offline, only the lease applies (SYN-4).
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{Error, PayoutInput};
use support::*;

fn payout() -> PayoutInput {
    PayoutInput {
        cashier_user_id: CASHIER_USER_ID,
        amount_paisa: 500,
        reason: "expense".to_string(),
        note: None,
    }
}

fn assert_refused(rig: &mut Rig) {
    let held = rig.pos().held_documents().unwrap().len();
    let printed = rig.printer.printed().len();
    let sale = rig.pos().complete_sale(&Rig::sale_of(1));
    assert!(matches!(sale, Err(Error::StoreUnpaid)), "sale: {sale:?}");
    let out = rig.pos().record_payout(&payout());
    assert!(matches!(out, Err(Error::StoreUnpaid)), "pay-out: {out:?}");
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held,
        "nothing saved"
    );
    assert_eq!(rig.printer.printed().len(), printed, "nothing printed");
}

#[test]
fn test_PRM_6_unpaid_response_blocks_new_sales() {
    let mut rig = Rig::at_t0();
    rig.wake();
    rig.sell(1);
    assert!(!rig.pos().store_unpaid().unwrap());

    rig.server.with(|s| s.store_unpaid = Some(true));
    rig.pos().sync().unwrap();

    assert!(rig.pos().store_unpaid().unwrap());
    assert_refused(&mut rig);

    // Kept across a restart.
    rig.restart();
    rig.wake();
    assert!(rig.pos().store_unpaid().unwrap());
    assert_refused(&mut rig);
}

#[test]
fn test_PRM_6_paid_response_lifts_the_block() {
    let mut rig = Rig::ready();
    rig.server.with(|s| s.store_unpaid = Some(true));
    rig.pos().sync().unwrap();
    assert_refused(&mut rig);

    rig.server.with(|s| s.store_unpaid = Some(false));
    rig.pos().sync().unwrap();

    assert!(!rig.pos().store_unpaid().unwrap());
    let sale = rig
        .pos()
        .complete_sale(&Rig::sale_of(1))
        .expect("selling again");
    assert!(sale.printed);
}

#[test]
fn test_PRM_6_pending_bills_sync_while_unpaid() {
    let mut rig = Rig::ready();
    rig.server.with(|s| s.online = false);
    let sale = rig.sell(2);
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .any(|d| d.doc_id == sale.doc_id));

    rig.server.with(|s| {
        s.online = true;
        s.store_unpaid = Some(true);
    });
    rig.pos().sync().expect("syncing always works");

    assert!(
        rig.server.with(|s| s.inbox.contains_key(&sale.doc_id)),
        "the pending bill reached the server"
    );
    assert!(rig.pos().store_unpaid().unwrap());
}

#[test]
fn test_PRM_6_response_without_field_leaves_state() {
    let mut rig = Rig::ready();
    rig.server.with(|s| s.store_unpaid = Some(true));
    rig.pos().sync().unwrap();

    rig.server.with(|s| s.store_unpaid = None);
    rig.pos().sync().unwrap();

    assert!(
        rig.pos().store_unpaid().unwrap(),
        "an older server's answer changes nothing"
    );
}
