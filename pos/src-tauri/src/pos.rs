//! The shell: registration, sales, printing and sync (SYN-2, SYN-3, SYN-5; envelope.md,
//! sale.schema.json, sync-api.yaml).

use std::path::Path;
use std::time::SystemTime;

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signer, SigningKey};
use rusqlite::{params, OptionalExtension, TransactionBehavior};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};

use crate::clock;
use crate::db::{HeldDocument, LocalDb};
use crate::keystore::KeyStore;
use crate::printer::{self, Printer, Receipt, ReceiptLine};
use crate::transport::{HttpRequest, Transport};
use crate::Error;

/// Name of the device's Ed25519 private key in secure storage (SYN-7).
pub const SIGNING_KEY: &str = "pharmica-pos-device-signing-key";

/// A batch holds at most 100 documents (Q-045).
const BATCH_SIZE: usize = 100;

/// Acknowledged documents are kept for 14 days (SYN-5).
const RETENTION_SECONDS: i64 = 14 * 86_400;

const MAX_QUANTITY: i64 = 1_000_000;

/// The inputs for the pack MRP of an unconfirmed batch (STK-2 pricing, Q-060, Q-061): the
/// lowest printed MRP among the product's synced batches that are not presumed gone (NULL with
/// no such batch), the product's largest pack_units, and the pack's reference MRP. Expects the
/// pack as `k`; yields three columns.
const MRP_SQL: &str = "(SELECT min(b.printed_mrp_paisa) FROM batches b
         WHERE b.product_id = k.product_id AND b.presumed_gone = 0),
        (SELECT max(k2.pack_units) FROM packs k2 WHERE k2.product_id = k.product_id),
        k.reference_mrp_paisa";

/// The pack MRP: a batch's printed MRP is for the product's largest pack, prorated to a smaller
/// pack as `intdiv(printed MRP x pack_units, largest pack_units)`, rounded down (Q-061); with
/// no batch, the pack's reference MRP (Q-060).
fn pack_mrp(
    batch_mrp_paisa: Option<i64>,
    pack_units: i64,
    largest_pack_units: i64,
    reference_mrp_paisa: i64,
) -> Result<i64, Error> {
    let Some(batch_mrp) = batch_mrp_paisa else {
        return Ok(reference_mrp_paisa);
    };
    if pack_units < 1 || largest_pack_units < pack_units {
        return Err(Error::Invalid("pack_units out of range".into()));
    }
    let mrp = i128::from(batch_mrp) * i128::from(pack_units) / i128::from(largest_pack_units);
    i64::try_from(mrp).map_err(|_| Error::Invalid("pack MRP too large".into()))
}

/// The pack price: the branch price when there is one, never above the pack MRP (SAF-2).
fn pack_price(branch_price_paisa: Option<i64>, pack_mrp_paisa: i64) -> i64 {
    branch_price_paisa.map_or(pack_mrp_paisa, |p| p.min(pack_mrp_paisa))
}

/// `intdiv(quantity_base_units x pack_price_paisa, pack_units)` in integers: rounded down once
/// for the line, never above the exact amount (SAF-2, Q-059).
fn line_amount_paisa(quantity: i64, pack_price_paisa: i64, pack_units: i64) -> Result<i64, Error> {
    if pack_units < 1 {
        return Err(Error::Invalid("pack_units must be at least 1".into()));
    }
    let amount = i128::from(quantity) * i128::from(pack_price_paisa) / i128::from(pack_units);
    i64::try_from(amount).map_err(|_| Error::Invalid("line amount too large".into()))
}

