// The bills list (docs/design/pos/Bills.dc.html; SYN-5, Q-126, Q-137, Q-144): the sales this
// counter holds, newest first, with whether the server has them, filtered by Today, Yesterday or
// a custom range (no This week: owner, 2026-12-15) and by a search. The right side shows the selected bill (lines, tenders, total) read
// from the stored document, with a reprint from it. The first bill is selected by default.
// Reading and reprinting save nothing and need no server. The list is read again after every
// sync (`refreshKey`, Q-143). Slice 12 (RET-1, RET-3; Q-162): "Return items" opens the bill on
// the Returns screen; a bill that has not synced can be cancelled with a reason, and a synced one
// voided with a reason and an approval given online. "Custom range" picks From and To on a
// calendar, shown as "From – To" with a clear button back to Today (owner, 2026-12-15).
// Returns, exchanges, cancellations and voids are rows of their own, tagged, with signed totals;
// a bill shows what it was against and its history, each opening that bill (Q-165, Q-169). Rows
// show the short number "#000013", the full one on hover (Q-168). Today,
// Yesterday and the range go by the counter's business date (the open shift's, else the last
// shift's), so a bill after midnight stays with its shift (Q-145).
import { type CSSProperties, useCallback, useEffect, useState } from "react";
import { ApprovalDialog, type ApprovalAction, type ApprovalUser } from "./ApprovalDialog";
import { DateRangePicker } from "./DateRangePicker";
import { plainError } from "./errors";
import { METHOD_LABELS, addDays, dateLabel, dateTimeLabel, localYmd, shortNumber, timeLabel } from "./format";
import { type Translate, useT } from "./i18n";
import { displayName } from "./LockScreen";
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
  /** "sale", "return", "exchange", "cancel" or "void"; a sale when absent (Q-165). */
  kind?: string;
  /** The original bill of a return, exchange, cancellation or void. */
  against_receipt_number?: string | null;
};

/** One entry of a bill's history (Q-165): kind "elsewhere" is units another counter took back. */
export type BillEvent = {
  kind: string;
  doc_id: string | null;
  receipt_number: string | null;
  occurred_at: string | null;
  units: number;
  amount_paisa: number;
};

type DetailLine = { name: string; quantity_base_units: number; pack_units: number; amount_paisa: number; discount_paisa: number };

/** The tag of a document that is not a sale, as an i18n key. */
const KIND_TAGS: Record<string, string> = { return: "Return", exchange: "Exchange", cancel: "Cancelled", void: "Voided" };

export type BillDetail = {
  doc_id: string;
  receipt_number: string;
  occurred_at: string;
  business_date: string;
  lines: DetailLine[];
  discount_paisa: number;
  cash_rounding_paisa: number;
  tenders: { method: string; amount_paisa: number }[];
  total_paisa: number;
  kind?: string;
  against_receipt_number?: string | null;
  returned_lines?: DetailLine[];
  history?: BillEvent[];
};

export type BillsApi = {
  bills(): Promise<Bill[]>;
  /** One stored bill's detail (the shell's bill_detail); without it the right side shows totals only. */
  detail?(docId: string): Promise<BillDetail>;
  reprint(docId: string): Promise<void>;
  /** Cancels a bill of this counter not yet synced (RET-3). */
  cancel?(receiptNumber: string, reason: string): Promise<Reversal>;
  /** Voids a synced bill with an approval (RET-3, PRM-2). */
  voidBill?(receiptNumber: string, reason: string, approvalId: string): Promise<Reversal>;
  cashiers?(): Promise<ApprovalUser[]>;
  requestApproval?(action: ApprovalAction, approverUserId: number, pin: string): Promise<string>;
};

/** A saved cancellation or void: what was refunded, and whether the slip printed. */
export type Reversal = { receipt_number: string; refund_paisa: number; cash_refund_paisa: number; khata_refund_paisa: number; printed: boolean };

type Day = "today" | "yesterday" | "range";

/** A custom range of business dates, both ends included. */
type Range = { from: string; to: string };

// Labels and words are English keys of the i18n table.
const DAYS: { value: Day; label: string; word: string }[] = [
  { value: "today", label: "Today", word: "today" },
  { value: "yesterday", label: "Yesterday", word: "yesterday" },
];

