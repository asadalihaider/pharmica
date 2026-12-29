//! PharmicaPro POS shell (slices 4, 6, 6b and 7): encrypted local database, one sale screen with
//! tenders and customer selection and a shift panel, receipt printing, device registration and
//! sync with the server (SYN-2, SYN-3, SYN-5, SYN-6, ACC-1, ACC-4), and offline hardening: the
//! journal and database key backup, the licence lease, the PIN lock, the clock check and safe
//! local updates (SYN-2, SYN-4, SYN-7, SYN-8, SYN-9).

mod app;
mod clock;
pub mod db;
mod journal;
pub mod keystore;
mod lease;
mod lock;
mod only_copy;
mod pos;
pub mod printer;
pub mod transport;
mod volumes;

pub use app::run;
pub use clock::{Clock, SystemClock};
pub use journal::JournalStatus;
pub use lease::Lease;
pub use lock::Cashier;
pub use pos::{
    request_approval_shared, sync_shared, update_profile_shared, Bill, BillDetail, BillDetailLine,
    BillDiscount, BillEvent, CatalogPack, ClockCheck, CompletedKhataPayment, CompletedPayout,
    CompletedRefund, CompletedSale, CustomerInput, CustomerRow, CustomerSummary, ExchangeCredit,
    FoundBill, FoundBillLine, Identity, KhataPaymentInput, LineBatch, NoBillReturnInput,
    PayoutInput, PickBatch, Pos, Prescriber, PrescriptionInput, PromoCode, ProvisionalLineInput,
    RecalledNumber, ReturnInput, ReturnLineInput, SaleInput, SaleLineInput, Shift, ShiftClosing,
    ShiftSummary, Substitute, TenderInput, TenderTotal, TodaySales, SIGNING_KEY,
};
pub use volumes::{SystemVolumes, Volumes};

use std::fmt;

/// Everything the shell can fail with.
#[derive(Debug)]
pub enum Error {
    /// The local database could not be read or written.
    Database(rusqlite::Error),
    /// Secure storage failed, or a key is missing or malformed.
    KeyStore(String),
    /// The server could not be reached.
    Offline(String),
    /// The server answered with an error status.
    Server {
        status: u16,
        error: String,
    },
    /// The server's answer did not match the contract.
    Protocol(String),
    /// The device has not registered yet.
    NotRegistered,
    /// The pack is not in synced state.
    UnknownPack(i64),
    /// The sale input is not valid.
    Invalid(String),
    Json(serde_json::Error),
    /// A file could not be read or written (database copy and rollback).
    Io(std::io::Error),
    /// The receipt printer did not print (SYN-2).
    Printer(String),
    /// The licence lease lapsed at a shift close: no new sales or pay-outs until a sync renews it
    /// (SYN-4).
    LeaseLapsed,
    /// The last sync said the store is unpaid (PRM-6, Q-219).
    StoreUnpaid,
    /// The POS is locked until a cashier enters their PIN (SYN-7).
    Locked,
    /// The user who unlocked the POS may not do this, such as a cashier setting the journal
    /// folder (Q-088).
    Forbidden(String),
    /// The PC clock looks wrong: the cashier must confirm today's date to open the shift (SYN-8).
    ClockConfirmationNeeded {
        device_time: String,
    },
    /// Online, with the store's sell-through off and no manager override, the sale would take
    /// these counted products' saleable stock below zero (STK-5, Q-194): each with what is left.
    /// Nothing is saved.
    NotEnoughStock {
        products: Vec<(i64, i64)>,
    },
    /// These products have a batch expired or within the store's margin: the line needs a scan,
    /// a pick or "not in this list" (SAF-1, Q-190). Nothing is saved.
    BatchRequired {
        product_ids: Vec<i64>,
    },
    /// A line needs the "Medicines checked" tap (RX-1, Q-234). Nothing is saved.
    MedicinesNotChecked,
    /// These products need a prescription, or more of it than was entered (RX-1, RX-4, Q-235).
    /// Nothing is saved.
    PrescriptionRequired {
        product_ids: Vec<i64>,
    },
    /// The scanned or picked batch of these products has expired by the trusted date: never sold
    /// (SAF-1). Nothing is saved.
    ExpiredBatch {
        product_ids: Vec<i64>,
    },
    /// The scanned or picked batch of these products is under a recall: never sold (SAF-1, RX-5).
    /// Nothing is saved.
    RecalledBatch {
        product_ids: Vec<i64>,
    },
    /// The sale would sell more name-only items (not in the catalog, typed by name without a
    /// scan) than the 5 a shift allows; `left` may still be sold this shift (CAT-3, Q-214).
    /// Nothing is saved.
    NameOnlyCapReached {
        left: i64,
    },
}

fn ids(product_ids: &[i64]) -> String {
    product_ids
        .iter()
        .map(i64::to_string)
        .collect::<Vec<_>>()
        .join(",")
}

impl fmt::Display for Error {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Error::Database(e) => write!(f, "local database: {e}"),
            Error::KeyStore(e) => write!(f, "secure storage: {e}"),
            Error::Offline(e) => write!(f, "server unreachable: {e}"),
            Error::Server { status, error } => write!(f, "server error {status}: {error}"),
            Error::Protocol(e) => write!(f, "unexpected server response: {e}"),
            Error::NotRegistered => write!(f, "this counter is not registered"),
            Error::UnknownPack(id) => write!(f, "pack {id} is not in the catalog"),
            Error::Invalid(e) => write!(f, "{e}"),
            Error::Json(e) => write!(f, "JSON: {e}"),
            Error::Io(e) => write!(f, "file: {e}"),
            Error::Printer(e) => write!(f, "receipt printer: {e}"),
            Error::LeaseLapsed => write!(
                f,
                "the licence lease has lapsed: sync with the server to sell again"
            ),
            Error::StoreUnpaid => write!(
                f,
                "this store is unpaid: new sales are blocked; syncing still works"
            ),
            Error::Locked => write!(f, "the POS is locked: enter a cashier PIN"),
            Error::Forbidden(e) => write!(f, "not allowed: {e}"),
            Error::ClockConfirmationNeeded { device_time } => write!(
                f,
                "the PC clock looks wrong ({device_time}): confirm today's date to open the shift"
            ),
            Error::NotEnoughStock { products } => {
                let named: Vec<String> = products
                    .iter()
                    .map(|(id, left)| format!("{id} ({left} left)"))
                    .collect();
                write!(f, "not_enough_stock: {}", named.join(", "))
            }
            Error::BatchRequired { product_ids } => {
                write!(f, "batch_required: {}", ids(product_ids))
            }
            Error::MedicinesNotChecked => write!(f, "medicines_not_checked"),
            Error::PrescriptionRequired { product_ids } => {
                write!(f, "prescription_required: {}", ids(product_ids))
            }
            Error::ExpiredBatch { product_ids } => {
                write!(f, "expired_batch: {}", ids(product_ids))
            }
            Error::RecalledBatch { product_ids } => {
                write!(f, "recalled_batch: {}", ids(product_ids))
            }
            Error::NameOnlyCapReached { left } => write!(f, "name_only_cap: {left}"),
        }
    }
}

impl std::error::Error for Error {}

impl From<rusqlite::Error> for Error {
    fn from(e: rusqlite::Error) -> Self {
        Error::Database(e)
    }
}

impl From<serde_json::Error> for Error {
    fn from(e: serde_json::Error) -> Self {
        Error::Json(e)
    }
}

impl From<std::io::Error> for Error {
    fn from(e: std::io::Error) -> Self {
        Error::Io(e)
    }
}
