//! What the counter captures before a sale (RX-1, RX-4, SAF-4, PRM-3; Q-234 to Q-239): the
//! "Medicines checked" tap, the prescription, and who dispensed. It is checked and built here for a
//! sale and for an exchange's new lines. Patient details go into the signed document only: no
//! table, receipt or bill screen holds them (SAF-5).

use super::*;

pub(super) const ACKNOWLEDGEMENT: &str = "acknowledgement";

/// Most characters in one field of a prescription.
const MAX_FIELD_CHARS: usize = 200;

/// Prescribers shown for a search.
const SEARCH_LIMIT: usize = 8;

/// A prescription as typed. A line sends the part its product needs: the prescriber's name and the
/// prescription's number (or date, if it has none), or the full record of a controlled line.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct PrescriptionInput {
    pub prescriber_name: String,
    pub registration_number: String,
    pub prescription_number: String,
    pub patient_name: String,
    pub patient_address: String,
    pub directions: String,
    pub original_reference: String,
}

/// A prescriber the store has recorded before (sync-api.yaml PrescriberItem).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Prescriber {
    pub name: String,
    pub registration_number: String,
}

/// A prescription with the client_uuids its people travel under, one of each per prescription.
struct Entered {
    fields: PrescriptionInput,
    prescriber_uuid: String,
    patient_uuid: String,
}

impl Entered {
    fn new(input: &PrescriptionInput) -> Result<Entered, Error> {
        let clean = |text: &String| {
            let text = text.trim();
            if text.chars().count() > MAX_FIELD_CHARS {
                return Err(Error::Invalid(format!(
                    "each field of a prescription is at most {MAX_FIELD_CHARS} characters"
                )));
            }
            Ok(text.to_string())
        };
        Ok(Entered {
            fields: PrescriptionInput {
                prescriber_name: clean(&input.prescriber_name)?,
                registration_number: clean(&input.registration_number)?,
                prescription_number: clean(&input.prescription_number)?,
                patient_name: clean(&input.patient_name)?,
                patient_address: clean(&input.patient_address)?,
                directions: clean(&input.directions)?,
                original_reference: clean(&input.original_reference)?,
            },
            prescriber_uuid: uuid::Uuid::now_v7().to_string(),
            patient_uuid: uuid::Uuid::now_v7().to_string(),
        })
    }

    /// `rx` of a line that needs the reference; None when a field it needs is empty.
    fn reference(&self) -> Option<Value> {
        let p = &self.fields;
        if p.prescriber_name.is_empty() || p.prescription_number.is_empty() {
            return None;
        }
        Some(json!({
            "capture_level": "prescription_reference",
            "prescription_ref": {
                "prescriber_name": p.prescriber_name,
                "prescription_number": p.prescription_number,
            },
        }))
    }

    /// `rx` of a controlled line; None when a field it needs is empty.
    fn full_record(&self) -> Option<Value> {
        let p = &self.fields;
        let needed = [
            &p.prescriber_name,
            &p.registration_number,
            &p.patient_name,
            &p.patient_address,
            &p.directions,
            &p.original_reference,
        ];
        if needed.iter().any(|field| field.is_empty()) {
            return None;
        }
        Some(json!({
            "capture_level": "full_record",
            "full_record": {
                "prescriber": {
                    "kind": "new",
                    "client_uuid": self.prescriber_uuid,
                    "name": p.prescriber_name,
                    "registration_number": p.registration_number,
                },
                "patient": {
                    "kind": "new",
                    "client_uuid": self.patient_uuid,
                    "name": p.patient_name,
                    "address": p.patient_address,
                },
                "directions": p.directions,
                "original_reference": p.original_reference,
            },
        }))
    }
}

