// The one sale screen (slice 4; tender entry from slice 6, ACC-4; customer selection from slice
// 6b, SYN-1, Q-073). Money is integer paisa and quantities integer base units (sale.schema.json). A receipt shows only after the shell
// confirms the bill is saved (SYN-2).
import { useEffect, useState } from "react";

export type CatalogPack = {
  pack_id: number;
  product_id: number;
  name: string;
  gtin: string | null;
  pack_units: number;
  pack_price_paisa: number;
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

export type SaleDraft = {
  cashier_user_id?: number;
  lines: { pack_id: number; quantity_base_units: number }[];
  tenders?: Tender[];
  customer?: CustomerRef;
};

const TENDER_METHODS: { value: TenderMethod; label: string }[] = [
  { value: "cash", label: "Cash" },
  { value: "card", label: "Card" },
  { value: "jazzcash", label: "JazzCash" },
  { value: "easypaisa", label: "Easypaisa" },
  { value: "raast", label: "Raast" },
  { value: "udhaar", label: "Udhaar" },
];

/** Card and wallet tenders need a payment reference (ACC-4); cash and udhaar take none. */
function needsReference(method: TenderMethod): boolean {
  return method !== "cash" && method !== "udhaar";
}

export type Completed = { receipt_number: string; printed: boolean };

export type SaleApi = {
  catalog(): Promise<CatalogPack[]>;
  completeSale(sale: SaleDraft): Promise<Completed>;
  searchCustomers?(query: string): Promise<CustomerSummary[]>;
  createCustomer?(name: string, phone: string): Promise<CustomerSummary>;
};

/** Wait after the last keystroke before searching. */
const SEARCH_DEBOUNCE_MS = 150;

type Line = { pack: CatalogPack; quantity_base_units: number };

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

export function SaleScreen({
  api,
  cashierUserId,
  leaseLapsed = false,
}: {
  api: SaleApi;
  cashierUserId?: number;
  /** The licence lease lapsed (SYN-4): no new sale until a sync renews it. */
  leaseLapsed?: boolean;
}) {
  const [packs, setPacks] = useState<CatalogPack[]>([]);
  const [quantity, setQuantity] = useState("1");
  const [lines, setLines] = useState<Line[]>([]);
  const [saving, setSaving] = useState(false);
  const [receipt, setReceipt] = useState<Completed | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tenders, setTenders] = useState<Tender[]>([]);
  const [tenderMethod, setTenderMethod] = useState<TenderMethod>("cash");
  const [tenderAmount, setTenderAmount] = useState("");
  const [reference, setReference] = useState("");
  const [customer, setCustomer] = useState<CustomerSummary | null>(null);
  const [customerQuery, setCustomerQuery] = useState("");
  const [customerResults, setCustomerResults] = useState<CustomerSummary[]>([]);
  const [creatingCustomer, setCreatingCustomer] = useState(false);
  const [newName, setNewName] = useState("");
  const [newPhone, setNewPhone] = useState("");

  useEffect(() => {
    let live = true;
    api
      .catalog()
      .then((list) => live && setPacks(list))
      .catch((e: unknown) => live && setError(String(e instanceof Error ? e.message : e)));
    return () => {
      live = false;
    };
  }, [api]);

  // Search as the cashier types; nothing is searched for an empty box.
  useEffect(() => {
    const query = customerQuery.trim();
    if (query === "" || !api.searchCustomers) {
      setCustomerResults([]);
      return;
    }
    let live = true;
    const timer = setTimeout(() => {
      api.searchCustomers?.(query).then(
        (found) => live && setCustomerResults(found),
        (e: unknown) => live && setError(String(e instanceof Error ? e.message : e)),
      );
    }, SEARCH_DEBOUNCE_MS);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [api, customerQuery]);

  function chooseCustomer(chosen: CustomerSummary) {
    setCustomer(chosen);
    setCustomerQuery("");
    setCustomerResults([]);
    setCreatingCustomer(false);
    setError(null);
  }

  async function createCustomer() {
    if (!api.createCustomer) return;
    try {
      const created = await api.createCustomer(newName.trim(), newPhone.trim());
      setNewName("");
      setNewPhone("");
      chooseCustomer(created);
    } catch (e) {
      setError(`The customer was not created: ${e instanceof Error ? e.message : String(e)}`);
    }
  }

  const parsedQuantity = /^[1-9][0-9]{0,6}$/.test(quantity.trim()) ? Number(quantity.trim()) : null;
  const total = lines.reduce<bigint>(
    (sum, l) => sum + lineAmountPaisa(l.quantity_base_units, l.pack.pack_price_paisa, l.pack.pack_units),
    0n,
  );

  function addLine(pack: CatalogPack) {
    if (parsedQuantity === null) {
      setError("Enter a whole quantity in base units.");
      return;
    }
    setError(null);
    setReceipt(null);
    setLines((current) => [...current, { pack, quantity_base_units: parsedQuantity }]);
  }

  function addTender() {
    const amount = /^[1-9][0-9]{0,12}$/.test(tenderAmount.trim()) ? Number(tenderAmount.trim()) : null;
    if (amount === null) {
      setError("Enter the tender amount in whole paisa.");
      return;
    }
    const ref = reference.trim();
    if (needsReference(tenderMethod) && ref === "") {
      setError("A card or wallet payment needs its reference.");
      return;
    }
    setError(null);
    const tender: Tender = { method: tenderMethod, amount_paisa: amount };
    if (needsReference(tenderMethod)) tender.reference = ref;
    setTenders((current) => [...current, tender]);
    setTenderAmount("");
    setReference("");
  }

  async function complete() {
    if (lines.length === 0 || saving || leaseLapsed) return;
    setSaving(true);
    setError(null);
    setReceipt(null);
    const draft: SaleDraft = {
      lines: lines.map((l) => ({ pack_id: l.pack.pack_id, quantity_base_units: l.quantity_base_units })),
    };
    // No tenders entered: the shell takes the whole total in cash.
    if (tenders.length > 0) draft.tenders = tenders;
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    if (customer !== null) draft.customer = customer.customer;
    try {
      const done = await api.completeSale(draft);
      setReceipt(done);
      setLines([]);
      setTenders([]);
      setCustomer(null);
    } catch (e) {
      setError(`The bill was not saved: ${e instanceof Error ? e.message : String(e)}`);
    } finally {
      setSaving(false);
    }
  }

  return (
    <main>
      <label>
        Quantity
        <input inputMode="numeric" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </label>
      <div>
        {packs.map((p) => (
          <button key={p.pack_id} type="button" onClick={() => addLine(p)}>
            {p.name}
          </button>
        ))}
      </div>
      <ul>
        {lines.map((l, i) => (
          <li key={i}>
            {l.pack.name} x {l.quantity_base_units}:{" "}
            {rupees(lineAmountPaisa(l.quantity_base_units, l.pack.pack_price_paisa, l.pack.pack_units))}
          </li>
        ))}
      </ul>
      <p data-testid="sale-total" data-paisa={String(total)}>
        Total {rupees(total)}
      </p>
      {api.searchCustomers && api.createCustomer && (
        <fieldset>
          <legend>Customer</legend>
          {customer && (
            <p>
              Customer: {customer.name}
              {customer.phone ? ` (${customer.phone})` : ""}, credit remaining{" "}
              {rupees(exact(customer.credit_remaining_paisa))}{" "}
              <button type="button" onClick={() => setCustomer(null)}>
                Remove customer
              </button>
            </p>
          )}
          <label>
            Customer search
            <input value={customerQuery} onChange={(e) => setCustomerQuery(e.target.value)} />
          </label>
          <ul>
            {customerResults.map((c) => (
              <li key={c.customer.kind === "existing" ? `e${c.customer.customer_id}` : `n${c.customer.client_uuid}`}>
                <button type="button" onClick={() => chooseCustomer(c)}>
                  {c.name}
                  {c.phone ? ` ${c.phone}` : ""}: credit {rupees(exact(c.credit_remaining_paisa))}
                </button>
              </li>
            ))}
          </ul>
          <button type="button" onClick={() => setCreatingCustomer(true)}>
            New customer
          </button>
          {creatingCustomer && (
            <div>
              <label>
                Customer name
                <input value={newName} onChange={(e) => setNewName(e.target.value)} />
              </label>
              <label>
                Customer phone
                <input inputMode="tel" value={newPhone} onChange={(e) => setNewPhone(e.target.value)} />
              </label>
              <button type="button" onClick={createCustomer}>
                Create customer
              </button>
            </div>
          )}
        </fieldset>
      )}
      <fieldset>
        <legend>Tenders</legend>
        <label>
          Tender method
          <select value={tenderMethod} onChange={(e) => setTenderMethod(e.target.value as TenderMethod)}>
            {TENDER_METHODS.map((m) => (
              <option key={m.value} value={m.value}>
                {m.label}
              </option>
            ))}
          </select>
        </label>
        <label>
          Tender amount (paisa)
          <input inputMode="numeric" value={tenderAmount} onChange={(e) => setTenderAmount(e.target.value)} />
        </label>
        <label>
          Reference
          <input value={reference} onChange={(e) => setReference(e.target.value)} />
        </label>
        <button type="button" onClick={addTender}>
          Add tender
        </button>
        <ul>
          {tenders.map((t, i) => (
            <li key={i}>
              {t.method} {rupees(exact(t.amount_paisa))}
              {t.reference ? ` (${t.reference})` : ""}
            </li>
          ))}
        </ul>
      </fieldset>
      <button type="button" onClick={complete} disabled={saving || lines.length === 0 || leaseLapsed}>
        Complete sale
      </button>
      {saving && <p>Saving the bill…</p>}
      {receipt && (
        <p>
          Receipt {receipt.receipt_number}
          {receipt.printed ? "" : " saved; it did not print"}
        </p>
      )}
      {error && <p role="alert">{error}</p>}
    </main>
  );
}
