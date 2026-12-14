# POS screens: design checklist (slice 9)

Every element below is in the locked design (`*.dc.html` in this folder). The POS must show each one with the same
layout, order, wording, sizes and colours as the design file; read the file's markup and its data block, not only this
list. The implementer ticks each line with the component that renders it; the reviewer checks each line.
Items marked *later slice* are built in that slice (Q-126, Q-128 to Q-131) unless the owner says otherwise.

## All screens (shell)

- Left rail, in this order: Sale, Bills, Customers *(slice 10, hidden until built)*, Returns *(hidden)*, Rx *(hidden)*,
  Shift; a MANAGER heading with Stock *(hidden)*, Recalls *(hidden)*; Lock / Log out icon at the bottom.
- The ☰ menu button before the page title hides and shows the rail.
- Top bar, left to right as in Main.dc.html: page title ("Register" on the sale screen), SHIFT OPEN chip, BRANCH label
  ("Demo Pharmacy · W1"), then on the right: language button (English / اردو), shown disabled with a "coming soon" tooltip until slice 12 (Q-144), the customer chip
  ("Walk-in customer", opens the customer picker), today's sales button with the short total ("Rs 24.4k"),
  sync status ("Synced 11:42"), avatar with initials, name and role.
- On Bills and Shift the top bar shows the subtitle line from the design ("Counter W1 · reprint a receipt or start a
  return", "Counter W1 · business date 13 Dec 2026"), the sync chip and the avatar.
- Avatar menu: name, "Cashier · Counter W1", My profile, shown disabled with "coming soon" until slice 13 (Q-144), Log out.
- Sync popover rows: Bills waiting to upload (count), Last sync (time), Prices and customers (Up to date / when),
  Journal backup (status; warning colour when on this computer's own disk), Licence (Valid to date), the line
  "Bills are safe on this counter even when offline.", Sync now.
- Today's sales dialog: title, "Counter W1 · 13 Dec 2026 · bills made on this counter", rows by payment method with
  amounts, total and bill count, the note "Cash in the drawer is counted when the shift closes, on the Shift screen."
- POS settings dialog: "Counter W1 · Branch B1 · these apply to this counter only"; sections as in the design. Show
  only settings the shell supports; the journal row shows the chosen folder with Change, or "Journal folder not set"
  with Choose folder; Medicines on screen (Q-136); the keyboard shortcuts line; the security line ("The counter locks
  after 5 minutes without use…").

## Lock (Lock.dc.html)

- Left violet panel: logo, "Demo Pharmacy", "Branch B1 · Counter W1", "Who's at the counter?", "Choose your name, then
  enter your PIN.", staff cards (initials, name, role), footer "Synced 11:42 · licence valid".
- Right card: selected person's initials and name, "Enter your PIN", six round dots that fill in violet as digits are entered (as designed, Q-144),
  a 12-key pad (1–9, clear, 0, back) with 60px keys, Unlock.

## Sale (Main.dc.html)

- Search bar: "Scan a barcode or search medicines", shortcut chips F2 search, F4 customer, F9 lock, F12 pay; the keys
  work (F2 focus search, F4 customer picker, F9 lock, F12 pay). "Shift + ?" shows all shortcuts.
- Medicine grid: cards with the form icon and colour from the design's FORMS table, name, pack label beside the price,
  no stock (Q-146); a card already on the bill keeps the selected border (Q-142); panel scrolls; up to Medicines on screen.
- Current bill panel: "Current bill" heading with Clear; empty state "No medicines yet" / "Scan a barcode or tap a
  medicine on the left."; each line with the Sell by switch, − qty +, amount; inputs above the read-only summary;
  payment tiles Cash, Card, Transfer, Credit on one line; Received Rs; On khata note "Pick a customer at the top to put
  this bill on their khata."; Discount Rs / % with Apply; promo code *(slice 11)*; Subtotal; Pay button with the amount.
- Split payment (Q-134, Q-141): added payments with a remove icon beside the amount.
- Customer picker dialog: "Customer", "Search by phone number. One phone is one khata account.", results, add new with
  the note "A new customer starts with no udhaar limit until a manager sets one.", Walk-in customer, Cancel;
  "Name on this bill" *(slice 10)*.
- After a sale: a toast, straight to a new bill (Q-143 replaces the design's "Bill saved" box).

## Bills (Bills.dc.html)

- Filter chips: Today, Yesterday, This week.
- Table with columns BILL, TIME, CUSTOMER, ITEMS, PAID BY, TOTAL, STATUS (synced / waiting chip); a summary line
  under the table (count and total for the filter).
- Right panel for the selected bill: bill number, date and time, sync chip, Customer, lines (name, qty, amount),
  Paid by, total, Reprint; "Return items" *(returns slice, hidden)*.

## Shift (Shift.dc.html)

- Stat cards: Shift opened (time), Opening float, Pay-outs.
- "Close the shift" card: Cash counted Rs, "Close shift and print summary".
- "Takings by payment · N bills" table with Amount column.
- "Cash in drawer" card: Cash sales (+), pay-outs (−), Expected, Counted, variance (short / over / balanced) in colour.
- After closing: "Open the next shift".
- "Pay out from the till" card: "Cash taken out during the shift, so the closing still balances.", Reason chips, Note,
  Record pay-out.