impl Pos {
    /// Fills in what each line captured, in the order of `sale.lines` then the provisional lines.
    /// Refuses a controlled line without a batch, a missing or incomplete prescription, a missing
    /// tap, and a dispenser who did not enter their PIN.
    pub(super) fn capture(&self, sale: &SaleInput, lines: &mut [PricedLine]) -> Result<(), Error> {
        let mut without_batch = Vec::new();
        for (line, input) in lines.iter().zip(&sale.lines) {
            if line.controlled && line.batch.is_none() {
                without_batch.push(line.product_id);
            }
            if !line.controlled && matches!(input.batch, Some(LineBatch::Typed { .. })) {
                return Err(Error::Invalid(
                    "only a controlled medicine's batch is typed from the pack".into(),
                ));
            }
        }
        if !without_batch.is_empty() {
            without_batch.dedup();
            return Err(Error::BatchRequired {
                product_ids: without_batch,
            });
        }

        let of_bill = sale.prescription.as_ref().map(Entered::new).transpose()?;
        let mut unprescribed = Vec::new();
        let mut needs_tap = false;
        for (i, line) in lines.iter_mut().enumerate() {
            let own = sale
                .lines
                .get(i)
                .and_then(|l| l.prescription.as_ref())
                .map(Entered::new)
                .transpose()?;
            let entered = own.as_ref().or(of_bill.as_ref());
            let rx = match line.capture_level.as_str() {
                _ if line.controlled => entered.and_then(Entered::full_record),
                "none" => Some(json!({ "capture_level": "none" })),
                "prescription_reference" => entered.and_then(Entered::reference),
                // An acknowledgement, and any level this version does not know (Q-055).
                _ => {
                    needs_tap = true;
                    Some(json!({ "capture_level": ACKNOWLEDGEMENT, "acknowledged": true }))
                }
            };
            match rx {
                Some(rx) => line.rx = rx,
                None => unprescribed.push(line.product_id),
            }
        }
        if !unprescribed.is_empty() {
            unprescribed.dedup();
            return Err(Error::PrescriptionRequired {
                product_ids: unprescribed,
            });
        }
        if needs_tap && !sale.medicines_checked {
            return Err(Error::MedicinesNotChecked);
        }

        self.name_substitutes(sale, lines)?;
        let dispensed = |l: &PricedLine| l.controlled || l.substitution.is_some();
        if lines.iter().any(dispensed) {
            let dispenser = self.dispenser_of(sale)?;
            for line in lines.iter_mut().filter(|l| dispensed(l)) {
                line.dispensed_by_user_id = Some(dispenser);
            }
        }
        Ok(())
    }

    /// The cashier, or the user named who has just entered their PIN (PRM-3, Q-238).
    fn dispenser_of(&self, sale: &SaleInput) -> Result<i64, Error> {
        match sale.dispensed_by_user_id {
            None => Ok(sale.cashier_user_id),
            Some(id) if id == sale.cashier_user_id || Some(id) == self.lock.dispenser() => Ok(id),
            Some(_) => Err(Error::Forbidden(
                "the person who dispensed must enter their own PIN".into(),
            )),
        }
    }

    /// Another user enters their own PIN, checked offline like `unlock`, to be named as dispenser on
    /// the next bill. The cashier stays signed in. Forgotten once a bill is saved and when the
    /// counter locks (PRM-3, Q-238).
    pub fn confirm_dispenser(&mut self, user_id: i64, pin: &str) -> Result<(), Error> {
        if self.lock.is_locked(self.clock.monotonic()) {
            return Err(Error::Locked);
        }
        self.check_pin(user_id, pin)?;
        self.lock.set_dispenser(Some(user_id));
        Ok(())
    }

    /// Prescribers whose name or registration number contains the text, by name; none for an empty
    /// search (RX-4, Q-237). Offline.
    pub fn search_prescribers(&self, query: &str) -> Result<Vec<Prescriber>, Error> {
        let needle = query.trim().to_lowercase();
        if needle.is_empty() {
            return Ok(Vec::new());
        }
        let mut stmt = self.db.conn.prepare(
            "SELECT name, registration_number FROM prescribers ORDER BY name, registration_number, id",
        )?;
        let rows = stmt.query_map([], |r| {
            Ok(Prescriber {
                name: r.get(0)?,
                registration_number: r.get(1)?,
            })
        })?;
        let mut found = Vec::new();
        for row in rows {
            let prescriber = row?;
            if prescriber.name.to_lowercase().contains(&needle)
                || prescriber
                    .registration_number
                    .to_lowercase()
                    .contains(&needle)
            {
                found.push(prescriber);
                if found.len() == SEARCH_LIMIT {
                    break;
                }
            }
        }
        Ok(found)
    }
}
