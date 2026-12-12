//! SYN-4 (Q-078): the licence lease. The server signs a lease on every sync; the shell verifies it
//! with `lease_public_key` and keeps it. Time is measured from the last server time plus the
//! monotonic clock (after a restart, from the later of the saved checkpoint and the last server
//! time), so a wrong PC clock neither ends nor extends it. The lease is checked only at shift
//! close; once lapsed, new sales and pay-outs are refused until a sync renews it, while closing
//! and syncing still work.
//!
//! The test-facing API is described at the top of `support/mod.rs` (slice 7).
#![allow(non_snake_case)]

mod support;

use std::time::Duration;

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

/// Asserts a new sale and a pay-out are refused with `LeaseLapsed`, saving and printing nothing.
fn assert_refused(rig: &mut Rig) {
    let held = rig.pos().held_documents().unwrap().len();
    let printed = rig.printer.printed().len();
    let sale = rig.pos().complete_sale(&Rig::sale_of(1));
    assert!(matches!(sale, Err(Error::LeaseLapsed)), "sale: {sale:?}");
    let out = rig.pos().record_payout(&payout());
    assert!(matches!(out, Err(Error::LeaseLapsed)), "pay-out: {out:?}");
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        held,
        "nothing saved"
    );
    assert_eq!(rig.printer.printed().len(), printed, "nothing printed");
}

/// A clock rig, offline after its first sync (lease issued at T0 for 14 days).
fn offline_rig() -> Rig {
    let mut rig = Rig::at_t0();
    rig.server.with(|s| s.online = false);
    rig.wake();
    rig
}

#[test]
fn test_SYN_4_lease_from_sync_verified_and_stored() {
    let mut rig = Rig::at_t0();

    let lease = rig
        .pos()
        .lease()
        .unwrap()
        .expect("the first sync stored a lease");
    assert_eq!(
        (lease.tenant_id, lease.device_id, lease.install_epoch),
        (TENANT_ID, DEVICE_ID, 2)
    );
    assert_eq!(lease.issued_at, rfc3339(t0()));
    assert_eq!(lease.expires_at, rfc3339(t0() + 14 * DAY));
    assert!(!rig.pos().lease_lapsed().unwrap());

    // Every sync renews it.
    rig.advance(DAY);
    rig.wake();
    rig.sell(1);
    rig.pos().sync().unwrap();
    let renewed = rig.pos().lease().unwrap().unwrap();
    assert_eq!(renewed.issued_at, rfc3339(t0() + DAY));
    assert_eq!(renewed.expires_at, rfc3339(t0() + 15 * DAY));

    // It is kept in the device database.
    rig.restart();
    assert_eq!(rig.pos().lease().unwrap(), Some(renewed));
}

#[test]
fn test_SYN_4_lease_with_bad_signature_ignored() {
    let mut rig = Rig::at_t0();
    let good = rig.pos().lease().unwrap().unwrap();
    rig.wake();

    for reply in [
        LeaseReply::BadSignature {
            ttl_secs: 60 * 86_400,
        },
        LeaseReply::Tampered {
            ttl_secs: 60 * 86_400,
        },
    ] {
        rig.server.with(|s| s.lease = reply.clone());
        rig.advance(HOUR);
        // An hour without input locks the POS (Q-079, Q-090): the cashier unlocks first.
        rig.wake();
        let sale = rig.sell(1);
        let _ = rig.pos().sync();

        assert_eq!(
            rig.pos().lease().unwrap(),
            Some(good.clone()),
            "{reply:?} is not stored"
        );
        // The rest of the sync carried on.
        assert!(
            rig.pos()
                .held_documents()
                .unwrap()
                .iter()
                .find(|d| d.doc_id == sale.doc_id)
                .unwrap()
                .acknowledged,
            "{reply:?}: documents still acknowledged"
        );
    }

    // The ignored 60-day leases did not extend the good one: it lapses at the first close after 14 days.
    rig.server.with(|s| s.online = false);
    rig.advance(15 * DAY);
    rig.wake();
    rig.sell(1);
    rig.pos().close_shift(CASHIER_USER_ID, 0).unwrap();
    assert!(rig.pos().lease_lapsed().unwrap());
}

#[test]
fn test_SYN_4_lapsed_lease_refuses_sales_after_shift_close() {
    let mut rig = offline_rig();
    rig.sell(2);

    rig.advance(14 * DAY + HOUR);
    rig.wake();
    // Past expiry but before the shift closes: still selling.
    rig.sell(1);
    assert!(!rig.pos().lease_lapsed().unwrap());

    let closing = rig
        .pos()
        .close_shift(CASHIER_USER_ID, 300)
        .expect("closing always works");

    assert!(rig.pos().lease_lapsed().unwrap());
    assert!(rig
        .pos()
        .held_documents()
        .unwrap()
        .iter()
        .any(|d| d.doc_id == closing.doc_id));
    assert_refused(&mut rig);

    // Still refused after a restart.
    rig.restart();
    rig.wake();
    assert!(rig.pos().lease_lapsed().unwrap());
    assert_refused(&mut rig);
}

