# Costing worked examples (ENG-2), provisional

Status: **provisional**. Prepared 2026-12-12 by Claude, acting as the accountant at the owner's request (Q-091), so slice 5 can be built and shown before an accountant is engaged. A qualified accountant must review every example before a store relies on the product alone (plan.md gates). Disputed treatments go on the unresolved list at the end.

These examples are the expected results for the slice 5 tests. All money is integer paisa (Rs 1 = 100 paisa); all quantities are integer base units (here, tablets).

## The method

Each product and branch keeps a **cost state**:

- `Q`: saleable on-hand quantity (the `stock_balances` saleable row).
- `V`: stock value in paisa.
- `rate`: a pair `(amount_paisa, units)` used when `Q ≤ 0`; it is `(V, Q)` whenever `Q > 0` after a posting, and the receipt's `(cost, units)` after a receipt into zero or negative stock.

Rules:

1. **Receipt cost** of a purchase line = billed units × rate − discounts + tax that is not recoverable. **Receipt units** = billed + bonus units, in base units.
2. **Rounding**: a single rounding to the nearest paisa, halves away from zero, wherever a division happens. `V` is the authority, so rounding never accumulates: selling every remaining unit always costs exactly `V`.
3. **Receipt into positive stock** (`Q > 0`): `V' = V + cost`, `Q' = Q + units`.
4. **Receipt into zero or negative stock** (`Q ≤ 0`): the new average is the receipt cost per unit. `Q' = Q + units`, `V' = round(cost × Q' / units)`, and `COST_VARIANCE = (V + cost) − V'` (positive means extra cost on the units already sold at the old average). `rate = (cost, units)` if `Q' ≤ 0`.
5. **COGS** for a sale of `q` units, when the sale posts: if `Q > 0`, `round(V × q / Q)`; if `Q ≤ 0`, `round(rate.amount × q / rate.units)`. Then `V' = V − COGS`, `Q' = Q − q`.
6. **Registered tax profile**: purchase tax is input tax, recoverable; it is left out of cost and recorded as an `INPUT_TAX` posting fact (a new category, Q-094). **Unregistered** (the default, D10): purchase tax is part of cost.
7. **Uncounted products** (STK-7): the quantity is unknown, not negative. `V` is not kept (the product is left out of stock value), `rate` is always the last receipt's `(cost, units)`, or the activation trade price `(trade_price_paisa, trade_price_units)` before any receipt (Q-097). COGS = `round(rate.amount × q / rate.units)`, receipts post no variance, and no `NEGATIVE_STOCK` flag is raised (Q-097).
8. A posting fact with amount 0 is not written.
9. A sale line whose product has no rate at all (no receipt, no trade price) posts no COGS and is flagged `NO_COST` (Q-101).
11. **Counts and opening stock** (STK-7, STK-10, slice 5b): an `opening_stock` document and a `stock_count` document post the same way. For an uncounted product the line is its first count (E11): opening units = counted − ledger quantity, `V = round(rate.amount × counted / rate.units)`, `OPENING_BALANCE = V − (receipt costs − COGS since go-live)`, and the product becomes counted. For a counted product the difference `d = counted − Q` is valued like a sale or receipt at the current average (`round(V × d / Q)` if `Q > 0`, else at the rate) and posted as `COUNT_VARIANCE` with the opposite sign (positive is a loss). A bill that happened before a count but posts after it (Q-098) posts its sale as usual, then moves its units back against the count; the same cost goes to `COUNT_VARIANCE` (negative) for a counted product, or to `OPENING_BALANCE` (positive) when the count was the product's first (Q-104). An `opening_stock` line for a product that is already counted is refused (Q-104).
10. An uncounted product's invoice that settles a quick-receive: the rate becomes the whole invoice line's `(cost, units)`, and the difference between the settled units' invoice cost (`round(line cost × quick-received units / line units)`) and their quick-receive cost goes entirely to `COST_VARIANCE`, since on-hand is unknown (Q-102).

## Examples

Product: a tablet sold in boxes of 20 (base unit: tablet).

### E1 Weighted average with bonus, discount and tax (unregistered)

Before: `Q = 40`, `V = 16,000` (Rs 4.00 a tablet).

Invoice line: 5 boxes billed (100 tablets) at Rs 90.00 a box = 45,000; bonus 1 box (20 tablets); discount 5% = 2,250; further tax 427.

- Receipt cost = 45,000 − 2,250 + 427 = **43,177**; units = 120.
- After: `Q = 160`, `V = 59,177` (average about Rs 3.70 a tablet).

Then a sale of 30 tablets posts:

