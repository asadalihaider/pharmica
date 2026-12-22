//! The inactivity lock and offline PIN unlock (SYN-7, Q-079). The POS locks after 5 minutes on
//! the monotonic clock without input, keeping the sale in progress; input does not unlock it.
//! A sale or pay-out checks the idle time itself (Q-090). The shell opens locked (Q-085). A
//! cashier unlocks it with their PIN, checked against the Argon2id hash from `/sync/state`
//! `cashiers`. After 5 wrong PINs every attempt is refused for 1 minute, and each further wrong
//! PIN doubles the wait; a refused attempt is not counted, and an unlock resets the count. The
//! count and the end of the wait are kept in the device database in device time (Q-085).

use std::time::Duration;

use argon2::{Argon2, PasswordHash, PasswordVerifier};
use serde::Serialize;

/// A cashier who can unlock the POS (sync-api.yaml CashierItem without the hash). `role` is
/// `owner`, `manager`, `qp` or `cashier` (Q-088).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Cashier {
    pub user_id: i64,
    pub name: String,
    pub role: String,
    /// The user's photo as base64url (a square JPEG or PNG), or None (PRM-1, Q-131).
    pub photo: Option<String>,
}

/// Whether a role may change the device's settings, such as the journal folder (Q-088).
pub(crate) fn may_change_settings(role: &str) -> bool {
    matches!(role, "owner" | "manager")
}

/// Idle time before the POS locks.
pub(crate) const IDLE: Duration = Duration::from_secs(5 * 60);

/// Wrong PINs allowed before the waits start.
const FREE_ATTEMPTS: u32 = 5;

const FIRST_WAIT: Duration = Duration::from_secs(60);

/// Whether `pin`, exactly as typed, matches an Argon2id PHC string from PHP's password_hash.
pub(crate) fn pin_matches(pin: &str, pin_hash: &str) -> bool {
    PasswordHash::new(pin_hash).is_ok_and(|parsed| {
        Argon2::default()
            .verify_password(pin.as_bytes(), &parsed)
            .is_ok()
    })
}

/// The lock. Idle time is measured on monotonic readings of the clock the shell was opened
/// with; the wrong-PIN wait is measured in device time (unix ms, like the lease) and kept in the
/// device database by the shell, so a restart or a clock change does not shorten it (Q-085).
pub(crate) struct LockState {
    last_input: Duration,
    locked: bool,
    /// The cashier who last unlocked the POS while it is unlocked (Q-088).
    unlocked_by: Option<i64>,
    /// Another user who entered their PIN to be named as dispenser on the next bill (PRM-3, Q-238).
    dispenser: Option<i64>,
}

/// Wrong PINs so far and the end of the wait in device time (unix ms), as kept in the database.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub(crate) struct BackOff {
    pub(crate) wrong_pins: u32,
    pub(crate) wait_until_ms: Option<i64>,
}

impl BackOff {
    /// The seconds left to wait at `now_ms`, if attempts are refused now.
    pub(crate) fn waiting(&self, now_ms: i64) -> Option<i64> {
        self.wait_until_ms
            .filter(|until| now_ms < *until)
            .map(|until| until - now_ms)
    }

    /// The back-off after one more wrong PIN at `now_ms`.
    pub(crate) fn after_wrong_pin(&self, now_ms: i64) -> BackOff {
        let wrong_pins = self.wrong_pins.saturating_add(1);
        let wait_until_ms = if wrong_pins >= FREE_ATTEMPTS {
            let doublings = (wrong_pins - FREE_ATTEMPTS).min(16);
            let wait =
                i64::try_from((FIRST_WAIT * 2u32.pow(doublings)).as_millis()).unwrap_or(i64::MAX);
            Some(now_ms.saturating_add(wait))
        } else {
            self.wait_until_ms
        };
        BackOff {
            wrong_pins,
            wait_until_ms,
        }
    }
}

impl LockState {
    /// Locked, as the shell opens (Q-085).
    pub(crate) fn new(now: Duration) -> Self {
        LockState {
            last_input: now,
            locked: true,
            unlocked_by: None,
            dispenser: None,
        }
    }

    pub(crate) fn is_locked(&mut self, now: Duration) -> bool {
        if !self.locked && now.saturating_sub(self.last_input) >= IDLE {
            self.lock();
        }
        self.locked
    }

    /// Records input; a locked POS stays locked.
    pub(crate) fn input(&mut self, now: Duration) {
        if !self.is_locked(now) {
            self.last_input = now;
        }
    }

    /// Locks at once: "Log out" (SYN-7).
    pub(crate) fn lock(&mut self) {
        self.locked = true;
        self.unlocked_by = None;
        self.dispenser = None;
    }

    /// Unlocked by `user_id` at `now`.
    pub(crate) fn unlocked(&mut self, now: Duration, user_id: i64) {
        self.last_input = now;
        self.locked = false;
        self.unlocked_by = Some(user_id);
        self.dispenser = None;
    }

    pub(crate) fn dispenser(&self) -> Option<i64> {
        self.dispenser
    }

    /// Names the dispenser of the next bill, or forgets them (None).
    pub(crate) fn set_dispenser(&mut self, user_id: Option<i64>) {
        self.dispenser = user_id;
    }

    /// Who is using the POS: the cashier who unlocked it, if it is not locked now.
    pub(crate) fn user(&mut self, now: Duration) -> Option<i64> {
        if self.is_locked(now) {
            None
        } else {
            self.unlocked_by
        }
    }
}
