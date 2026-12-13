// The sale screen in the approved POS design (docs/design/pos/Main.dc.html; slices 4, 6, 6b, 9;
// SYN-1, SYN-2, SAF-2, ACC-1, ACC-4, PRM-2; Q-126, Q-127, Q-133, Q-134). Money is integer paisa and
// quantities integer base units (sale.schema.json). A receipt shows only after the shell confirms
// the bill is saved (SYN-2). The shell prices and spreads the bill discount; this screen only
// shows the same numbers and refuses a discount above the store's limit before anything is sent.
import { useEffect, useMemo, useState } from "react";

export type CatalogPack = {
  pack_id: number;
  product_id: number;
  name: string;
  gtin: string | null;
  pack_units: number;
  pack_price_paisa: number;
  /** The product's form (Tablet, Syrup, ...) when the catalog carries it. */
  form?: string | null;
};

export type TenderMethod = "cash" | "card" | "jazzcash" | "easypaisa" | "raast" | "udhaar";

export type Tender = { method: TenderMethod; amount_paisa: number; reference?: string };

/** The sale's customer (sale.schema.json customer): synced, or created on this device (Q-008). */
export type CustomerRef =
  | { kind: "existing"; customer_id: number }
  | { kind: "new"; client_uuid: string; name: string; phone: string };

/** A customer as the shell's search_customers and create_customer return it (Q-073). */
export type CustomerSummary = {
  customer: CustomerRef;
  name: string;
  phone: string | null;
  limit_paisa: number;
  balance_paisa: number;
  credit_remaining_paisa: number;
};

/** A discount for the whole bill; the shell spreads it over the lines (Q-127). */
export type BillDiscount = { kind: "amount"; amount_paisa: number } | { kind: "percent"; percent: number };

export type SaleDraft = {
  cashier_user_id?: number;
  lines: { pack_id: number; quantity_base_units: number }[];
  tenders?: Tender[];
  customer?: CustomerRef;
  bill_discount?: BillDiscount;
};

export type Completed = { receipt_number: string; printed: boolean };

export type SaleApi = {
  catalog(): Promise<CatalogPack[]>;
  completeSale(sale: SaleDraft): Promise<Completed>;
  searchCustomers?(query: string): Promise<CustomerSummary[]>;
  createCustomer?(name: string, phone: string): Promise<CustomerSummary>;
};

/** Wait after the last keystroke before searching. */
const SEARCH_DEBOUNCE_MS = 150;

type Method = "cash" | "card" | "transfer" | "credit";
type Wallet = "jazzcash" | "easypaisa" | "raast";
type SplitMethod = "cash" | "card" | "jazzcash" | "easypaisa" | "raast";

const METHODS: { value: Method; label: string }[] = [
  { value: "cash", label: "Cash" },
  { value: "card", label: "Card" },
  { value: "transfer", label: "Transfer" },
  { value: "credit", label: "Credit" },
];

const WALLETS: { value: Wallet; label: string }[] = [
  { value: "jazzcash", label: "JazzCash" },
  { value: "easypaisa", label: "Easypaisa" },
  { value: "raast", label: "Raast" },
];

const SPLIT_METHODS: { value: SplitMethod; label: string }[] = [
  { value: "cash", label: "Cash" },
  { value: "card", label: "Card" },
  { value: "jazzcash", label: "JazzCash" },
  { value: "easypaisa", label: "Easypaisa" },
  { value: "raast", label: "Raast" },
];

/** An integer from the shell as a BigInt; never a fraction or an unsafe number. */
function exact(n: number): bigint {
  if (!Number.isSafeInteger(n)) throw new Error(`not an integer amount: ${n}`);
  return BigInt(n);
}

/**
 * intdiv(quantity_base_units x pack_price_paisa, pack_units): rounded down once for the line,
 * in integers, the same as the shell (SAF-2, Q-059).
 */
