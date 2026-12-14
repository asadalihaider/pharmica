// The bills list (docs/design/pos/Bills.dc.html; SYN-5, Q-126, Q-137, Q-144): the sales this
// counter holds, newest first, with whether the server has them, filtered by Today, Yesterday or
// This week and by a search. The right side shows the selected bill (lines, tenders, total) read
// from the stored document, with a reprint from it. The first bill is selected by default.
// Reading and reprinting save nothing and need no server. The list is read again after every
// sync (`refreshKey`, Q-143). "Return items" waits for the returns slice (Q-126). Today,
// Yesterday and This week go by the counter's business date (the open shift's, else the last
// shift's), so a bill after midnight stays with its shift (Q-145).
import { type CSSProperties, useCallback, useEffect, useState } from "react";
import { METHOD_LABELS, addDays, dateLabel, localYmd, timeLabel, weekStartOf } from "./format";
import { type Translate, useT } from "./i18n";
import { rupees } from "./SaleScreen";

export type Bill = {
  doc_id: string;
  receipt_number: string;
  device_sequence: number;
  occurred_at: string;
  business_date: string;
  total_paisa: number;
  synced: boolean;
  /** The bill's customer by name; null or absent for a walk-in. */
  customer_name?: string | null;
  /** The bill's customer, when the counter knows the server ID (the Customers screen's filter). */
  customer_id?: number | null;
  /** How many lines the bill has. */
  item_count?: number;
  /** Tender methods, each once, in the order paid. */
  methods?: string[];
  /** The cashier who made the bill, when the counter knows the name. */
  cashier_name?: string | null;
};

export type BillDetail = {
  doc_id: string;
  receipt_number: string;
  occurred_at: string;
  business_date: string;
  lines: { name: string; quantity_base_units: number; pack_units: number; amount_paisa: number; discount_paisa: number }[];
  discount_paisa: number;
  cash_rounding_paisa: number;
  tenders: { method: string; amount_paisa: number }[];
  total_paisa: number;
};

export type BillsApi = {
  bills(): Promise<Bill[]>;
  /** One stored bill's detail (the shell's bill_detail); without it the right side shows totals only. */
  detail?(docId: string): Promise<BillDetail>;
  reprint(docId: string): Promise<void>;
};

type Day = "today" | "yesterday" | "week";

// Labels and words are English keys of the i18n table.
const DAYS: { value: Day; label: string; word: string }[] = [
  { value: "today", label: "Today", word: "today" },
  { value: "yesterday", label: "Yesterday", word: "yesterday" },
  { value: "week", label: "This week", word: "this week" },
];

const COLUMNS = "130px 80px 1fr 60px 100px 110px 90px";

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

/** "2 packs of 10" style quantity of a line. */
function quantityText(quantity: number, packUnits: number, t: Translate): string {
  if (packUnits > 1 && quantity % packUnits === 0) {
    const packs = quantity / packUnits;
    return t(packs === 1 ? "{n} pack of {size}" : "{n} packs of {size}", { n: packs, size: packUnits });
  }
  return t(quantity === 1 ? "{n} unit" : "{n} units", { n: quantity });
}

function paidBy(methods: string[] | undefined, t: Translate): string {
  if (!methods || methods.length === 0) return "";
  return methods.map((m) => t(METHOD_LABELS[m] ?? m)).join(" + ");
}

function seg(on: boolean): CSSProperties {
  return {
    height: 34,
    padding: "0 14px",
    border: 0,
    borderRadius: 9,
    fontSize: 13,
    ...(on
      ? { background: "#FFFFFF", color: "#5536E0", fontWeight: 600, boxShadow: "0 1px 3px rgba(30,34,53,.12)" }
      : { background: "transparent", color: "#4A5068", fontWeight: 500 }),
  };
}

function pill(ok: boolean): CSSProperties {
  return {
    fontSize: 12,
    fontWeight: 500,
    padding: "3px 9px",
    borderRadius: 7,
    ...(ok ? { color: "#0E8A5F", background: "#E6F8F0" } : { color: "#B4580C", background: "#FFF3E6" }),
  };
}