const COLUMNS = "130px 80px 1fr 60px 100px 110px 90px";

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

const sideButton: CSSProperties = {
  height: 40,
  padding: "0 12px",
  border: "1px solid #E3E6EF",
  borderRadius: 11,
  background: "#FFFFFF",
  color: "#1E2235",
  fontSize: 13,
  fontWeight: 500,
};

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

const kindTag: CSSProperties = {
  fontSize: 11,
  fontWeight: 600,
  padding: "1px 7px",
  borderRadius: 6,
  color: "#9A4A0A",
  background: "#FFF3E6",
  flex: "none",
};

/** Hidden on screen, read by screen readers and found by searches. */
const srOnly: CSSProperties = { position: "absolute", width: 1, height: 1, overflow: "hidden", clip: "rect(0 0 0 0)", whiteSpace: "nowrap" };

function pill(ok: boolean): CSSProperties {
  return {
    fontSize: 12,
    fontWeight: 500,
    padding: "3px 9px",
    borderRadius: 7,
    ...(ok ? { color: "#0E8A5F", background: "#E6F8F0" } : { color: "#B4580C", background: "#FFF3E6" }),
  };
}

function onDay(bill: Bill, day: Day, businessDate: string, range: Range | null): boolean {
  const date = bill.business_date;
  if (day === "range") return range !== null && date >= range.from && date <= range.to;
  if (day === "today") return date === businessDate;
  return day === "yesterday" && date === addDays(businessDate, -1);
}