#[test]
fn test_SYN_4_lapse_never_interrupts_open_shift() {
    let mut rig = offline_rig();
    rig.pos().open_shift(10_000).unwrap();

    // A close before expiry does not lapse; the next sale opens a new shift.
    rig.advance(13 * DAY);
    rig.wake();
    rig.sell(1);
    rig.pos().close_shift(CASHIER_USER_ID, 10_100).unwrap();
    assert!(!rig.pos().lease_lapsed().unwrap());
    rig.sell(1);
    let shift = rig.pos().current_shift().unwrap().expect("a shift is open");

    // Days past expiry, the open shift keeps selling and paying out.
    for _ in 0..7 {
        rig.advance(DAY);
        rig.wake();
        let sale = rig
            .pos()
            .complete_sale(&Rig::sale_of(1))
            .expect("an open shift is never interrupted");
        assert!(sale.printed);
        rig.pos()
            .record_payout(&payout())
            .expect("pay-outs too, until the shift closes");
        assert!(!rig.pos().lease_lapsed().unwrap());
    }
    assert_eq!(rig.pos().current_shift().unwrap(), Some(shift));

    rig.pos().close_shift(CASHIER_USER_ID, 0).unwrap();
    assert!(rig.pos().lease_lapsed().unwrap());
    assert_refused(&mut rig);
}

#[test]
fn test_SYN_4_clock_set_back_does_not_extend_lease() {
    let mut rig = offline_rig();
    rig.sell(1);

    // Ten days pass with the shell running (checkpoints every minute), then the PC clock is set
    // back 20 days and the PC restarts.
    rig.advance(10 * DAY);
    rig.pos().tick().unwrap();
    rig.clock().set_skew(-20 * 86_400);
    rig.restart();
    rig.wake();

    // Five more days: 15 days since the lease was issued, though the PC clock says 5 days before.
    rig.advance(5 * DAY);
    rig.pos().tick().unwrap();
    rig.wake();
    rig.sell(1);
    rig.pos().close_shift(CASHIER_USER_ID, 100).unwrap();

    assert!(
        rig.pos().lease_lapsed().unwrap(),
        "a clock set back does not extend the lease"
    );
    assert_refused(&mut rig);

    // And a clock set forward does not end one: a fresh lease, the PC clock 30 days ahead.
    let mut ahead = offline_rig();
    ahead.clock().set_skew(30 * 86_400);
    ahead.advance(Duration::from_secs(2 * 3600));
    ahead.wake();
    ahead.sell(1);
    ahead.pos().close_shift(CASHIER_USER_ID, 100).unwrap();
    assert!(!ahead.pos().lease_lapsed().unwrap());
    ahead.sell(1);
}

#[test]
fn test_SYN_4_sync_renews_lapsed_lease() {
    let mut rig = offline_rig();
    rig.sell(1);
    rig.advance(15 * DAY);
    rig.wake();
    rig.pos().close_shift(CASHIER_USER_ID, 100).unwrap();
    assert!(rig.pos().lease_lapsed().unwrap());
    assert_refused(&mut rig);

    // A phone hotspot: the sync brings a new lease.
    rig.server.with(|s| s.online = true);
    rig.pos().sync().unwrap();

    assert!(!rig.pos().lease_lapsed().unwrap());
    let lease = rig.pos().lease().unwrap().unwrap();
    assert_eq!(lease.issued_at, rfc3339(t0() + 15 * DAY));
    assert_eq!(lease.expires_at, rfc3339(t0() + 29 * DAY));
    let sale = rig.sell(1);
    assert!(sale.printed);
    rig.pos().record_payout(&payout()).unwrap();
}

#[test]
fn test_SYN_4_closing_and_sync_work_after_lapse() {
    let mut rig = offline_rig();
    let sale = rig.sell(2);
    rig.advance(15 * DAY);
    rig.wake();

    let closing = rig
        .pos()
        .close_shift(CASHIER_USER_ID, 200)
        .expect("the closing that finds the lease lapsed is saved");
    assert!(rig.pos().lease_lapsed().unwrap());
    assert_eq!(closing.sale_count, 1);

    // The server's lease has ended too (paid-through date passed): the sync still sends
    // everything held and pulls state, but does not renew.
    rig.server.with(|s| {
        s.online = true;
        s.lease = LeaseReply::Valid { ttl_secs: -86_400 };
    });
    let states_before = state_requests(&rig.server.requests()).len();
    rig.pos().sync().expect("syncing works after the lapse");

    let held = rig.pos().held_documents().unwrap();
    for doc_id in [&sale.doc_id, &closing.doc_id] {
        let doc = held.iter().find(|d| &d.doc_id == doc_id).unwrap();
        assert!(doc.acknowledged, "{doc_id} was sent and acknowledged");
    }
    assert_eq!(
        state_requests(&rig.server.requests()).len(),
        states_before + 1
    );
    assert!(
        rig.pos().lease_lapsed().unwrap(),
        "an expired lease does not renew"
    );
    assert_refused(&mut rig);
}