- COGS = round(59,177 × 30 / 160) = round(11,095.69) = **11,096**.
- After: `Q = 130`, `V = 48,081`.

### E2 The same invoice, registered profile

- The 427 tax is recoverable: receipt cost = **42,750**, and an `INPUT_TAX` posting fact of **427**.
- After: `Q = 160`, `V = 58,750`.

### E3 Receipt into zero stock

Before: `Q = 0`, `V = 0`, rate `(4,000, 10)` (Rs 4.00). Receipt: 100 tablets costing 45,000.

- `Q' = 100`, `V' = round(45,000 × 100 / 100) = 45,000`.
- `COST_VARIANCE = (0 + 45,000) − 45,000 = 0`. No fact is written for a zero amount.

### E4 Receipt into negative stock

Before: `Q = −10`, `V = −4,000` (10 tablets sold at Rs 4.00 before stock arrived). Receipt: 100 tablets costing 45,000 (Rs 4.50).

- `Q' = 90`, `V' = round(45,000 × 90 / 100) = 40,500`.
- `COST_VARIANCE = (−4,000 + 45,000) − 40,500 = 500`: the 10 tablets cost Rs 0.50 more each than the average they were sold at.

### E5 Receipt smaller than the negative stock

Before: `Q = −30`, `V = −12,000`. Receipt: 20 tablets costing 9,000 (Rs 4.50).

- `Q' = −10`, `V' = round(9,000 × −10 / 20) = −4,500`.
- `COST_VARIANCE = (−12,000 + 9,000) − (−4,500) = 1,500` (30 tablets × Rs 0.50).
- rate = `(9,000, 20)`.

### E6 Sale beyond stock, then a sale from negative stock

Before: `Q = 20`, `V = 8,000`. A sale of 30 tablets posts (offline, STK-5).

- COGS = round(8,000 × 30 / 20) = **12,000**. After: `Q = −10`, `V = −4,000`, rate `(8,000, 20)`.

A sale of 5 more posts:

- COGS = round(8,000 × 5 / 20) = **2,000**. After: `Q = −15`, `V = −6,000`.

### E7 Rounding never leaves a remainder

Before: `Q = 3`, `V = 1,000`. Three sales of 1 tablet each:

- round(1,000 × 1 / 3) = 333 → `V = 667`, `Q = 2`.
- round(667 × 1 / 2) = round(333.5) = 334 → `V = 333`, `Q = 1`.
- round(333 × 1 / 1) = 333 → `V = 0`, `Q = 0`.

### E8 Quick-receive true-up, on-hand at least the quick-received quantity

Before: `Q = 40`, `V = 16,000`. Quick-receive of 5 boxes (100 tablets) at the last trade price, Rs 85.00 a box: cost 42,500. After: `Q = 140`, `V = 58,500`.

A sale of 30 posts: COGS = round(58,500 × 30 / 140) = round(12,535.71) = 12,536. After: `Q = 110`, `V = 45,964`.

The invoice arrives: the 100 tablets actually cost 45,000. Difference `D = 45,000 − 42,500 = 2,500`. On-hand `H = 110 ≥ 100`.

- `QUICK_RECEIVE_TRUE_UP = round(2,500 × min(100, 110) / 100) = 2,500`, added to `V`.
- `COST_VARIANCE = 2,500 − 2,500 = 0`.
- After: `Q = 110`, `V = 48,464`.

### E9 Quick-receive true-up, on-hand below the quick-received quantity

As E8, but 80 tablets sold before the invoice: COGS = round(58,500 × 80 / 140) = round(33,428.57) = 33,429. After: `Q = 60`, `V = 25,071`.

Invoice: `D = 2,500`, `H = 60`.

- `QUICK_RECEIVE_TRUE_UP = round(2,500 × 60 / 100) = 1,500`, added to `V`.
- `COST_VARIANCE = 2,500 − 1,500 = 1,000`: the cost of the 40 tablets already sold.
- After: `Q = 60`, `V = 26,571`.

### E10 Quick-receive true-up with nothing on hand

As E8, but `H = 0` (or negative) when the invoice arrives: `QUICK_RECEIVE_TRUE_UP = 0`, `COST_VARIANCE = 2,500`.

### E11 Progressive onboarding: an uncounted product and its first count (STK-7)

Activated with trade price Rs 90.00 for a box of 20: rate `(9,000, 20)`. Not counted, so its quantity is unknown, not negative.

