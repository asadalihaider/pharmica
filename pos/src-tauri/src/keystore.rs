//! Secure storage for the database key and the device signing key (SYN-2, SYN-7; Q-047).
//! In the app this is the operating system credential store through `keyring` (Windows Credential
//! Manager on the counter PCs, macOS Keychain on a Mac); tests use an in-memory double.

/// Named secrets kept outside the database file.
pub trait KeyStore: Send + Sync {
    /// The secret stored under `name`, or `None` if there is none.
    fn get(&self, name: &str) -> Result<Option<Vec<u8>>, String>;
    /// Stores `secret` under `name`, replacing any previous value.
    fn set(&self, name: &str, secret: &[u8]) -> Result<(), String>;
}

/// The operating system's credential store (Windows Credential Manager on the counter PCs,
/// macOS Keychain on a Mac).
pub struct SystemKeyStore {
    service: String,
}

impl SystemKeyStore {
    pub fn new(service: &str) -> Self {
        SystemKeyStore {
            service: service.to_string(),
        }
    }

    fn entry(&self, name: &str) -> Result<keyring::Entry, String> {
        keyring::Entry::new(&self.service, name).map_err(|e| e.to_string())
    }
}

impl KeyStore for SystemKeyStore {
    fn get(&self, name: &str) -> Result<Option<Vec<u8>>, String> {
        match self.entry(name)?.get_secret() {
            Ok(secret) => Ok(Some(secret)),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(e) => Err(e.to_string()),
        }
    }

    fn set(&self, name: &str, secret: &[u8]) -> Result<(), String> {
        self.entry(name)?
            .set_secret(secret)
            .map_err(|e| e.to_string())
    }
}
