//! The licence lease (SYN-4; sync-api.yaml Lease; Q-078). The server signs the exact JSON bytes
//! `{tenant_id, device_id, install_epoch, issued_at, expires_at}` with its lease key; the shell
//! verifies the bytes it received with `lease_public_key` from registration and reads the fields
//! from those bytes. There is no canonical form (TXN-2).

use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use serde::Serialize;
use serde_json::Value;

use crate::clock;

/// A verified lease, as read from its bytes.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Lease {
    pub tenant_id: i64,
    pub device_id: i64,
    pub install_epoch: i64,
    pub issued_at: String,
    pub expires_at: String,
}

impl Lease {
    /// The lease in `bytes` if `signature` verifies over them with `public_key` and they hold the
    /// five fields; otherwise None.
    pub(crate) fn verified(public_key: &[u8], bytes: &[u8], signature: &[u8]) -> Option<Lease> {
        let key = VerifyingKey::from_bytes(public_key.try_into().ok()?).ok()?;
        let signature = Signature::from_slice(signature).ok()?;
        key.verify(bytes, &signature).ok()?;
        Self::read(bytes)
    }

    /// The fields of lease bytes already verified.
    pub(crate) fn read(bytes: &[u8]) -> Option<Lease> {
        let value: Value = serde_json::from_slice(bytes).ok()?;
        let lease = Lease {
            tenant_id: value.get("tenant_id")?.as_i64()?,
            device_id: value.get("device_id")?.as_i64()?,
            install_epoch: value.get("install_epoch")?.as_i64()?,
            issued_at: value.get("issued_at")?.as_str()?.to_string(),
            expires_at: value.get("expires_at")?.as_str()?.to_string(),
        };
        lease.expires_at_millis()?;
        clock::parse_rfc3339(&lease.issued_at)?;
        Some(lease)
    }

    pub(crate) fn expires_at_millis(&self) -> Option<i64> {
        clock::parse_rfc3339(&self.expires_at)
    }
}