function onDay(bill: Bill, day: Day, businessDate: string): boolean {
  const date = bill.business_date;
  if (day === "today") return date === businessDate;
  if (day === "yesterday") return date === addDays(businessDate, -1);
  return date >= weekStartOf(businessDate) && date <= businessDate;
}

export function BillsScreen({
  api,
  refreshKey = 0,
  businessDate = localYmd(),
  customer = null,
  onClearCustomer,
}: {
  api: BillsApi;
  refreshKey?: number;
  /** The counter's business date, YYYY-MM-DD (Q-145); the local date when not given. */
  businessDate?: string;
  /** Only this customer's bills, on any day (the Customers screen's "See this customer's bills"). */
  customer?: { customer_id: number; name: string } | null;
  onClearCustomer?(): void;
}) {
  const [bills, setBills] = useState<Bill[] | null>(null);
  const [selected, setSelected] = useState<string | null>(null);
  const [detail, setDetail] = useState<BillDetail | null>(null);
  const [day, setDay] = useState<Day>("today");
  const [search, setSearch] = useState("");
  const [printed, setPrinted] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const t = useT();

  const load = useCallback(() => {
    api.bills().then(
      (list) => setBills(list),
      (e: unknown) => setError(message(e)),
    );
  }, [api]);

  // Read on opening and again after every sync (Q-143).
  useEffect(load, [load, refreshKey]);

  const q = search.trim().toLowerCase();
  const shown = (bills ?? []).filter(
    (b) =>
      (customer !== null ? b.customer_id === customer.customer_id : onDay(b, day, businessDate)) &&
      (q === "" || b.receipt_number.toLowerCase().includes(q) || (b.customer_name ?? "walk-in").toLowerCase().includes(q)),
  );

  // The first bill shown is selected by default.
  const selectedShown = shown.some((b) => b.doc_id === selected);
  const firstShown = shown[0]?.doc_id ?? null;
  useEffect(() => {
    if (!selectedShown) setSelected(firstShown);
  }, [selectedShown, firstShown]);

  useEffect(() => {
    setDetail(null);
    if (selected === null || !api.detail) return;
    let live = true;
    api.detail(selected).then(
      (d) => live && setDetail(d),
      (e: unknown) => live && setError(message(e)),
    );
    return () => {
      live = false;
    };
  }, [api, selected]);

  async function reprint(bill: Bill) {
    setError(null);
    setPrinted(null);
    try {
      await api.reprint(bill.doc_id);
      setPrinted(bill.doc_id);
    } catch (e) {
      setError(t("Not reprinted: {error}", { error: message(e) }));
    }
  }

  const bill = shown.find((b) => b.doc_id === selected) ?? null;
  const shownTotal = shown.reduce((sum, b) => sum + BigInt(b.total_paisa), 0n);
  const waiting = shown.filter((b) => !b.synced).length;
  const word = customer !== null ? t("for {name}", { name: customer.name }) : t(DAYS.find((d) => d.value === day)?.word ?? "");
  const summary = `${t(shown.length === 1 ? "{n} bill {when}" : "{n} bills {when}", { n: shown.length, when: word })} · ${rupees(shownTotal)}${waiting > 0 ? ` · ${t("{n} waiting to upload", { n: waiting })}` : ""}`;

  return (
    <div style={{ flex: 1, minHeight: 0, display: "flex", gap: 20, padding: "20px 24px" }}>
      <section style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 14 }}>
        <div style={{ display: "flex", gap: 10, alignItems: "center" }}>
          <div style={{ flex: 1, height: 46, boxSizing: "border-box", display: "flex", alignItems: "center", gap: 10, padding: "0 14px", background: "#FFFFFF", border: "1px solid #E3E6EF", borderRadius: 12 }}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#8A90A6" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
              <circle cx="11" cy="11" r="7" />
              <path d="M20 20l-4-4" />
            </svg>
            <input aria-label={t("Search bills")} value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t("Search bill number or customer")} style={{ flex: 1, border: 0, padding: 0, fontSize: 14, background: "transparent" }} />
          </div>
          {customer !== null ? (
            <div style={{ display: "flex", alignItems: "center", gap: 10, padding: "3px 3px 3px 14px", borderRadius: 12, background: "#F1EDFF", fontSize: 13, fontWeight: 500, color: "#5536E0" }}>
              <span>{t("Bills for {name}", { name: customer.name })}</span>
              <button type="button" onClick={() => onClearCustomer?.()} style={seg(true)}>
                {t("Show all bills")}
              </button>
            </div>
          ) : (
            <div role="group" aria-label={t("When")} style={{ display: "flex", padding: 3, borderRadius: 12, background: "#ECEEF4" }}>
              {DAYS.map((d) => (
                <button key={d.value} type="button" aria-pressed={day === d.value} onClick={() => setDay(d.value)} style={seg(day === d.value)}>
                  {t(d.label)}
                </button>
              ))}
            </div>
          )}
        </div>
        <div style={{ background: "#FFFFFF", border: "1px solid #ECEEF4", borderRadius: 16, boxShadow: "0 1px 2px rgba(30,34,53,.04)", flex: 1, minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" }}>
          <div style={{ display: "grid", gridTemplateColumns: COLUMNS, gap: 10, padding: "12px 18px", borderBottom: "1px solid #ECEEF4", fontSize: 11, fontWeight: 600, letterSpacing: ".5px", color: "#8A90A6" }}>
            <span>{t("BILL")}</span>
            <span>{t("TIME")}</span>
            <span>{t("CUSTOMER")}</span>
            <span>{t("ITEMS")}</span>
            <span>{t("PAID BY")}</span>
            <span style={{ textAlign: "end" }}>{t("TOTAL")}</span>
            <span>{t("STATUS")}</span>
          </div>
          <div style={{ flex: 1, overflow: "auto" }}>
            {shown.map((b) => (
              <button
                key={b.doc_id}
                type="button"
                aria-pressed={b.doc_id === selected}
                onClick={() => {
                  setSelected(b.doc_id);
                  setPrinted(null);
                  setError(null);
                }}
                style={{ width: "100%", display: "grid", gridTemplateColumns: COLUMNS, gap: 10, alignItems: "center", padding: "12px 18px", border: 0, borderBottom: "1px solid #F3F4F8", background: b.doc_id === selected ? "#F6F3FF" : "#FFFFFF", textAlign: "start", fontSize: 14 }}
              >
                <span style={{ fontWeight: 500, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{b.receipt_number}</span>
                <span style={{ color: "#6B7187" }}>{timeLabel(b.occurred_at)}</span>
                <span style={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{b.customer_name ?? t("Walk-in")}</span>
                <span style={{ color: "#6B7187" }}>{b.item_count ?? ""}</span>
                <span style={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{paidBy(b.methods, t)}</span>
                <span style={{ textAlign: "end", fontWeight: 600 }}>{rupees(BigInt(b.total_paisa))}</span>
                <span>
                  <span style={pill(b.synced)}>{b.synced ? t("Synced") : t("Waiting")}</span>
                </span>
              </button>
            ))}
            {bills !== null && shown.length === 0 && (
              <div style={{ padding: "50px 10px", textAlign: "center", display: "flex", flexDirection: "column", alignItems: "center", gap: 6 }}>
                <span style={{ fontSize: 15, fontWeight: 500 }}>{t("No bills {when}", { when: word })}</span>
                <span style={{ fontSize: 13, color: "#8A90A6" }}>{t("Bills made on this counter show up here.")}</span>
              </div>
            )}
          </div>
          <div style={{ padding: "10px 18px", borderTop: "1px solid #ECEEF4", fontSize: 13, color: "#6B7187" }}>{summary}</div>
        </div>
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
      </section>
      <aside aria-label={t("Selected bill")} style={{ width: 380, flex: "none", boxSizing: "border-box", background: "#FFFFFF", border: "1px solid #ECEEF4", borderRadius: 16, boxShadow: "0 1px 2px rgba(30,34,53,.04)", padding: 20, display: "flex", flexDirection: "column", gap: 14 }}>
        {bill === null ? (
          <div style={{ padding: "50px 10px", textAlign: "center", display: "flex", flexDirection: "column", alignItems: "center", gap: 6 }}>
            <span style={{ fontSize: 15, fontWeight: 500 }}>{t("No bill selected")}</span>
            <span style={{ fontSize: 13, color: "#8A90A6" }}>{t("Pick a bill to see what was sold.")}</span>
          </div>
        ) : (
          <>
            <div style={{ display: "flex", alignItems: "flex-start", justifyContent: "space-between" }}>
              <div style={{ display: "flex", flexDirection: "column", gap: 3 }}>
                <span style={{ fontSize: 12, color: "#8A90A6" }}>{t("BILL")}</span>
                <span style={{ fontSize: 18, fontWeight: 600 }}>{bill.receipt_number}</span>
                <span style={{ fontSize: 13, color: "#6B7187" }}>
                  {dateLabel(bill.occurred_at)}, {timeLabel(bill.occurred_at)}
                  {bill.cashier_name ? ` · ${bill.cashier_name}` : ""}
                </span>
              </div>
              <span style={pill(bill.synced)}>{bill.synced ? t("Synced") : t("Waiting")}</span>
            </div>
            <div style={{ display: "flex", justifyContent: "space-between", padding: "10px 12px", borderRadius: 10, background: "#F8F8FC", fontSize: 13 }}>
              <span style={{ color: "#6B7187" }}>{t("Customer")}</span>
              <span style={{ fontWeight: 500 }}>{bill.customer_name ?? t("Walk-in")}</span>
            </div>
            <div style={{ flex: 1, minHeight: 0, overflow: "auto", display: "flex", flexDirection: "column" }}>
              {(detail?.lines ?? []).map((l, i) => (
                <div key={i} style={{ display: "flex", alignItems: "baseline", gap: 10, padding: "10px 0", borderBottom: "1px solid #F0F1F6" }}>
                  <span style={{ flex: 1, display: "flex", flexDirection: "column", gap: 2 }}>
                    <span style={{ fontSize: 14, fontWeight: 500 }}>{l.name}</span>
                    <span style={{ fontSize: 12, color: "#8A90A6" }}>{quantityText(l.quantity_base_units, l.pack_units, t)}</span>
                  </span>
                  <span style={{ fontSize: 14, fontWeight: 500 }}>{rupees(BigInt(l.amount_paisa))}</span>
                </div>
              ))}
              {detail && detail.discount_paisa > 0 && (
                <div style={{ display: "flex", justifyContent: "space-between", padding: "10px 0", fontSize: 13, color: "#6B7187" }}>
                  <span>{t("Discount")}</span>
                  <span style={{ color: "#0E8A5F" }}>− {rupees(BigInt(detail.discount_paisa))}</span>
                </div>
              )}
              {detail && detail.cash_rounding_paisa !== 0 && (
                <div style={{ display: "flex", justifyContent: "space-between", padding: "10px 0", fontSize: 13, color: "#6B7187" }}>
                  <span>{t("Cash rounding")}</span>
                  <span>{rupees(BigInt(detail.cash_rounding_paisa))}</span>
                </div>
              )}
              {detail && detail.tenders.length > 1 &&
                detail.tenders.map((tender, i) => (
                  <div key={i} style={{ display: "flex", justifyContent: "space-between", padding: "4px 0", fontSize: 13, color: "#6B7187" }}>
                    <span>{t(METHOD_LABELS[tender.method] ?? tender.method)}</span>
                    <span>{rupees(BigInt(tender.amount_paisa))}</span>
                  </div>
                ))}
            </div>
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "baseline" }}>
              <span style={{ fontSize: 14, color: "#6B7187" }}>{t("Paid by {method}", { method: paidBy(bill.methods ?? detail?.tenders.map((tender) => tender.method), t) })}</span>
              <span style={{ fontSize: 22, fontWeight: 600 }} data-testid="bill-total" data-paisa={String(bill.total_paisa)}>
                {rupees(BigInt(bill.total_paisa))}
              </span>
            </div>
            <button
              type="button"
              onClick={() => void reprint(bill)}
              aria-label={t("Reprint {number}", { number: bill.receipt_number })}
              style={{ height: 44, border: "1px solid #E3E6EF", borderRadius: 12, background: "#FFFFFF", color: "#1E2235", fontSize: 14, fontWeight: 500 }}
            >
              {printed === bill.doc_id ? t("Printed ✓") : t("Reprint receipt")}
            </button>
          </>
        )}
      </aside>
    </div>
  );
}
