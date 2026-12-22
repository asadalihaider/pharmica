//! Slice 25: recalled batches at the counter (SAF-1, RX-5; Q-222 to Q-224; sync-api.yaml
//! StateResponse.recalls, RecallItem and BatchItem.recalled).
//!
//! API under test:
//! - `/sync/state` `recalls` replaces the counter's list on every response, full or incremental;
//!   a response without the field leaves the list unchanged.
//! - `CatalogPack.recalls: Vec<RecalledNumber>`, each `number` and `to_pull`: the numbers under a
//!   recall of the product, so the screen can warn and refuse a scan.
//! - `CatalogPack.batch_question` is also true while a recalled batch on record is not confirmed
//!   gone, however far its expiry; `PickBatch.recalled` marks it on the list.
//! - `complete_sale` refuses with `Error::RecalledBatch { product_ids }` ("recalled_batch: ...") a
//!   picked or scanned batch whose number is recalled for the product, whatever its expiry, capitals
//!   or outer spaces, on record or not; nothing is saved. `NotListed` sells.
#![allow(non_snake_case)]

mod support;

use pharmica_pos::{CatalogPack, Error, LineBatch, SaleInput, SaleLineInput};
use serde_json::{json, Value};
use support::*;

/// A batch of the test product expiring in 2028, far beyond the margin.
fn batch(batch_id: i64, number: &str, recalled: bool, confirmed_gone: bool) -> Value {
    json!({
        "batch_id": batch_id,
        "product_id": PRODUCT_ID,
        "number": number,
        "expiry": "2028-06-30",
        "printed_mrp_paisa": 1000,
        "presumed_gone": false,
        "confirmed_gone": confirmed_gone,
        "recalled": recalled
    })
}

fn recall(number: &str, to_pull: bool) -> Value {
    json!({ "recall_id": 5, "product_id": PRODUCT_ID, "number": number, "to_pull": to_pull })
}

fn sync_with(rig: &mut Rig, batches: Vec<Value>, recalls: Option<Vec<Value>>) {
    rig.server.with(|s| {
        s.changes["batches"] = json!(batches);
        s.recalls = recalls.map(|r| json!(r));
    });
    rig.pos().sync().expect("pull");
}

fn rig_with(batches: Vec<Value>, recalls: Vec<Value>) -> Rig {
    let mut rig = Rig::at_t0();
    sync_with(&mut rig, batches, Some(recalls));
    rig
}

fn pack(rig: &mut Rig) -> CatalogPack {
    rig.pos()
        .catalog()
        .unwrap()
        .into_iter()
        .find(|p| p.pack_id == PACK_ID)
        .expect("the test pack")
}

fn numbers(rig: &mut Rig) -> Vec<(String, bool)> {
    pack(rig)
        .recalls
        .into_iter()
        .map(|r| (r.number, r.to_pull))
        .collect()
}

fn sale_with(batch: Option<LineBatch>) -> SaleInput {
    SaleInput {
        lines: vec![SaleLineInput {
            pack_id: PACK_ID,
            quantity_base_units: 5,
            batch,
            ..Default::default()
        }],
        ..Rig::sale_of(5)
    }
}

fn scanned(number: &str) -> Option<LineBatch> {
    Some(LineBatch::Scanned {
        number: number.into(),
        expiry: "2029-01-31".into(),
    })
}

fn assert_recalled(rig: &mut Rig, batch: Option<LineBatch>, why: &str) {
    let before = rig.pos().held_documents().unwrap().len();
    match rig.pos().complete_sale(&sale_with(batch)) {
        Err(Error::RecalledBatch { product_ids }) => {
            assert_eq!(product_ids, vec![PRODUCT_ID], "{why}")
        }
        other => panic!("{why}: expected a refusal, got {other:?}"),
    }
    assert_eq!(
        rig.pos().held_documents().unwrap().len(),
        before,
        "{why}: nothing saved"
    );
}

#[test]
fn test_SAF_1_recalled_batch_opens_the_question() {
    let mut rig = rig_with(
        vec![batch(1, "B-1", true, false), batch(2, "B-2", false, false)],
        vec![recall("B-1", true)],
    );
    assert!(pack(&mut rig).batch_question, "far from expiry, recalled");
    assert!(matches!(
        rig.pos().complete_sale(&sale_with(None)),
        Err(Error::BatchRequired { .. })
    ));
    let list: Vec<(String, bool)> = rig
        .pos()
        .batches_for_pick(PRODUCT_ID)
        .unwrap()
        .into_iter()
        .map(|b| (b.number, b.recalled))
        .collect();
    assert_eq!(list, vec![("B-1".into(), true), ("B-2".into(), false)]);

    rig.pos()
        .complete_sale(&sale_with(Some(LineBatch::NotListed)))
        .expect("not in this list sells; the server flags it");

    // Pulled: confirmed gone, so the counter stops asking.
    sync_with(
        &mut rig,
        vec![batch(1, "B-1", true, true)],
        Some(vec![recall("B-1", false)]),
    );
    assert!(!pack(&mut rig).batch_question);
    rig.pos()
        .complete_sale(&sale_with(None))
        .expect("sells as before");
}

#[test]
fn test_SAF_1_picked_recalled_batch_blocked() {
    let mut rig = rig_with(
        vec![batch(1, "b-1 ", true, false), batch(2, "B-2", false, false)],
        vec![recall("B-1", true)],
    );
    assert_recalled(
        &mut rig,
        Some(LineBatch::Picked { batch_id: 1 }),
        "picked, whatever the capitals",
    );
    rig.pos()
        .complete_sale(&sale_with(Some(LineBatch::Picked { batch_id: 2 })))
        .expect("another batch sells");
}

#[test]
fn test_SAF_1_scanned_recalled_number_blocked_without_record() {
    let mut rig = rig_with(vec![], vec![recall("New-7", true)]);
    assert!(!pack(&mut rig).batch_question, "nothing on record to pick");
    assert_recalled(&mut rig, scanned(" NEW-7 "), "never received by number");
    rig.pos()
        .complete_sale(&sale_with(scanned("NEW-8")))
        .expect("another number sells");
    rig.pos()
        .complete_sale(&sale_with(None))
        .expect("no forced pick: the screen only warns");
}

#[test]
fn test_SAF_1_recall_blocks_offline_and_withdrawal_lifts_it() {
    let mut rig = rig_with(vec![], vec![recall("B-1", true)]);
    rig.server.with(|s| s.online = false);
    assert_recalled(&mut rig, scanned("B-1"), "offline too, once synced");
    rig.server.with(|s| s.online = true);

    // An older server sends no list: the counter keeps what it knows.
    sync_with(&mut rig, vec![], None);
    assert_recalled(&mut rig, scanned("B-1"), "no field, no change");

    sync_with(&mut rig, vec![], Some(vec![]));
    assert!(numbers(&mut rig).is_empty());
    rig.pos()
        .complete_sale(&sale_with(scanned("B-1")))
        .expect("withdrawn: sells again");
}

#[test]
fn test_SAF_1_recall_warning_until_pulled() {
    let mut rig = rig_with(vec![], vec![recall("B-1", true), recall("B-2", true)]);
    assert_eq!(
        numbers(&mut rig),
        vec![("B-1".into(), true), ("B-2".into(), true)]
    );
    sync_with(
        &mut rig,
        vec![],
        Some(vec![recall("B-1", false), recall("B-2", true)]),
    );
    assert_eq!(
        numbers(&mut rig),
        vec![("B-1".into(), false), ("B-2".into(), true)]
    );
    assert_recalled(&mut rig, scanned("B-1"), "pulled, still never sold");
}