- A sale of 6 tablets posts: COGS at the last receipt cost = round(9,000 × 6 / 20) = **2,700**. No `NEGATIVE_STOCK` flag. Ledger quantity: −6.
- A receipt of 100 tablets costing 45,000: **no variance**; rate becomes `(45,000, 100)`. Ledger quantity: 94.
- A sale of 10: COGS = round(45,000 × 10 / 100) = **4,500**. Ledger quantity: 84.
- The product is left out of stock value until counted.

First count: **150** tablets on the shelf.

- Opening units = counted − ledger quantity = 150 − 84 = **66** (counted + sold − received = 150 + 16 − 100). A stock movement of +66 is recorded against opening balance.
- `V = round(45,000 × 150 / 100) = 67,500` at the last receipt cost.
- Value already recorded since go-live = receipts 45,000 − COGS 7,200 = 37,800.
- `OPENING_BALANCE = 67,500 − 37,800 = 29,700` (66 × Rs 4.50).
- The product is now counted: `Q = 150`, `V = 67,500`.

### E12 Count, then a bill that happened before it but posts after it (STK-10)

Counted product before the count: `Q = 100`, `V = 40,000`. At the count, counter W1 has posted through sequence 120; its bill 121 (3 tablets, made before the count) has not synced.

Count: **95** tablets.

- Difference −5: movement −5, `COUNT_VARIANCE = round(40,000 × 5 / 100) = 2,000` (a loss). After: `Q = 95`, `V = 38,000`.

Bill 121 posts later. It happened before the count, so the 3 tablets were already missing from the shelf when counted:

- The sale posts as usual: movement −3, COGS = round(38,000 × 3 / 95) = **1,200**.
- The count is adjusted: movement +3 against the count, `COUNT_VARIANCE` −1,200.
- Net: `Q = 95`, `V = 38,000`; the count's loss is now 2 tablets, 800.

### E13 Uncounted product: an invoice settles a quick-receive (Q-102)

Uncounted product, rate `(9,000, 20)` from activation. Quick-receive of 5 boxes (100 tablets) at the trade price Rs 90.00 a box: cost 45,000; rate becomes `(45,000, 100)`.

- A sale of 30 posts: COGS = round(45,000 × 30 / 100) = **13,500**.

The invoice arrives: 6 boxes (120 tablets) billed at Rs 95.00 = 57,000, settling the 100 quick-received tablets; the extra 20 are received normally.

- Settled part's invoice cost = round(57,000 × 100 / 120) = 47,500. Difference `D = 47,500 − 45,000 = 2,500`.
- `COST_VARIANCE = 2,500` (on-hand is unknown, so none adjusts a value).
- rate = `(57,000, 120)`. A later sale of 10: COGS = round(57,000 × 10 / 120) = **4,750**.

### E14 Opening stock at go-live (STK-7)

A product activated with trade price Rs 90.00 a box of 20 (rate `(9,000, 20)`), no movements yet. The opening stock document lists 200 tablets.

- Opening units = 200 − 0 = 200: movement +200 against opening balance.
- `V = round(9,000 × 200 / 20) = 90,000`; `OPENING_BALANCE = 90,000 − 0 = 90,000`.
- The product is counted: `Q = 200`, `V = 90,000`.

### E15 Count finds more than the ledger (counted product)

Before: `Q = 50`, `V = 20,000`. Count: 53.

- `d = +3`, valued round(20,000 × 3 / 50) = 1,200: movement +3, `COUNT_VARIANCE = −1,200` (a gain).
- After: `Q = 53`, `V = 21,200`.

### E16 Count of a counted product whose ledger is negative

Before: `Q = −5`, `V = −2,000`, rate `(8,000, 20)`. Count: 10.

- `d = +15`, valued at the rate: round(8,000 × 15 / 20) = 6,000. Movement +15, `COUNT_VARIANCE = −6,000`.
- After: `Q = 10`, `V = 4,000`.

### E17 A bill that happened before a first count but posts after it

After E11's first count: `Q = 150`, `V = 67,500`, opening units 66. A bill for 2 tablets, made before the count, posts later:

- The sale: movement −2, COGS = round(67,500 × 2 / 150) = **900**.
- Back against the count: movement +2, `OPENING_BALANCE` **+900** (the opening was really 68 units: 68 × Rs 4.50 = 30,600 = 29,700 + 900).
- Net: `Q = 150`, `V = 67,500`.

## Not covered here

- Purchase returns (RET-4) and sales returns (RET-1): their own slice.
- Output tax on sales under the registered profile: a later tax slice.
- Sub-ledger reports (ACC-2): the reports slice.
- "Controlled products are counted before go-live" (STK-7): enforced with the controlled register (SAF-4), not in slice 5b (Q-107).

## Unresolved list

None yet. Anything an accountant disputes is listed here with the example number.
