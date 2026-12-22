//! Substitutes by salt (SAF-3, PRM-3; Q-249 to Q-252): the other brands of the same verified medicine
//! concept, and a qualified person's confirmation of one of them, offline. Nothing is replaced
//! without that confirmation, and it holds for that pair of products on one bill.

use super::*;

/// Another brand of the same medicine (SAF-3, Q-249).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Substitute {
    pub product_id: i64,
    pub name: String,
    /// Saleable base units; None for a product not counted, whose stock is unknown (STK-7).
    pub stock: Option<i64>,
}

/// A substitute a qualified person confirmed.
#[derive(Clone, Debug, PartialEq, Eq)]
pub(super) struct Confirmed {
    pub(super) requested_product_id: i64,
    pub(super) product_id: i64,
    pub(super) confirmed_by_user_id: i64,
}

impl Pos {
    /// The other products of the product's verified concept: in stock first, then those whose stock
    /// is unknown, then those with none, each by name. Empty for a medicine not linked or not
    /// classified (Q-249).
    pub fn substitutes(&self, product_id: i64) -> Result<Vec<Substitute>, Error> {
        let mut stmt = self.db.conn.prepare(
            "SELECT p.id, p.name, coalesce(s.counted, 0)
             FROM products asked
             JOIN products p ON p.substitute_concept_id = asked.substitute_concept_id AND p.id <> asked.id
             LEFT JOIN stock s ON s.product_id = p.id AND s.stock_state = 'saleable'
             WHERE asked.id = ?1 AND EXISTS (SELECT 1 FROM packs k WHERE k.product_id = p.id)
             ORDER BY p.name, p.id",
        )?;
        let rows = stmt.query_map(params![product_id], |r| {
            Ok((
                r.get::<_, i64>(0)?,
                r.get::<_, String>(1)?,
                r.get::<_, bool>(2)?,
            ))
        })?;
        let mut found = Vec::new();
        for row in rows {
            let (product_id, name, counted) = row?;
            let stock = if counted {
                Some(self.stock(product_id)?)
            } else {
                None
            };
            found.push(Substitute {
                product_id,
                name,
                stock,
            });
        }
        found.sort_by_key(|s| match s.stock {
            Some(units) if units > 0 => 0,
            None => 1,
            Some(_) => 2,
        });
        Ok(found)
    }

    /// A qualified person confirms selling `product_id` in place of `requested_product_id`: with
    /// their own PIN, checked offline like `unlock`, or without one when they are the user signed in
    /// (Q-251). Returns the confirmation a line names in `SaleLineInput.substitution`. The cashier
    /// stays signed in.
    pub fn confirm_substitute(
        &mut self,
        requested_product_id: i64,
        product_id: i64,
        user_id: i64,
        pin: Option<&str>,
    ) -> Result<String, Error> {
        let Some(signed_in) = self.lock.user(self.clock.monotonic()) else {
            return Err(Error::Locked);
        };
        if !self
            .substitutes(requested_product_id)?
            .iter()
            .any(|s| s.product_id == product_id)
        {
            return Err(Error::Invalid(
                "not the same medicine, or not verified yet".into(),
            ));
        }
        let role: Option<String> = self
            .db
            .conn
            .query_row(
                "SELECT role FROM cashiers WHERE user_id = ?1",
                params![user_id],
                |r| r.get(0),
            )
            .optional()?;
        if role.as_deref() != Some("qp") {
            return Err(Error::Forbidden(
                "only a qualified person confirms a substitute".into(),
            ));
        }
        match pin {
            Some(pin) => self.check_pin(user_id, pin)?,
            None if signed_in == user_id => {}
            None => {
                return Err(Error::Forbidden(
                    "the qualified person must enter their own PIN".into(),
                ))
            }
        }
        let id = uuid::Uuid::now_v7().to_string();
        self.confirmed_substitutes.insert(
            id.clone(),
            Confirmed {
                requested_product_id,
                product_id,
                confirmed_by_user_id: user_id,
            },
        );
        Ok(id)
    }

    /// Fills in the substitution of each line that names a confirmation, in the order of
    /// `sale.lines`. Refuses one that is unknown or for another product.
    pub(super) fn name_substitutes(
        &self,
        sale: &SaleInput,
        lines: &mut [PricedLine],
    ) -> Result<(), Error> {
        for (line, input) in lines.iter_mut().zip(&sale.lines) {
            let Some(id) = &input.substitution else {
                continue;
            };
            let confirmed = self
                .confirmed_substitutes
                .get(id)
                .filter(|c| c.product_id == line.product_id)
                .ok_or_else(|| {
                    Error::Forbidden("a qualified person must confirm the substitute".into())
                })?;
            line.substitution = Some(confirmed.clone());
        }
        Ok(())
    }
}
