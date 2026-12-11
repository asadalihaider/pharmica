//! PharmicaPro POS shell (slices 4, 6 and 6b): encrypted local database, one sale screen with
//! tenders and customer selection and a shift panel, receipt printing, device registration and sync with the server
//! (SYN-2, SYN-3, SYN-5, SYN-6, ACC-1, ACC-4).

mod app;
mod clock;
pub mod db;
pub mod keystore;
mod pos;
pub mod printer;
pub mod transport;

pub use app::run;
pub use pos::{
    CatalogPack, CompletedPayout, CompletedSale, CustomerInput, CustomerSummary, Identity,
    PayoutInput, Pos, SaleInput, SaleLineInput, Shift, ShiftClosing, TenderInput, TenderTotal,
    SIGNING_KEY,
};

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
