//! A slow server never holds up the counter (SYN-4): the shell is free while a request waits.
#![allow(non_snake_case)]

mod support;

use std::sync::mpsc::{channel, Receiver, Sender};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use pharmica_pos::transport::{HttpRequest, HttpResponse, Transport};
use pharmica_pos::{sync_shared, Pos};
use support::*;

/// Passes requests to the fake server, but holds those whose path ends with `slow` until released.
struct SlowServer {
    server: FakeServer,
    slow: &'static str,
    waiting: Mutex<Sender<()>>,
    release: Mutex<Receiver<()>>,
}

impl Transport for SlowServer {
    fn send(&self, request: HttpRequest) -> Result<HttpResponse, String> {
        if request.path.ends_with(self.slow) {
            self.waiting.lock().unwrap().send(()).unwrap();
            self.release
                .lock()
                .unwrap()
                .recv_timeout(Duration::from_secs(20))
                .map_err(|_| "never released".to_string())?;
        }
        self.server.send(request)
    }
}

/// A sale saved while `slow` waits for the server, then what the server and the counter hold.
fn sell_while_waiting(slow: &'static str) {
    let mut rig = Rig::ready();
    rig.pos().complete_sale(&rig_sale()).expect("a first bill");
    drop(rig.pos.take());

    let (waiting, is_waiting) = channel();
    let (release, released) = channel();
    let mut pos = Pos::open(
        &rig.db_path,
        Box::new(rig.keys.clone()),
        Box::new(rig.printer.clone()),
        Box::new(SlowServer {
            server: rig.server.clone(),
            slow,
            waiting: Mutex::new(waiting),
            release: Mutex::new(released),
        }),
    )
    .unwrap();
    pos.unlock(CASHIER_USER_ID, PIN).unwrap();
    let shell = Arc::new(Mutex::new(pos));

    let syncing = {
        let shell = shell.clone();
        std::thread::spawn(move || sync_shared(&shell))
    };
    is_waiting
        .recv_timeout(Duration::from_secs(10))
        .expect("the sync reached the server");

    // The bill saves while the server still has not answered.
    let (saved, is_saved) = channel();
    let selling = {
        let shell = shell.clone();
        std::thread::spawn(move || {
            let done = shell.lock().unwrap().complete_sale(&rig_sale());
            let _ = saved.send(done.is_ok());
        })
    };
    let in_time = is_saved.recv_timeout(Duration::from_secs(5));
    // A second sync meanwhile does nothing and does not wait.
    let second = sync_shared(&shell);
    for _ in 0..8 {
        let _ = release.send(());
    }
    selling.join().unwrap();
    syncing.join().unwrap().expect("the slow sync finishes");
    assert_eq!(in_time, Ok(true), "the sale waited for the server");
    second.expect("a second sync is skipped");

    // The bill made meanwhile is not taken for acknowledged; the next sync sends it.
    let held = shell.lock().unwrap().held_documents().unwrap();
    assert_eq!(held.len(), 2);
    assert_eq!(
        held.iter().map(|d| d.acknowledged).collect::<Vec<_>>(),
        [true, false]
    );
    sync_shared(&shell).expect("the next sync");
    let held = shell.lock().unwrap().held_documents().unwrap();
    assert!(held.iter().all(|d| d.acknowledged));
}

fn rig_sale() -> pharmica_pos::SaleInput {
    Rig::sale_of(1)
}

#[test]
fn test_SYN_4_sale_saves_while_documents_wait_for_a_slow_server() {
    sell_while_waiting("/sync/documents");
}

#[test]
fn test_SYN_4_sale_saves_while_state_waits_for_a_slow_server() {
    sell_while_waiting("/sync/state");
}