export function lineAmountPaisa(quantity: number, packPricePaisa: number, packUnits: number): bigint {
  const units = exact(packUnits);
  if (units < 1n) throw new Error("pack_units must be at least 1");
  return (exact(quantity) * exact(packPricePaisa)) / units;
}

export function rupees(paisa: bigint): string {
  const sign = paisa < 0n ? "-" : "";
  const abs = paisa < 0n ? -paisa : paisa;
  return `${sign}Rs ${abs / 100n}.${String(abs % 100n).padStart(2, "0")}`;
}

/** How a line is sold: whole packs of `pack`, or (loose) single base units priced through it. */
type Unit = { key: string; label: string; pack: CatalogPack; loose: boolean };

type Product = { id: number; name: string; form: string | null; packs: CatalogPack[]; units: Unit[] };

type Line = { productId: number; unitKey: string; quantity: string };

function packLabel(p: CatalogPack): string {
  return p.pack_units === 1 ? "Unit" : `Pack of ${p.pack_units}`;
}

/** The units a product is sold in: its packs in catalog order, plus the loose base unit when no pack is one. */
function unitsOf(packs: CatalogPack[]): Unit[] {
  const units: Unit[] = packs.map((pack) => ({
    key: `p${pack.pack_id}`,
    label: packLabel(pack),
    pack,
    loose: false,
  }));
  if (packs.every((p) => p.pack_units > 1)) {
    const smallest = packs.reduce((a, b) => (b.pack_units < a.pack_units ? b : a));
    units.unshift({ key: `l${smallest.pack_id}`, label: "Unit", pack: smallest, loose: true });
  }
  return units;
}

function groupProducts(packs: CatalogPack[]): Product[] {
  const byId = new Map<number, CatalogPack[]>();
  for (const p of packs) byId.set(p.product_id, [...(byId.get(p.product_id) ?? []), p]);
  return [...byId.entries()].map(([id, group]) => ({
    id,
    name: group[0].name,
    form: group.find((p) => p.form)?.form ?? null,
    packs: group,
    units: unitsOf(group),
  }));
}

function wholeNumber(text: string, max = 9_999_999_999): number | null {
  const t = text.trim();
  if (!/^[0-9]{1,12}$/.test(t)) return null;
  const n = Number(t);
  return n <= max ? n : null;
}

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

type Split = { id: number; method: SplitMethod; amount: string; reference: string };

