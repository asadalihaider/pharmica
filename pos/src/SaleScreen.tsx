// The one sale screen (slice 4; tender entry from slice 6, ACC-4). Money is integer paisa and
// quantities integer base units (sale.schema.json). A receipt shows only after the shell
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

export type SaleDraft = {
  cashier_user_id?: number;
  lines: { pack_id: number; quantity_base_units: number }[];
  tenders?: Tender[];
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
};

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

export function SaleScreen({ api, cashierUserId }: { api: SaleApi; cashierUserId?: number }) {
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
    if (lines.length === 0 || saving) return;
    setSaving(true);
    setError(null);
    setReceipt(null);
    const draft: SaleDraft = {
      lines: lines.map((l) => ({ pack_id: l.pack.pack_id, quantity_base_units: l.quantity_base_units })),
    };
    // No tenders entered: the shell takes the whole total in cash.
    if (tenders.length > 0) draft.tenders = tenders;
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    try {
      const done = await api.completeSale(draft);
      setReceipt(done);
      setLines([]);
      setTenders([]);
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
      <button type="button" onClick={complete} disabled={saving || lines.length === 0}>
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