export function BillsScreen({
  api,
  refreshKey = 0,
  businessDate = localYmd(),
  customer = null,
  onClearCustomer,
  onReturn,
}: {
  api: BillsApi;
  refreshKey?: number;
  /** The counter's business date, YYYY-MM-DD (Q-145); the local date when not given. */
  businessDate?: string;
  /** Only this customer's bills, on any day (the Customers screen's "See this customer's bills"). */
  customer?: { customer_id: number; name: string } | null;
  onClearCustomer?(): void;
  /** "Return items": the bill on the Returns screen. */
  onReturn?(receiptNumber: string): void;
}) {
  const [bills, setBills] = useState<Bill[] | null>(null);
  const [selected, setSelected] = useState<string | null>(null);
  const [detail, setDetail] = useState<BillDetail | null>(null);
  const [day, setDay] = useState<Day>("today");
  const [range, setRange] = useState<Range | null>(null);
  const [picking, setPicking] = useState(false);
  const [search, setSearch] = useState("");
  const [printed, setPrinted] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Cancelling or voiding the selected bill: its reason, and the approval dialog for a void.
  const [reversing, setReversing] = useState<"cancel" | "void" | null>(null);
  const [reason, setReason] = useState("");
  const [approving, setApproving] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const t = useT();

  const load = useCallback(() => {
    api.bills().then(
      (list) => setBills(list),
      (e: unknown) => setError(plainError(e, t)),
    );
  }, [api]);

  // Read on opening and again after every sync (Q-143).
  useEffect(load, [load, refreshKey]);

  const q = search.trim().toLowerCase();
  const shown = (bills ?? []).filter(
    (b) =>
      (customer !== null ? b.customer_id === customer.customer_id : onDay(b, day, businessDate, range)) &&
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
      (e: unknown) => live && setError(plainError(e, t)),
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
      setError(t("Not reprinted: {error}", { error: plainError(e, t) }));
    }
  }

  async function reverse(target: Bill, approvalId?: string) {
    setApproving(false);
    setBusy(true);
    setError(null);
    try {
      const done =
        approvalId === undefined
          ? await api.cancel!(target.receipt_number, reason.trim())
          : await api.voidBill!(target.receipt_number, reason.trim(), approvalId);
      const key = approvalId === undefined ? "Bill {number} cancelled. {amount} refunded." : "Bill {number} voided. {amount} refunded.";
      setNotice(`${t(key, { number: target.receipt_number, amount: rupees(BigInt(done.refund_paisa)) })}${done.printed ? "" : ` ${t("The slip did not print.")}`}`);
      setReversing(null);
      setReason("");
      load();
    } catch (e) {
      setError(plainError(e, t));
    } finally {
      setBusy(false);
    }
  }

  function confirmReversal(target: Bill) {
    if (reason.trim() === "") {
      setError(t("Type the reason."));
      return;
    }
    setError(null);
    if (reversing === "void") setApproving(true);
    else void reverse(target);
  }

  function openBill(receiptNumber: string | null, docId?: string | null) {
    const target = (bills ?? []).find((b) => (docId ? b.doc_id === docId : b.receipt_number === receiptNumber));
    if (!target) {
      setError(t("Bill {number} is not on this counter.", { number: receiptNumber ?? "" }));
      return;
    }
    setError(null);
    if (!shown.some((b) => b.doc_id === target.doc_id)) {
      setSearch("");
      setRange({ from: target.business_date, to: target.business_date });
      setDay("range");
    }
    setSelected(target.doc_id);
    setPrinted(null);
    setReversing(null);
  }

  const bill = shown.find((b) => b.doc_id === selected) ?? null;
  const billKind = bill?.kind ?? "sale";
  // A bill this counter has voided or cancelled, by its number: marked, and nothing more to do (RET-3).
  const reversed = new Map((bills ?? []).filter((b) => (b.kind === "void" || b.kind === "cancel") && b.against_receipt_number).map((b) => [b.against_receipt_number, b.kind]));
  const reversedAs = (b: Bill) => ((b.kind ?? "sale") === "sale" ? reversed.get(b.receipt_number) : undefined);
  const billReversed = bill !== null && (reversedAs(bill) ?? (billKind === "sale" ? detail?.history?.find((h) => h.kind === "void" || h.kind === "cancel")?.kind : undefined));
  const shownTotal = shown.reduce((sum, b) => sum + BigInt(b.total_paisa), 0n);
  const waiting = shown.filter((b) => !b.synced).length;
  const rangeText = range === null ? "" : `${dateLabel(range.from, t)} – ${dateLabel(range.to, t)}`;
  const word =
    customer !== null
      ? t("for {name}", { name: customer.name })
      : day === "range"
        ? t("from {from} to {to}", { from: range ? dateLabel(range.from, t) : "", to: range ? dateLabel(range.to, t) : "" })
        : t(DAYS.find((d) => d.value === day)?.word ?? "");
  // Sales and exchanges count as bills; the total is net of refunds (Q-165).
  const billCount = shown.filter((b) => (b.kind ?? "sale") === "sale" || b.kind === "exchange").length;
  const summary = `${t(billCount === 1 ? "{n} bill {when}" : "{n} bills {when}", { n: billCount, when: word })} · ${rupees(shownTotal)}${waiting > 0 ? ` · ${t("{n} waiting to upload", { n: waiting })}` : ""}`;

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
            <div style={{ position: "relative", display: "flex", gap: 8, alignItems: "center" }}>
              <div role="group" aria-label={t("When")} style={{ display: "flex", padding: 3, borderRadius: 12, background: "#ECEEF4" }}>
                {DAYS.map((d) => (
                  <button
                    key={d.value}
                    type="button"
                    aria-pressed={day === d.value}
                    onClick={() => {
                      setDay(d.value);
                      setRange(null);
                      setPicking(false);
                    }}
                    style={seg(day === d.value)}
                  >
                    {t(d.label)}
                  </button>
                ))}
                {day === "range" && range !== null ? (
                  <span style={{ ...seg(true), display: "flex", alignItems: "center", gap: 6, paddingInlineEnd: 6 }}>
                    <button type="button" onClick={() => setPicking((open) => !open)} aria-label={t("Custom range")} aria-expanded={picking} style={{ border: 0, background: "transparent", padding: 0, color: "inherit", font: "inherit" }}>
                      {rangeText}
                    </button>
                    <button
                      type="button"
                      aria-label={t("Clear dates")}
                      onClick={() => {
                        setRange(null);
                        setDay("today");
                        setPicking(false);
                      }}
                      style={{ width: 22, height: 22, border: 0, borderRadius: 6, background: "#F1EDFF", color: "#5536E0", fontSize: 14, lineHeight: 1 }}
                    >
                      ×
                    </button>
                  </span>
                ) : (
                  <button type="button" aria-expanded={picking} onClick={() => setPicking((open) => !open)} style={seg(false)}>
                    {t("Custom range")}
                  </button>
                )}
              </div>
              {picking && (
                <DateRangePicker
                  from={range?.from ?? null}
                  to={range?.to ?? null}
                  max={businessDate}
                  onClose={() => setPicking(false)}
                  onPick={(from, to) => {
                    setRange({ from, to });
                    setDay("range");
                    setPicking(false);
                  }}
                />
              )}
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
                  setReversing(null);
                  setReason("");
                }}
                style={{ width: "100%", display: "grid", gridTemplateColumns: COLUMNS, gap: 10, alignItems: "center", padding: "12px 18px", border: 0, borderBottom: "1px solid #F3F4F8", background: b.doc_id === selected ? "#F6F3FF" : "#FFFFFF", textAlign: "start", fontSize: 14 }}
              >
                <span title={b.receipt_number} style={{ position: "relative", display: "flex", alignItems: "center", gap: 6, minWidth: 0, fontWeight: 500, whiteSpace: "nowrap" }}>
                  <span style={srOnly}>{b.receipt_number}</span>
                  <span aria-hidden="true">{shortNumber(b.receipt_number)}</span>
                  {b.kind && KIND_TAGS[b.kind] && <span style={kindTag}>{t(KIND_TAGS[b.kind])}</span>}
                  {reversedAs(b) && <span style={kindTag}>{t(KIND_TAGS[reversedAs(b) ?? ""])}</span>}
                </span>
                <span style={{ color: "#6B7187" }}>{timeLabel(b.occurred_at, t)}</span>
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
                <span style={{ display: "flex", alignItems: "center", gap: 8 }}>
                  <span style={{ fontSize: 18, fontWeight: 600 }}>{bill.receipt_number}</span>
                  {KIND_TAGS[billKind] && <span style={kindTag}>{t(KIND_TAGS[billKind])}</span>}
                  {billReversed && <span style={kindTag}>{t(KIND_TAGS[billReversed])}</span>}
                </span>
                <span style={{ fontSize: 13, color: "#6B7187" }}>
                  {dateTimeLabel(bill.occurred_at, t)}
                  {bill.cashier_name ? ` · ${displayName(bill.cashier_name)}` : ""}
                </span>
                {bill.against_receipt_number && (
                  <button
                    type="button"
                    onClick={() => openBill(bill.against_receipt_number ?? null)}
                    title={bill.against_receipt_number}
                    style={{ alignSelf: "flex-start", border: 0, background: "transparent", padding: 0, fontSize: 13, fontWeight: 500, color: "#5536E0" }}
                  >
                    {t("Against {number}", { number: shortNumber(bill.against_receipt_number) })}
                  </button>
                )}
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
              {(detail?.returned_lines ?? []).map((l, i) => (
                <div key={`r${i}`} style={{ display: "flex", alignItems: "baseline", gap: 10, padding: "10px 0", borderBottom: "1px solid #F0F1F6" }}>
                  <span style={{ flex: 1, display: "flex", flexDirection: "column", gap: 2 }}>
                    <span style={{ fontSize: 14, fontWeight: 500 }}>{l.name}</span>
                    <span style={{ fontSize: 12, color: "#9A4A0A" }}>{t("{n} returned", { n: l.quantity_base_units })}</span>
                  </span>
                  <span style={{ fontSize: 14, fontWeight: 500, color: "#0E8A5F" }}>{rupees(BigInt(l.amount_paisa))}</span>
                </div>
              ))}
              {(detail?.history ?? []).length > 0 && (
                <div style={{ display: "flex", flexDirection: "column", gap: 6, padding: "12px 0 4px" }}>
                  <span style={{ fontSize: 11, fontWeight: 600, letterSpacing: ".5px", color: "#8A90A6" }}>{t("HISTORY")}</span>
                  <ul aria-label={t("History")} style={{ listStyle: "none", margin: 0, padding: 0, display: "flex", flexDirection: "column", gap: 6 }}>
                    {(detail?.history ?? []).map((h, i) => (
                      <li key={i} style={{ fontSize: 13 }}>
                        {h.kind === "elsewhere" ? (
                          <span style={{ color: "#6B7187" }}>{t(h.units === 1 ? "{n} unit returned at another counter" : "{n} units returned at another counter", { n: h.units })}</span>
                        ) : (
                          <button
                            type="button"
                            onClick={() => openBill(h.receipt_number, h.doc_id)}
                            title={h.receipt_number ?? undefined}
                            style={{ width: "100%", display: "flex", gap: 8, alignItems: "baseline", border: 0, borderRadius: 8, background: "#F8F8FC", padding: "8px 10px", textAlign: "start", fontSize: 13 }}
                          >
                            <span style={{ flex: 1, fontWeight: 500, color: "#5536E0" }}>
                              {t(KIND_TAGS[h.kind] ?? h.kind)} {shortNumber(h.receipt_number ?? "")}
                            </span>
                            <span style={{ color: "#6B7187" }}>
                              {t(h.units === 1 ? "{n} unit" : "{n} units", { n: h.units })}
                              {h.occurred_at ? ` · ${timeLabel(h.occurred_at, t)}` : ""}
                            </span>
                            <span style={{ fontWeight: 500 }}>{rupees(BigInt(h.amount_paisa))}</span>
                          </button>
                        )}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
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
            <div style={{ display: "flex", gap: 8 }}>
              {onReturn && !billReversed && (billKind === "sale" || billKind === "exchange") && (
                <button type="button" onClick={() => onReturn(bill.receipt_number)} style={{ ...sideButton, flex: 1 }}>
                  {t("Return items")}
                </button>
              )}
              {billKind === "sale" && !billReversed && !bill.synced && api.cancel && (
                <button type="button" onClick={() => { setReversing("cancel"); setError(null); }} style={{ ...sideButton, flex: 1, color: "#D6334F" }}>
                  {t("Cancel bill")}
                </button>
              )}
              {billKind === "sale" && !billReversed && bill.synced && api.voidBill && (
                <button type="button" onClick={() => { setReversing("void"); setError(null); }} style={{ ...sideButton, flex: 1, color: "#D6334F" }}>
                  {t("Void bill")}
                </button>
              )}
            </div>
            {reversing !== null && (
              <div style={{ display: "flex", flexDirection: "column", gap: 8, padding: 12, borderRadius: 12, background: "#FFF5F7" }}>
                <span style={{ fontSize: 13, color: "#6B7187" }}>
                  {reversing === "cancel"
                    ? t("The units go back on the shelf and what was paid is refunded. The bill has not synced, so no approval is needed.")
                    : t("The units go back on the shelf and what was paid is refunded. A void needs an approval while the counter is online.")}
                </span>
                <label htmlFor="reversal-reason" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
                  {t("Reason")}
                </label>
                <input id="reversal-reason" value={reason} maxLength={200} onChange={(e) => setReason(e.target.value)} style={{ height: 40, boxSizing: "border-box", border: "1px solid #E3E6EF", borderRadius: 10, padding: "0 12px", fontSize: 14 }} />
                <div style={{ display: "flex", gap: 8 }}>
                  <button type="button" onClick={() => setReversing(null)} style={{ ...sideButton, flex: 1 }}>
                    {t("Keep the bill")}
                  </button>
                  <button type="button" disabled={busy} onClick={() => confirmReversal(bill)} style={{ ...sideButton, flex: 1, border: 0, background: "#D6334F", color: "#FFFFFF" }}>
                    {reversing === "cancel" ? t("Confirm cancel") : t("Ask for approval")}
                  </button>
                </div>
              </div>
            )}
            {notice && (
              <p role="status" style={{ margin: 0, fontSize: 13, color: "#0E8A5F" }}>
                {notice}
              </p>
            )}
            {approving && api.cashiers && api.requestApproval && (
              <ApprovalDialog
                action="void_bill"
                cashiers={api.cashiers}
                requestApproval={api.requestApproval}
                onApproved={(id) => void reverse(bill, id)}
                onClose={() => setApproving(false)}
              />
            )}
          </>
        )}
      </aside>
    </div>
  );
}