export function SaleScreen({
  api,
  cashierUserId,
  leaseLapsed = false,
  maxDiscountPercent = 0,
}: {
  api: SaleApi;
  cashierUserId?: number;
  /** The licence lease lapsed (SYN-4): no new sale until a sync renews it. */
  leaseLapsed?: boolean;
  /** The store's bill discount limit, a whole percent from /sync/state (PRM-2, Q-127). */
  maxDiscountPercent?: number;
}) {
  const [packs, setPacks] = useState<CatalogPack[]>([]);
  const [query, setQuery] = useState("");
  const [lines, setLines] = useState<Line[]>([]);
  const [saving, setSaving] = useState(false);
  const [receipt, setReceipt] = useState<Completed | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [method, setMethod] = useState<Method>("cash");
  const [wallet, setWallet] = useState<Wallet>("jazzcash");
  const [reference, setReference] = useState("");
  const [received, setReceived] = useState("");
  const [discount, setDiscount] = useState("");
  const [discountInPercent, setDiscountInPercent] = useState(false);
  const [splits, setSplits] = useState<Split[]>([]);
  const [customer, setCustomer] = useState<CustomerSummary | null>(null);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [customerQuery, setCustomerQuery] = useState("");
  const [customerResults, setCustomerResults] = useState<CustomerSummary[]>([]);
  const [searchedFor, setSearchedFor] = useState("");
  const [picked, setPicked] = useState<CustomerSummary | null>(null);
  const [newName, setNewName] = useState("");
  const [pickerError, setPickerError] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    api
      .catalog()
      .then((list) => live && setPacks(list))
      .catch((e: unknown) => live && setError(message(e)));
    return () => {
      live = false;
    };
  }, [api]);

  // Search as the cashier types; nothing is searched for an empty box.
  useEffect(() => {
    const text = customerQuery.trim();
    if (text === "" || !api.searchCustomers) {
      setCustomerResults([]);
      setSearchedFor("");
      return;
    }
    let live = true;
    const timer = setTimeout(() => {
      api.searchCustomers?.(text).then(
        (found) => {
          if (!live) return;
          setCustomerResults(found);
          setSearchedFor(text);
        },
        (e: unknown) => live && setPickerError(message(e)),
      );
    }, SEARCH_DEBOUNCE_MS);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [api, customerQuery]);

  const products = useMemo(() => groupProducts(packs), [packs]);
  const shown = useMemo(() => {
    const q = query.trim().toLowerCase();
    return q === "" ? products : products.filter((p) => p.name.toLowerCase().includes(q) || p.packs.some((k) => (k.gtin ?? "").includes(q)));
  }, [products, query]);

  const priced = lines.map((line) => {
    const product = products.find((p) => p.id === line.productId);
    const unit = product?.units.find((u) => u.key === line.unitKey);
    const typed = wholeNumber(line.quantity, 1_000_000);
    const quantity = typed !== null && typed >= 1 ? typed : null;
    // Whole packs of the chosen pack, or loose base units (SAF-2).
    const base = quantity === null || !unit ? null : unit.loose ? quantity : quantity * unit.pack.pack_units;
    const amount = base === null || !unit ? 0n : lineAmountPaisa(base, unit.pack.pack_price_paisa, unit.pack.pack_units);
    return { line, product, unit, quantity, base, amount };
  });
  const subtotal = priced.reduce((sum, l) => sum + l.amount, 0n);

  // The bill discount, typed once in whole rupees or whole percent (Q-127).
  const typedDiscount = discount.trim() === "" ? 0 : wholeNumber(discount);
  const discountValid = typedDiscount !== null;
  const discountPaisa: bigint = !discountValid
    ? 0n
    : discountInPercent
      ? (subtotal * BigInt(typedDiscount)) / 100n
      : BigInt(typedDiscount) * 100n;
  const discountShown = discountPaisa > subtotal ? subtotal : discountPaisa;
  const total = subtotal - discountShown;

  const splitTotal = splits.reduce((sum, s) => sum + BigInt(wholeNumber(s.amount) ?? 0) * 100n, 0n);
  const firstAmount = total - splitTotal;
  const receivedPaisa = method === "cash" && received.trim() !== "" ? BigInt(wholeNumber(received) ?? 0) * 100n : null;
  const change = receivedPaisa === null ? 0n : receivedPaisa - firstAmount;

  function resetBill() {
    setLines([]);
    setMethod("cash");
    setWallet("jazzcash");
    setReference("");
    setReceived("");
    setDiscount("");
    setDiscountInPercent(false);
    setSplits([]);
    setCustomer(null);
  }

  function addProduct(product: Product) {
    setError(null);
    setReceipt(null);
    setLines((current) => {
      const existing = current.find((l) => l.productId === product.id);
      if (existing) {
        const next = (wholeNumber(existing.quantity, 999_999) ?? 0) + 1;
        return current.map((l) => (l === existing ? { ...l, quantity: String(next) } : l));
      }
      return [...current, { productId: product.id, unitKey: product.units.find((u) => !u.loose)?.key ?? product.units[0].key, quantity: "1" }];
    });
  }

  function updateLine(line: Line, change: Partial<Line>) {
    setLines((current) => current.map((l) => (l === line ? { ...l, ...change } : l)));
  }

  function step(line: Line, delta: number) {
    const next = (wholeNumber(line.quantity, 999_999) ?? 0) + delta;
    if (next < 1) {
      setLines((current) => current.filter((l) => l !== line));
      return;
    }
    updateLine(line, { quantity: String(next) });
  }

  function onSearchKey(key: string) {
    if (key !== "Enter") return;
    const q = query.trim();
    const hit = products.find((p) => p.packs.some((k) => k.gtin === q)) ?? (shown.length === 1 ? shown[0] : undefined);
    if (hit) {
      addProduct(hit);
      setQuery("");
    }
  }

  function chooseCustomer(chosen: CustomerSummary) {
    setCustomer(chosen);
    closePicker();
  }

  function closePicker() {
    setPickerOpen(false);
    setCustomerQuery("");
    setCustomerResults([]);
    setSearchedFor("");
    setPicked(null);
    setNewName("");
    setPickerError(null);
  }

  const creating = customerQuery.trim() !== "" && searchedFor === customerQuery.trim() && customerResults.length === 0;

  async function useCustomer() {
    setPickerError(null);
    if (creating) {
      if (!api.createCustomer) return;
      if (newName.trim() === "") {
        setPickerError("Enter the new customer's name.");
        return;
      }
      try {
        chooseCustomer(await api.createCustomer(newName.trim(), customerQuery.trim()));
      } catch (e) {
        setPickerError(`The customer was not created: ${message(e)}`);
      }
      return;
    }
    if (picked) chooseCustomer(picked);
  }

  function addSplit() {
    setSplits((current) => [...current, { id: (current[current.length - 1]?.id ?? 1) + 1, method: "cash", amount: "", reference: "" }]);
  }

  function updateSplit(id: number, change: Partial<Split>) {
    setSplits((current) => current.map((s) => (s.id === id ? { ...s, ...change } : s)));
  }

  /** The draft, or why the bill cannot be paid yet. Nothing is sent when it is refused. */
  function buildDraft(): SaleDraft | string {
    if (priced.some((l) => l.base === null)) return "Enter a whole quantity of 1 or more for every medicine.";
    if (!discountValid) return "Enter the discount as a whole number.";
    let billDiscount: BillDiscount | undefined;
    if (typedDiscount !== null && typedDiscount > 0) {
      if (discountInPercent && typedDiscount > 100) return "A discount above 100% is not possible.";
      // discount x 100 > subtotal x limit (PRM-2): refused on the counter, as the shell does.
      if (discountPaisa > subtotal || discountPaisa * 100n > subtotal * BigInt(maxDiscountPercent)) {
        return `The discount is above the store's limit of ${maxDiscountPercent}%. A manager must approve more.`;
      }
      billDiscount = discountInPercent
        ? { kind: "percent", percent: typedDiscount }
        : { kind: "amount", amount_paisa: typedDiscount * 100 };
    }

    const tenders: Tender[] = [];
    if (firstAmount < 0n) return "The extra payments add up to more than the bill.";
    if (firstAmount > 0n) {
      const amount_paisa = Number(firstAmount);
      if (method === "credit") {
        if (customer === null) return "Credit needs a customer. Pick one at the top.";
        tenders.push({ method: "udhaar", amount_paisa });
      } else if (method === "cash") {
        if (receivedPaisa !== null && receivedPaisa < firstAmount) return "The cash received is less than the amount due.";
        tenders.push({ method: "cash", amount_paisa });
      } else {
        const ref = reference.trim();
        if (ref === "") return "A card or transfer needs its payment reference.";
        tenders.push({ method: method === "card" ? "card" : wallet, amount_paisa, reference: ref });
      }
    }
    for (const [i, s] of splits.entries()) {
      const rupeesTyped = wholeNumber(s.amount);
      if (rupeesTyped === null || rupeesTyped < 1) return `Enter the amount of payment ${i + 2} in whole rupees.`;
      const tender: Tender = { method: s.method, amount_paisa: rupeesTyped * 100 };
      if (s.method !== "cash") {
        if (s.reference.trim() === "") return `Payment ${i + 2} needs its payment reference.`;
        tender.reference = s.reference.trim();
      }
      tenders.push(tender);
    }

    const draft: SaleDraft = {
      lines: priced.map((l) => ({ pack_id: l.unit!.pack.pack_id, quantity_base_units: l.base! })),
    };
    if (tenders.length > 0) draft.tenders = tenders;
    if (billDiscount) draft.bill_discount = billDiscount;
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    if (customer !== null) draft.customer = customer.customer;
    return draft;
  }

  async function complete() {
    if (lines.length === 0 || saving || leaseLapsed) return;
    setError(null);
    setReceipt(null);
    const draft = buildDraft();
    if (typeof draft === "string") {
      setError(draft);
      return;
    }
    setSaving(true);
    try {
      const done = await api.completeSale(draft);
      setReceipt(done);
      resetBill();
    } catch (e) {
      setError(`The bill was not saved: ${message(e)}`);
    } finally {
      setSaving(false);
    }
  }

  const initial = customer ? customer.name.trim().charAt(0).toUpperCase() : "W";

  return (
    <div className="sale">
      <section className="sale-left">
        <div className="sale-tools">
          <label htmlFor="find" style={{ position: "absolute", left: -9999 }}>
            Scan a barcode or search medicines
          </label>
          <div className="search">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#8A90A6" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
              <path d="M3 7V4h3M21 7V4h-3M3 17v3h3M21 17v3h-3M7 8v8M10 8v8M13 8v8M16 8v8" />
            </svg>
            <input
              id="find"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={(e) => onSearchKey(e.key)}
              placeholder="Scan barcode or search medicine by name"
            />
          </div>
          <button type="button" className={`chip-customer${customer ? " set" : ""}`} onClick={() => setPickerOpen(true)} aria-label="Add customer">
            <span className="dot">{initial}</span>
            <span className="chip-label">
              <small style={{ color: customer ? "#0b8aa3" : "#8a90a6" }}>CUSTOMER</small>
              <span>{customer ? customer.name : "Walk-in"}</span>
            </span>
          </button>
        </div>
        <div className="cards">
          {shown.map((p) => {
            const first = p.packs[0];
            return (
              <button key={p.id} type="button" className="card" onClick={() => addProduct(p)}>
                <span className="form">{p.form ?? ""}</span>
                <span className="name">{p.name}</span>
                <span className="foot">
                  <span className="price">{rupees(exact(first.pack_price_paisa))}</span>
                  <span className="packs">{packLabel(first)}</span>
                </span>
              </button>
            );
          })}
        </div>
        <div style={{ fontSize: 13, color: "#6B7187" }}>{shown.length} medicines</div>
      </section>

      <aside className="bill">
        <div className="bill-head">
          <h2>Current bill</h2>
          <small>{lines.length === 1 ? "1 line" : `${lines.length} lines`}</small>
          <div className="spacer" />
          <button type="button" className="link-red" onClick={resetBill}>
            Clear
          </button>
        </div>
        <div className="bill-lines">
          {priced.map(({ line, product, unit, amount }) =>
            product && unit ? (
              <div key={product.id} className="bill-line" role="group" aria-label={product.name}>
                <div className="top">
                  <span className="n">{product.name}</span>
                  <span className="a" data-testid="line-amount" data-paisa={String(amount)}>
                    {rupees(amount)}
                  </span>
                </div>
                <div className="bottom">
                  {product.units.length > 1 && (
                    <div className="seg" role="group" aria-label="Sell by">
                      {product.units.map((u) => (
                        <button
                          key={u.key}
                          type="button"
                          aria-pressed={u.key === unit.key}
                          onClick={() => updateLine(line, { unitKey: u.key })}
                        >
                          {u.label}
                        </button>
                      ))}
                    </div>
                  )}
                  <span className="detail">at {rupees(exact(unit.pack.pack_price_paisa))} a pack of {unit.pack.pack_units}</span>
                  <div className="stepper">
                    <button type="button" aria-label="One less" onClick={() => step(line, -1)}>
                      −
                    </button>
                    <input
                      aria-label="Quantity"
                      inputMode="numeric"
                      value={line.quantity}
                      onChange={(e) => updateLine(line, { quantity: e.target.value })}
                    />
                    <button type="button" className="plus" aria-label="One more" onClick={() => step(line, 1)}>
                      +
                    </button>
                  </div>
                </div>
              </div>
            ) : null,
          )}
          {lines.length === 0 && (
            <div className="empty">
              <b>No medicines yet</b>
              <span>Scan a barcode or tap a medicine on the left.</span>
            </div>
          )}
        </div>

        <div className="inputs">
          <div className="methods" role="group" aria-label="Payment method">
            {METHODS.map((m) => (
              <button key={m.value} type="button" aria-pressed={method === m.value} onClick={() => setMethod(m.value)}>
                {m.label}
              </button>
            ))}
          </div>
          {method === "transfer" && (
            <div className="wallets" role="group" aria-label="Transfer by">
              {WALLETS.map((w) => (
                <button key={w.value} type="button" aria-pressed={wallet === w.value} onClick={() => setWallet(w.value)}>
                  {w.label}
                </button>
              ))}
            </div>
          )}
          <div className="pair">
            {method === "cash" && (
              <div className="box">
                <label htmlFor="received">Received Rs</label>
                <input id="received" className="num" inputMode="numeric" value={received} onChange={(e) => setReceived(e.target.value)} />
              </div>
            )}
            {(method === "card" || method === "transfer") && (
              <div className="box">
                <input aria-label="Payment reference" placeholder="Transaction ID" value={reference} onChange={(e) => setReference(e.target.value)} />
              </div>
            )}
            {method === "credit" && <div className="box muted">On khata</div>}
            <div className="box">
              <label htmlFor="disc">Discount</label>
              <input id="disc" className="num" inputMode="numeric" placeholder="0" value={discount} onChange={(e) => setDiscount(e.target.value)} />
              <div className="seg">
                <button type="button" aria-pressed={!discountInPercent} onClick={() => setDiscountInPercent(false)}>
                  Rs
                </button>
                <button type="button" aria-pressed={discountInPercent} onClick={() => setDiscountInPercent(true)}>
                  %
                </button>
              </div>
            </div>
          </div>
          {splits.map((s, i) => (
            <div key={s.id} className="split" role="group" aria-label={`Payment ${i + 2}`}>
              <div className="pair">
                <div className="box">
                  <label htmlFor={`method-${s.id}`}>Method</label>
                  <select id={`method-${s.id}`} value={s.method} onChange={(e) => updateSplit(s.id, { method: e.target.value as SplitMethod })}>
                    {SPLIT_METHODS.map((m) => (
                      <option key={m.value} value={m.value}>
                        {m.label}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="box">
                  <label htmlFor={`amount-${s.id}`}>Amount Rs</label>
                  <input id={`amount-${s.id}`} className="num" inputMode="numeric" value={s.amount} onChange={(e) => updateSplit(s.id, { amount: e.target.value })} />
                </div>
              </div>
              {s.method !== "cash" && (
                <div className="box">
                  <input aria-label="Payment reference" placeholder="Transaction ID" value={s.reference} onChange={(e) => updateSplit(s.id, { reference: e.target.value })} />
                </div>
              )}
            </div>
          ))}
          <button type="button" className="split-add" onClick={addSplit}>
            Split payment
          </button>
          {method === "credit" && customer === null && <span className="hint">Pick a customer at the top to put this bill on their khata.</span>}
          {method === "credit" && customer !== null && (
            <span className="hint">
              {customer.name}: credit remaining {rupees(exact(customer.credit_remaining_paisa))}
            </span>
          )}
        </div>

        <div className="summary">
          <div className="r">
            <span>Subtotal</span>
            <b>{rupees(subtotal)}</b>
          </div>
          {discountShown > 0n && (
            <div className="r">
              <span>Discount</span>
              <b className="good">−{rupees(discountShown)}</b>
            </div>
          )}
          <div className="r">
            <span>{method === "cash" && receivedPaisa !== null ? "Change" : "To pay"}</span>
            <b>{method === "cash" && receivedPaisa !== null && change >= 0n ? rupees(change) : rupees(firstAmount)}</b>
          </div>
        </div>

        <div className="pay-wrap">
          {receipt && (
            <div className="receipt">
              <span>
                Receipt {receipt.receipt_number}
                {receipt.printed ? "" : " saved; it did not print"}
              </span>
              <button type="button" className="primary" onClick={() => setReceipt(null)}>
                Next customer
              </button>
            </div>
          )}
          {saving && <span style={{ fontSize: 13, color: "#6B7187" }}>Saving the bill…</span>}
          {error && (
            <p role="alert" className="err">
              {error}
            </p>
          )}
          <button type="button" className="pay" onClick={complete} disabled={saving || lines.length === 0 || leaseLapsed}>
            <span>Pay</span>
            <span data-testid="sale-total" data-paisa={String(total)}>
              {rupees(total)}
            </span>
          </button>
        </div>
      </aside>

      {pickerOpen && (
        <div className="overlay">
          <div className="modal">
            <div className="modal-head">
              <div>
                <h2>Customer</h2>
                <p>Search by phone number. One phone is one khata account.</p>
              </div>
              <button type="button" className="close" aria-label="Close" onClick={closePicker}>
                ×
              </button>
            </div>
            <input
              className="text-input"
              aria-label="Phone number or name"
              inputMode="tel"
              placeholder="Phone number, e.g. 0300 1234567"
              value={customerQuery}
              onChange={(e) => {
                setCustomerQuery(e.target.value);
                setPicked(null);
              }}
            />
            {customerResults.length > 0 && (
              <div className="matches">
                {customerResults.map((c) => (
                  <button
                    key={c.customer.kind === "existing" ? `e${c.customer.customer_id}` : `n${c.customer.client_uuid}`}
                    type="button"
                    className="match"
                    aria-pressed={picked === c}
                    onClick={() => setPicked(c)}
                  >
                    <span className="i">{c.name.trim().charAt(0).toUpperCase()}</span>
                    <span className="t">
                      <b>{c.name}</b>
                      <span>
                        {c.phone ?? "no phone"} · credit {rupees(exact(c.credit_remaining_paisa))}
                      </span>
                    </span>
                  </button>
                ))}
              </div>
            )}
            {creating && (
              <>
                <div className="note">No customer with this phone. Add them as new:</div>
                <input className="text-input" aria-label="New customer's name" placeholder="Customer's full name" value={newName} onChange={(e) => setNewName(e.target.value)} />
                <span style={{ fontSize: 12, color: "#8A90A6" }}>A new customer starts with no udhaar limit until a manager sets one.</span>
              </>
            )}
            {pickerError && (
              <p role="alert" className="err">
                {pickerError}
              </p>
            )}
            <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
              <button
                type="button"
                style={{ border: 0, background: "transparent", padding: 0, fontSize: 14, color: "#6D4AFF" }}
                onClick={() => {
                  setCustomer(null);
                  closePicker();
                }}
              >
                Walk-in customer
              </button>
              <div className="spacer" />
              <button type="button" className="secondary" onClick={closePicker}>
                Cancel
              </button>
              <button type="button" className="primary" onClick={() => void useCustomer()} disabled={!creating && picked === null}>
                {creating ? "Save and use" : "Use customer"}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