/// The device identity issued at registration (sync-api.yaml RegisterResponse).
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Identity {
    pub device_id: i64,
    pub branch_code: String,
    pub device_code: String,
    pub install_epoch: i64,
    pub device_token: String,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct SaleLineInput {
    pub pack_id: i64,
    pub quantity_base_units: i64,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct SaleInput {
    pub cashier_user_id: i64,
    pub lines: Vec<SaleLineInput>,
}

/// A saved sale; `printed` is false when the printer failed (the sale stays saved).
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CompletedSale {
    pub doc_id: String,
    pub receipt_number: String,
    pub install_epoch: i64,
    pub device_sequence: i64,
    pub total_paisa: i64,
    pub printed: bool,
}

/// A sellable pack from synced state, priced at the branch price or the MRP.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CatalogPack {
    pub pack_id: i64,
    pub product_id: i64,
    pub name: String,
    pub gtin: Option<String>,
    pub pack_units: i64,
    pub pack_price_paisa: i64,
}

struct PricedLine {
    line_id: String,
    product_id: i64,
    pack_id: i64,
    name: String,
    conversion_version: i64,
    quantity: i64,
    pack_units: i64,
    pack_mrp_paisa: i64,
    pack_price_paisa: i64,
    amount_paisa: i64,
}

pub struct Pos {
    db: LocalDb,
    keys: Box<dyn KeyStore>,
    printer: Box<dyn Printer>,
    transport: Box<dyn Transport>,
    utc_offset_minutes: i32,
}

impl Pos {
    pub fn open(
        db_path: &Path,
        keys: Box<dyn KeyStore>,
        printer: Box<dyn Printer>,
        transport: Box<dyn Transport>,
    ) -> Result<Pos, Error> {
        let db = LocalDb::open(db_path, keys.as_ref())?;
        Ok(Pos {
            db,
            keys,
            printer,
            transport,
            utc_offset_minutes: 0,
        })
    }

    /// The counter's UTC offset, for `occurred_at` and the business date (from the front end).
    pub fn set_utc_offset_minutes(&mut self, minutes: i32) {
        self.utc_offset_minutes = minutes.clamp(-14 * 60, 14 * 60);
    }

    pub fn identity(&self) -> Result<Option<Identity>, Error> {
        match self.db.meta("identity")? {
            Some(json) => Ok(Some(serde_json::from_str(&json)?)),
            None => Ok(None),
        }
    }

    fn require_identity(&self) -> Result<Identity, Error> {
        self.identity()?.ok_or(Error::NotRegistered)
    }

    pub fn held_documents(&self) -> Result<Vec<HeldDocument>, Error> {
        self.db.held_documents()
    }

    /// Registers with a one-time enrolment code: a new Ed25519 key for this install, the
    /// identity and epoch from the server (SYN-3, SYN-7). Earlier epochs' documents stay held.
    pub fn register(&mut self, code: &str) -> Result<Identity, Error> {
        let signing = SigningKey::generate(&mut rand::rngs::OsRng);
        let body = json!({
            "enrolment_code": code,
            "public_key": URL_SAFE_NO_PAD.encode(signing.verifying_key().to_bytes()),
        });
        let response = self.call(
            "POST",
            "/devices/register",
            vec![],
            None,
            Some(serde_json::to_vec(&body)?),
        )?;
        let reply = Self::ok_json(response.0, &response.1)?;
        let identity = Identity {
            device_id: int(&reply, "device_id")?,
            branch_code: string(&reply, "branch_code")?,
            device_code: string(&reply, "device_code")?,
            install_epoch: int(&reply, "install_epoch")?,
            device_token: string(&reply, "device_token")?,
        };

        self.keys
            .set(SIGNING_KEY, &signing.to_bytes())
            .map_err(Error::KeyStore)?;
        self.db
            .set_meta("identity", &serde_json::to_string(&identity)?)?;
        // A new install pulls full state on its next sync.
        self.db.delete_meta("cursor")?;
        self.observe_server_epoch(&reply)?;
        Ok(identity)
    }

    /// Packs that can be sold, from synced state.
    pub fn catalog(&self) -> Result<Vec<CatalogPack>, Error> {
        let sql = format!(
            "SELECT k.id, k.product_id, p.name, k.gtin, k.pack_units, {MRP_SQL}, pp.selling_price_paisa
             FROM packs k JOIN products p ON p.id = k.product_id
             LEFT JOIN pack_prices pp ON pp.pack_id = k.id
             ORDER BY p.name, k.id"
        );
        let mut stmt = self.db.conn.prepare(&sql)?;
        let rows = stmt.query_map([], |r| {
            Ok((
                r.get::<_, i64>(0)?,
                r.get::<_, i64>(1)?,
                r.get::<_, String>(2)?,
                r.get::<_, Option<String>>(3)?,
                r.get::<_, i64>(4)?,
                r.get::<_, Option<i64>>(5)?,
                r.get::<_, i64>(6)?,
                r.get::<_, i64>(7)?,
                r.get::<_, Option<i64>>(8)?,
            ))
        })?;
        let mut packs = Vec::new();
        for row in rows {
            let (
                pack_id,
                product_id,
                name,
                gtin,
                pack_units,
                batch_mrp,
                largest,
                reference,
                branch,
            ) = row?;
            let mrp = pack_mrp(batch_mrp, pack_units, largest, reference)?;
            packs.push(CatalogPack {
                pack_id,
                product_id,
                name,
                gtin,
                pack_units,
                pack_price_paisa: pack_price(branch, mrp),
            });
        }
        Ok(packs)
    }

    /// Saved saleable stock in base units: the server's snapshot, less this device's own
    /// sales above its posted-through mark for their epoch (sync-api.yaml getState).
    pub fn stock(&self, product_id: i64) -> Result<i64, Error> {
        let device_id = self.identity()?.map(|i| i.device_id).unwrap_or(0);
        let snapshot: i64 = self
            .db
            .conn
            .query_row(
                "SELECT quantity_base_units FROM stock WHERE product_id = ?1 AND stock_state = 'saleable'",
                params![product_id],
                |r| r.get(0),
            )
            .optional()?
            .unwrap_or(0);
        let unposted: i64 = self.db.conn.query_row(
            "SELECT coalesce(sum(l.quantity_base_units), 0)
             FROM document_lines l
             JOIN documents d ON d.doc_id = l.doc_id
             LEFT JOIN posted_through t ON t.device_id = ?2 AND t.install_epoch = d.install_epoch
             WHERE l.product_id = ?1 AND d.device_sequence > coalesce(t.device_sequence, 0)",
            params![product_id, device_id],
            |r| r.get(0),
        )?;
        Ok(snapshot - unposted)
    }

    /// Builds, signs and saves the sale in one committed, fully synced transaction, then prints
    /// it (SYN-2). A sale that cannot be saved is not completed and prints nothing; a print
    /// failure leaves the saved sale in place. Never calls the transport.
    pub fn complete_sale(&mut self, sale: &SaleInput) -> Result<CompletedSale, Error> {
        let identity = self.require_identity()?;
        let seed = self
            .keys
            .get(SIGNING_KEY)
            .map_err(Error::KeyStore)?
            .ok_or(Error::NotRegistered)?;
        let seed: [u8; 32] = seed
            .get(..32)
            .and_then(|s| s.try_into().ok())
            .ok_or_else(|| Error::KeyStore("the device key is not 32 bytes".into()))?;
        let signing = SigningKey::from_bytes(&seed);

        if sale.cashier_user_id < 1 {
            return Err(Error::Invalid("cashier_user_id must be a server ID".into()));
        }
        if sale.lines.is_empty() || sale.lines.len() > 500 {
            return Err(Error::Invalid("a sale has 1 to 500 lines".into()));
        }
        let lines = sale
            .lines
            .iter()
            .map(|l| self.price(l))
            .collect::<Result<Vec<_>, _>>()?;
        let total_paisa = lines
            .iter()
            .try_fold(0i64, |sum, l| sum.checked_add(l.amount_paisa))
            .ok_or_else(|| Error::Invalid("bill total too large".into()))?;

        let now = SystemTime::now();
        let (occurred_at, business_date) = clock::local(now, self.utc_offset_minutes);
        let captured_offline = self.db.meta("online")?.as_deref() != Some("1");
        let doc_id = uuid::Uuid::now_v7().to_string();
        let epoch = identity.install_epoch;

        let tx = self
            .db
            .conn
            .transaction_with_behavior(TransactionBehavior::Immediate)?;

        let sequence: i64 = tx
            .query_row(
                "SELECT last_sequence FROM sequences WHERE install_epoch = ?1",
                params![epoch],
                |r| r.get(0),
            )
            .optional()?
            .unwrap_or(0)
            + 1;
        let receipt_number = format!(
            "{}-{}-E{}-{:06}",
            identity.branch_code, identity.device_code, epoch, sequence
        );

        // A minimal device shift: one per business date, only to fill the envelope (SYN-6, SYN-8 later).
        let shift_id = match (
            meta_in(&tx, "shift_id")?,
            meta_in(&tx, "shift_business_date")?,
        ) {
            (Some(id), Some(date)) if date == business_date => id,
            _ => {
                let id = uuid::Uuid::now_v7().to_string();
                set_meta_in(&tx, "shift_id", &id)?;
                set_meta_in(&tx, "shift_business_date", &business_date)?;
                id
            }
        };

        let body_lines: Vec<Value> = lines
            .iter()
            .map(|l| {
                json!({
                    "line_id": l.line_id,
                    "item": { "kind": "product", "product_id": l.product_id, "pack_id": l.pack_id, "conversion_version": l.conversion_version },
                    "quantity_base_units": l.quantity,
                    "pack_units": l.pack_units,
                    "pack_mrp_paisa": l.pack_mrp_paisa,
                    "pack_price_paisa": l.pack_price_paisa,
                    "line_amount_paisa": l.amount_paisa,
                    "discount_paisa": 0,
                    "batch_source": "unconfirmed",
                    "tax_treatment": { "profile": "unregistered_retailer", "output_tax_paisa": 0 },
                    "rx": { "capture_level": "none" },
                })
            })
            .collect();
        let tenders: Vec<Value> = if total_paisa > 0 {
            vec![json!({ "method": "cash", "amount_paisa": total_paisa })]
        } else {
            vec![]
        };
        let document = json!({
            "doc_id": doc_id,
            "doc_type": "sale",
            "schema_version": 1,
            "install_epoch": epoch,
            "device_sequence": sequence,
            "receipt_number": receipt_number,
            "captured_offline": captured_offline,
            "occurred_at": occurred_at,
            "business_date": business_date,
            "shift_id": shift_id,
            "body": {
                "cashier_user_id": sale.cashier_user_id,
                "lines": body_lines,
                "tenders": tenders,
                "cash_rounding_paisa": 0,
                "total_paisa": total_paisa,
            },
        });
        // These bytes are kept and re-sent unchanged forever (TXN-2).
        let bytes = serde_json::to_vec(&document)?;
        let signature = signing.sign(&bytes).to_bytes().to_vec();

        tx.execute(
            "INSERT INTO documents (doc_id, install_epoch, device_sequence, receipt_number, bytes, signature, saved_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
            params![doc_id, epoch, sequence, receipt_number, bytes, signature, clock::unix_seconds(now)],
        )?;
        for l in &lines {
            tx.execute(
                "INSERT INTO document_lines (doc_id, line_id, product_id, quantity_base_units) VALUES (?1, ?2, ?3, ?4)",
                params![doc_id, l.line_id, l.product_id, l.quantity],
            )?;
        }
        tx.execute(
            "INSERT INTO sequences (install_epoch, last_sequence) VALUES (?1, ?2)
             ON CONFLICT (install_epoch) DO UPDATE SET last_sequence = excluded.last_sequence",
            params![epoch, sequence],
        )?;
        // synchronous = FULL: the commit is on disk when this returns.
        tx.commit()?;

        let receipt = Receipt {
            receipt_number: receipt_number.clone(),
            occurred_at,
            lines: lines
                .iter()
                .map(|l| ReceiptLine {
                    name: l.name.clone(),
                    quantity_base_units: l.quantity,
                    amount_paisa: l.amount_paisa,
                })
                .collect(),
            total_paisa,
        };
        let printed = self.printer.print(&printer::escpos(&receipt)).is_ok();

        Ok(CompletedSale {
            doc_id,
            receipt_number,
            install_epoch: epoch,
            device_sequence: sequence,
            total_paisa,
            printed,
        })
    }

    /// Price of one line. The pack MRP is the lowest MRP that may be on hand, prorated from the
    /// product's largest pack (STK-2, Q-060, Q-061; no
    /// batch is scanned or picked in this slice); the pack price is the branch price, never
    /// above that MRP; the amount is rounded down once for the line (SAF-2, Q-059).
    fn price(&self, line: &SaleLineInput) -> Result<PricedLine, Error> {
        if line.quantity_base_units < 1 || line.quantity_base_units > MAX_QUANTITY {
            return Err(Error::Invalid(format!(
                "quantity must be 1 to {MAX_QUANTITY} base units"
            )));
        }
        let sql = format!(
            "SELECT k.product_id, p.name, k.conversion_version, k.pack_units, {MRP_SQL}, pp.selling_price_paisa
             FROM packs k JOIN products p ON p.id = k.product_id
             LEFT JOIN pack_prices pp ON pp.pack_id = k.id
             WHERE k.id = ?1"
        );
        let row = self
            .db
            .conn
            .query_row(&sql, params![line.pack_id], |r| {
                Ok((
                    r.get::<_, i64>(0)?,
                    r.get::<_, String>(1)?,
                    r.get::<_, i64>(2)?,
                    r.get::<_, i64>(3)?,
                    r.get::<_, Option<i64>>(4)?,
                    r.get::<_, i64>(5)?,
                    r.get::<_, i64>(6)?,
                    r.get::<_, Option<i64>>(7)?,
                ))
            })
            .optional()?
            .ok_or(Error::UnknownPack(line.pack_id))?;
        let (
            product_id,
            name,
            conversion_version,
            pack_units,
            batch_mrp,
            largest,
            reference,
            branch_price,
        ) = row;
        let mrp = pack_mrp(batch_mrp, pack_units, largest, reference)?;
        let price = pack_price(branch_price, mrp);
        let amount = line_amount_paisa(line.quantity_base_units, price, pack_units)?;
        Ok(PricedLine {
            line_id: uuid::Uuid::now_v7().to_string(),
            product_id,
            pack_id: line.pack_id,
            name,
            conversion_version,
            quantity: line.quantity_base_units,
            pack_units,
            pack_mrp_paisa: mrp,
            pack_price_paisa: price,
            amount_paisa: amount,
        })
    }

    /// Deletes documents acknowledged more than 14 days before `now`; unacknowledged documents
    /// are never deleted (SYN-5).
    pub fn purge_acknowledged(&mut self, now: SystemTime) -> Result<usize, Error> {
        let cutoff = clock::unix_seconds(now) - RETENTION_SECONDS;
        let tx = self.db.conn.transaction()?;
        tx.execute(
            "DELETE FROM document_lines WHERE doc_id IN
                (SELECT doc_id FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1)",
            params![cutoff],
        )?;
        let purged = tx.execute(
            "DELETE FROM documents WHERE acknowledged_at IS NOT NULL AND acknowledged_at < ?1",
            params![cutoff],
        )?;
        tx.commit()?;
        Ok(purged)
    }

    /// Sends every unacknowledged document (batches of at most 100, the exact bytes first
    /// saved), then pulls state from the stored cursor. If the server epoch changed, every held
    /// document is sent again and full state is pulled (SYN-5).
    pub fn sync(&mut self) -> Result<(), Error> {
        let identity = self.require_identity()?;
        let mut epoch_changed = false;

        let result = self
            .send_held(&identity, &mut epoch_changed)
            .and_then(|_| self.pull_state(&identity, &mut epoch_changed));
        let result = if epoch_changed {
            result
                .and_then(|_| self.send_held(&identity, &mut epoch_changed))
                .and_then(|_| self.pull_state(&identity, &mut epoch_changed))
        } else {
            result
        };

        let reached = !matches!(result, Err(Error::Offline(_)));
        self.db
            .set_meta("online", if reached { "1" } else { "0" })?;
        result
    }

    fn send_held(&mut self, identity: &Identity, epoch_changed: &mut bool) -> Result<(), Error> {
        let held: Vec<HeldDocument> = self
            .db
            .held_documents()?
            .into_iter()
            .filter(|d| !d.acknowledged)
            .collect();

        for batch in held.chunks(BATCH_SIZE) {
            let items: Vec<Value> = batch
                .iter()
                .map(|d| {
                    json!({
                        "doc_id": d.doc_id,
                        "doc_type": "sale",
                        "schema_version": 1,
                        "install_epoch": d.install_epoch,
                        "device_sequence": d.device_sequence,
                        "bytes": URL_SAFE_NO_PAD.encode(&d.bytes),
                        "signature": URL_SAFE_NO_PAD.encode(&d.signature),
                    })
                })
                .collect();
            let body = serde_json::to_vec(&json!({ "documents": items }))?;
            let (status, raw) = self.call(
                "POST",
                "/sync/documents",
                vec![],
                Some(identity.device_token.clone()),
                Some(body),
            )?;
            let reply = Self::ok_json(status, &raw)?;
            if self.observe_server_epoch(&reply)? {
                *epoch_changed = true;
            }

            let results = reply
                .get("results")
                .and_then(Value::as_array)
                .ok_or_else(|| Error::Protocol("results missing".into()))?;
            let now = clock::unix_seconds(SystemTime::now());
            // Results are in request order (sync-api.yaml DocumentResult).
            for (document, result) in batch.iter().zip(results) {
                let status = result.get("status").and_then(Value::as_str).unwrap_or("");
                let same_doc =
                    result.get("doc_id").and_then(Value::as_str) == Some(document.doc_id.as_str());
                let hash = hex(&Sha256::digest(&document.bytes));
                let same_hash =
                    result.pointer("/ack/sha256").and_then(Value::as_str) == Some(hash.as_str());
                // Only an acknowledgement of these exact bytes means "backed up" (TXN-1, TXN-2).
                if matches!(status, "acknowledged" | "duplicate") && same_doc && same_hash {
                    self.db.conn.execute(
                        "UPDATE documents SET acknowledged_at = ?2 WHERE doc_id = ?1",
                        params![document.doc_id, now],
                    )?;
                }
            }
        }
        Ok(())
    }

    fn pull_state(&mut self, identity: &Identity, epoch_changed: &mut bool) -> Result<(), Error> {
        let cursor = self.db.meta("cursor")?;
        let query = cursor
            .iter()
            .map(|c| ("cursor".to_string(), c.clone()))
            .collect();
        let (status, raw) = self.call(
            "GET",
            "/sync/state",
            query,
            Some(identity.device_token.clone()),
            None,
        )?;
        let reply = Self::ok_json(status, &raw)?;
        if self.observe_server_epoch(&reply)? {
            // Changes since a cursor from before a restore cannot be trusted; pull full state.
            *epoch_changed = true;
            if cursor.is_some() {
                return Ok(());
            }
        }

        let full = reply
            .get("full")
            .and_then(Value::as_bool)
            .unwrap_or(cursor.is_none());
        let next_cursor = string(&reply, "cursor")?;
        let changes = reply
            .get("changes")
            .ok_or_else(|| Error::Protocol("changes missing".into()))?;

        let tx = self.db.conn.transaction()?;
        if full {
            tx.execute_batch(
                "DELETE FROM products; DELETE FROM packs; DELETE FROM pack_prices;
                 DELETE FROM batches; DELETE FROM stock;",
            )?;
        }
        for p in list(changes, "products") {
            tx.execute(
                "INSERT OR REPLACE INTO products (id, name, linked, capture_level, controlled) VALUES (?1, ?2, ?3, ?4, ?5)",
                params![int(p, "id")?, string(p, "name")?, boolean(p, "linked"), string(p, "capture_level")?, boolean(p, "controlled")],
            )?;
        }
        for k in list(changes, "packs") {
            tx.execute(
                "INSERT OR REPLACE INTO packs (id, product_id, gtin, pack_units, conversion_version, reference_mrp_paisa)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
                params![
                    int(k, "id")?,
                    int(k, "product_id")?,
                    k.get("gtin").and_then(Value::as_str),
                    int(k, "pack_units")?,
                    int(k, "conversion_version")?,
                    int(k, "reference_mrp_paisa")?
                ],
            )?;
        }
        for pp in list(changes, "pack_prices") {
            tx.execute(
                "INSERT OR REPLACE INTO pack_prices (pack_id, selling_price_paisa) VALUES (?1, ?2)",
                params![int(pp, "pack_id")?, int(pp, "selling_price_paisa")?],
            )?;
        }
        for b in list(changes, "batches") {
            tx.execute(
                "INSERT OR REPLACE INTO batches (batch_id, product_id, number, expiry, printed_mrp_paisa, presumed_gone, recalled)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
                params![
                    int(b, "batch_id")?,
                    int(b, "product_id")?,
                    string(b, "number")?,
                    string(b, "expiry")?,
                    int(b, "printed_mrp_paisa")?,
                    boolean(b, "presumed_gone"),
                    boolean(b, "recalled")
                ],
            )?;
        }
        for s in list(changes, "stock_snapshot") {
            tx.execute(
                "INSERT OR REPLACE INTO stock (product_id, stock_state, quantity_base_units) VALUES (?1, ?2, ?3)",
                params![int(s, "product_id")?, string(s, "stock_state")?, int(s, "quantity_base_units")?],
            )?;
        }
        for d in list(changes, "deletions") {
            let sql = match d.get("entity").and_then(Value::as_str) {
                Some("product") => "DELETE FROM products WHERE id = ?1",
                Some("pack") => "DELETE FROM packs WHERE id = ?1",
                Some("pack_price") => "DELETE FROM pack_prices WHERE pack_id = ?1",
                Some("batch") => "DELETE FROM batches WHERE batch_id = ?1",
                _ => continue,
            };
            tx.execute(sql, params![int(d, "id")?])?;
        }
        tx.execute("DELETE FROM posted_through", [])?;
        for m in list(&reply, "posted_through") {
            tx.execute(
                "INSERT OR REPLACE INTO posted_through (device_id, install_epoch, device_sequence) VALUES (?1, ?2, ?3)",
                params![int(m, "device_id")?, int(m, "install_epoch")?, int(m, "device_sequence")?],
            )?;
        }
        set_meta_in(&tx, "cursor", &next_cursor)?;
        tx.commit()?;
        Ok(())
    }

    /// Records the server epoch from a response. On a change, every held document becomes
    /// unacknowledged (to be sent again) and the cursor is dropped (SYN-5). Returns whether it changed.
    fn observe_server_epoch(&mut self, reply: &Value) -> Result<bool, Error> {
        let Some(epoch) = reply.get("server_epoch").and_then(Value::as_i64) else {
            return Ok(false);
        };
        let known = self.db.meta("server_epoch")?;
        self.db.set_meta("server_epoch", &epoch.to_string())?;
        match known {
            Some(known) if known != epoch.to_string() => {
                self.db
                    .conn
                    .execute("UPDATE documents SET acknowledged_at = NULL", [])?;
                self.db.delete_meta("cursor")?;
                Ok(true)
            }
            _ => Ok(false),
        }
    }

    fn call(
        &self,
        method: &str,
        path: &str,
        query: Vec<(String, String)>,
        bearer: Option<String>,
        body: Option<Vec<u8>>,
    ) -> Result<(u16, Vec<u8>), Error> {
        let response = self
            .transport
            .send(HttpRequest {
                method: method.to_string(),
                path: path.to_string(),
                query,
                bearer,
                body,
            })
            .map_err(Error::Offline)?;
        Ok((response.status, response.body))
    }

    fn ok_json(status: u16, body: &[u8]) -> Result<Value, Error> {
        let value: Value = serde_json::from_slice(body).unwrap_or(Value::Null);
        if status != 200 {
            let error = value
                .get("error")
                .and_then(Value::as_str)
                .unwrap_or("unknown")
                .to_string();
            return Err(Error::Server { status, error });
        }
        if !value.is_object() {
            return Err(Error::Protocol("the response is not a JSON object".into()));
        }
        Ok(value)
    }
}

fn meta_in(tx: &rusqlite::Transaction<'_>, key: &str) -> Result<Option<String>, Error> {
    Ok(tx
        .query_row("SELECT value FROM meta WHERE key = ?1", params![key], |r| {
            r.get(0)
        })
        .optional()?)
}

fn set_meta_in(tx: &rusqlite::Transaction<'_>, key: &str, value: &str) -> Result<(), Error> {
    tx.execute(
        "INSERT INTO meta (key, value) VALUES (?1, ?2)
         ON CONFLICT (key) DO UPDATE SET value = excluded.value",
        params![key, value],
    )?;
    Ok(())
}

fn list<'a>(value: &'a Value, key: &str) -> impl Iterator<Item = &'a Value> {
    value
        .get(key)
        .and_then(Value::as_array)
        .into_iter()
        .flatten()
}

fn int(value: &Value, key: &str) -> Result<i64, Error> {
    value
        .get(key)
        .and_then(Value::as_i64)
        .ok_or_else(|| Error::Protocol(format!("{key} is not an integer")))
}

fn string(value: &Value, key: &str) -> Result<String, Error> {
    value
        .get(key)
        .and_then(Value::as_str)
        .map(str::to_string)
        .ok_or_else(|| Error::Protocol(format!("{key} is not a string")))
}

fn boolean(value: &Value, key: &str) -> bool {
    value.get(key).and_then(Value::as_bool).unwrap_or(false)
}

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}
