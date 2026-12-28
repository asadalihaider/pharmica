// The Returns screen (docs/design/pos/Returns.dc.html; RET-1, RET-2, PRM-2; Q-162). A bill of the
// store within the store's return window (1 to 90 days, Q-163), or one of this counter's, is found by its number; the cashier picks how
// many of each line come back with − and +, never more than is left of the line. The refund is
// worked out as the shell does: units x paid / sold, rounded down, and the line's last units take
// the rest of what was paid; the bill's udhaar comes off the khata first, the rest is cash.
// Refund saves a `return` document and prints the slip; offline, cash refunds are capped per
// shift and a refund above what is left is refused here, on the refund. Exchange takes the
// picked items to the sale screen as a credit. "No bill?" takes a return without a bill: a
// medicine, units, a reason and an approval given online.
import { type CSSProperties, useCallback, useEffect, useState } from "react";
import { ApprovalDialog, type ApprovalAction, type ApprovalUser } from "./ApprovalDialog";
import type { Bill } from "./BillsScreen";
import { plainError } from "./errors";
import { dateTimeLabel, shortNumber, timeLabel } from "./format";
import { useT } from "./i18n";
import { typedNumber, wholeNumber } from "./numbers";
import { type CatalogPack, lineAmountPaisa, rupees } from "./SaleScreen";

export type FoundBillLine = {
  line_id: string;
  product_id: number;
  name: string;
  pack_units: number;
  quantity_base_units: number;
  paid_paisa: number;
  remaining_base_units: number;
};

export type FoundBill = {
  device_id: number;
  doc_id: string;
  receipt_number: string;
  occurred_at: string;
  customer_id: number | null;
  customer_name?: string | null;
  total_paisa: number;
  udhaar_paisa: number;
  own: boolean;
  synced: boolean;
  voided: boolean;
  lines: FoundBillLine[];
};

export type ReturnLine = { original_line_id: string; quantity_base_units: number };

export type CompletedRefund = {
  doc_id?: string;
  receipt_number: string;
  device_sequence?: number;
  refund_paisa: number;
  cash_refund_paisa: number;
  khata_refund_paisa: number;
  printed: boolean;
};

export type NoBillReturn = {
  lines: { pack_id: number; quantity_base_units: number }[];
  reason: string;
  reason_note?: string;
  approval_id: string;
};

/** Items given back in an exchange, carried to the sale screen as a credit (RET-1). */
export type ExchangeCredit = {
  receipt_number: string;
  lines: ReturnLine[];
  credit_paisa: number;
  /** What of an amount paid back comes off the bill's khata before any cash (RET-1). */
  khata_paisa?: number;
};

export type ReturnsApi = {
  findBill(receiptNumber: string): Promise<FoundBill | null>;
  /** Cash this shift may still refund offline; null online, where there is no cap. */
  offlineRefundLeft(): Promise<number | null>;
  /** How many days after a sale a return is accepted (RET-1, Q-163); 90 when not given. */
  returnWindowDays?(): Promise<number>;
  /** The counter's bills list (the Bills screen's), for today's figures (Q-166). */
  bills?(): Promise<Bill[]>;
  recordReturn(refund: { receipt_number: string; lines: ReturnLine[] }): Promise<CompletedRefund>;
  recordReturnWithoutBill(refund: NoBillReturn): Promise<CompletedRefund>;
  catalog(): Promise<CatalogPack[]>;
  cashiers(): Promise<ApprovalUser[]>;
  requestApproval(action: ApprovalAction, approverUserId: number, pin: string): Promise<string>;
};

/** Reasons for a return without a bill (return.schema.json), labels as i18n keys. */
const REASONS: { value: string; label: string }[] = [
  { value: "wrong_medicine", label: "Wrong medicine" },
  { value: "damaged", label: "Damaged" },
  { value: "near_expiry", label: "Near expiry" },
  { value: "doctor_changed", label: "Doctor changed the medicine" },
  { value: "other", label: "Other" },
];

/** floor(units x paid / sold) in exact integers. */
function share(units: number, paid: number, sold: number): bigint {
  return sold <= 0 ? 0n : (BigInt(units) * BigInt(paid)) / BigInt(sold);
}

/** What returns took of the line so far, as the shell counts it. */
function refundedSoFar(l: FoundBillLine): bigint {
  return share(l.quantity_base_units - l.remaining_base_units, l.paid_paisa, l.quantity_base_units);
}

/** The refund for `units` of the line: the last units take the rest of what was paid (Q-162). */
export function lineRefund(l: FoundBillLine, units: number): bigint {
  if (units <= 0) return 0n;
  if (units >= l.remaining_base_units) {
    const rest = BigInt(l.paid_paisa) - refundedSoFar(l);
    return rest > 0n ? rest : 0n;
  }
  return share(units, l.paid_paisa, l.quantity_base_units);
}

const card: CSSProperties = {
  background: "#FFFFFF",
  border: "1px solid #ECEEF4",
  borderRadius: 16,
  boxShadow: "0 1px 2px rgba(30,34,53,.04)",
};

const stepper: CSSProperties = {
  width: 34,
  height: 34,
  border: "1px solid #E3E6EF",
  borderRadius: 9,
  background: "#FFFFFF",
  fontSize: 18,
  lineHeight: 1,
  color: "#4A5068",
};

const field: CSSProperties = {
  height: 42,
  boxSizing: "border-box",
  border: "1px solid #E3E6EF",
  borderRadius: 10,
  padding: "0 12px",
  fontSize: 14,
  background: "#FFFFFF",
};

const COLUMNS = "1fr 70px 150px 110px";

type Toast = { kind: "ok" | "warn" | "error"; text: string };

const KIND_LABELS: Record<string, string> = { return: "Return", exchange: "Exchange", cancel: "Cancelled", void: "Voided" };

const tile: CSSProperties = { padding: "12px 14px", borderRadius: 12, background: "#F8F8FC", display: "flex", flexDirection: "column", gap: 2 };

export function ReturnsScreen({
  api,
  receipt,
  onExchange,
  onSaved,
  businessDate,
}: {
  api: ReturnsApi;
  /** The counter's business date, for today's figures (Q-166). */
  businessDate?: string;
  /** A bill to open at once, from the Bills screen's "Return items". */
  receipt?: string | null;
  onExchange?(credit: ExchangeCredit): void;
  /** Called after a return is saved (the app then syncs). */
  onSaved?(): void;
}) {
  const t = useT();
  const [number, setNumber] = useState(receipt ?? "");
  const [bill, setBill] = useState<FoundBill | null>(null);
  // The quantity typed for each line, as text; one that is not a whole number up to what is left counts as 0.
  const [typed, setTyped] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [overCap, setOverCap] = useState(false);
  const [toast, setToast] = useState<Toast | null>(null);
  // Return without a bill.
  const [noBill, setNoBill] = useState(false);
  const [packs, setPacks] = useState<CatalogPack[]>([]);
  const [packId, setPackId] = useState("");
  const [units, setUnits] = useState("");
  const [reason, setReason] = useState("");
  const [note, setNote] = useState("");
  const [approving, setApproving] = useState(false);
  const [windowDays, setWindowDays] = useState(90);

  useEffect(() => {
    api.returnWindowDays?.().then(setWindowDays, () => undefined);
  }, [api]);

  // Today's returns, exchanges, cancellations and voids on this counter (Q-166), again after each
  // save.
  const [todays, setTodays] = useState<Bill[]>([]);
  useEffect(() => {
    let live = true;
    api.bills?.().then(
      (all) => live && setTodays(all.filter((b) => b.kind && b.kind !== "sale" && (businessDate === undefined || b.business_date === businessDate))),
      () => undefined,
    );
    return () => {
      live = false;
    };
  }, [api, businessDate, toast]);
  const returnsToday = todays.filter((b) => b.kind === "return").length;
  const exchangesToday = todays.filter((b) => b.kind === "exchange").length;
  const refundedToday = todays.filter((b) => b.kind !== "exchange").reduce((sum, b) => sum - BigInt(b.total_paisa), 0n);

  const find = useCallback(
    async (receiptNumber: string, keepToast = false) => {
      setError(null);
      setOverCap(false);
      if (!keepToast) setToast(null);
      if (receiptNumber.trim() === "") {
        setError(t("Type the bill number from the receipt."));
        return;
      }
      try {
        const found = await api.findBill(receiptNumber);
        setTyped({});
        setBill(found);
        if (found === null) setError(t("No bill {number} on this counter. Bills of the last {days} days can be returned.", { number: receiptNumber.trim().toUpperCase(), days: windowDays }));
        else if (found.voided) setError(t("This bill was voided or cancelled. Nothing can come back."));
      } catch (e) {
        setError(plainError(e, t));
      }
    },
    [api, t, windowDays],
  );

  // A bill sent from the Bills screen opens at once.
  useEffect(() => {
    if (receipt) {
      setNumber(receipt);
      void find(receipt);
    }
  }, [receipt, find]);

  useEffect(() => {
    if (!noBill) return;
    api.catalog().then(setPacks, (e: unknown) => setError(plainError(e, t)));
  }, [api, noBill]);

  const lines = bill?.lines ?? [];
  const picked = Object.fromEntries(lines.map((l) => [l.line_id, unitsOf(l) ?? 0]));
  const badQuantity = lines.some((l) => unitsOf(l) === null);
  const chosen = lines.filter((l) => (picked[l.line_id] ?? 0) > 0);
  const refund = chosen.reduce((sum, l) => sum + lineRefund(l, picked[l.line_id]), 0n);
  const refundedBefore = lines.reduce((sum, l) => sum + refundedSoFar(l), 0n);
  const udhaarLeft = bill && bill.customer_id !== null ? BigInt(bill.udhaar_paisa) - refundedBefore : 0n;
  const khata = udhaarLeft > 0n ? (refund < udhaarLeft ? refund : udhaarLeft) : 0n;
  // Cash is paid back in whole rupees, rounded down as the shell does (ACC-4, Q-268).
  const cash = refund - khata - ((refund - khata) % 100n);
  const canSubmit = chosen.length > 0 && !badQuantity;
  const items = chosen.reduce((sum, l) => sum + picked[l.line_id], 0);
  const returnLines: ReturnLine[] = chosen.map((l) => ({ original_line_id: l.line_id, quantity_base_units: picked[l.line_id] }));

  function step(l: FoundBillLine, by: number) {
    setOverCap(false);
    setError(null);
    const next = Math.min(Math.max((picked[l.line_id] ?? 0) + by, 0), l.remaining_base_units);
    setTyped((current) => ({ ...current, [l.line_id]: String(next) }));
  }

  /** The units typed for a line (0 when empty), or null when it is not a whole number up to what is left. */
  function unitsOf(l: FoundBillLine): number | null {
    const text = (typed[l.line_id] ?? "").trim();
    return text === "" ? 0 : wholeNumber(text, l.remaining_base_units);
  }

  async function submit() {
    if (!bill || busy || !canSubmit) return;
    setBusy(true);
    setError(null);
    setToast(null);
    try {
      // Offline, cash refunds are capped per shift (Q-162): refused here, on the refund.
      const left = await api.offlineRefundLeft();
      if (left !== null && cash > BigInt(left)) {
        setOverCap(true);
        setError(t("Offline, this shift can pay back at most {amount} more in cash. Sync first, or put the refund on the customer's khata.", { amount: rupees(BigInt(left)) }));
        return;
      }
      const done = await api.recordReturn({ receipt_number: bill.receipt_number, lines: returnLines });
      setToast(saved(done));
      onSaved?.();
      await find(bill.receipt_number, true);
    } catch (e) {
      setError(t("The return was not saved: {error}", { error: plainError(e, t) }));
    } finally {
      setBusy(false);
    }
  }

  function saved(done: CompletedRefund): Toast {
    return done.printed
      ? { kind: "ok", text: t("Return {number} saved. Refund slip printed.", { number: done.receipt_number }) }
      : { kind: "warn", text: t("Return {number} saved. The slip did not print.", { number: done.receipt_number }) };
  }

  // What a return without a bill pays back: the pack's price for the units, rounded down (RET-2, Q-268).
  const noBillPack = packs.find((p) => String(p.pack_id) === packId);
  const noBillUnits = wholeNumber(units, 1_000_000);
  const noBillExact = noBillPack && noBillUnits ? lineAmountPaisa(noBillUnits, noBillPack.pack_price_paisa, noBillPack.pack_units) : null;
  const noBillRefund = noBillExact === null ? null : noBillExact - (noBillExact % 100n);

  function askNoBillApproval() {
    setError(null);
    setToast(null);
    const qty = wholeNumber(units, 1_000_000);
    if (packId === "") return setError(t("Pick the medicine that came back."));
    if (qty === null || qty < 1) return setError(t("Enter how many units came back, a whole number."));
    if (reason === "") return setError(t("Pick why the medicine came back."));
    setApproving(true);
  }

  async function returnWithoutBill(approvalId: string) {
    setApproving(false);
    const qty = wholeNumber(units, 1_000_000);
    if (qty === null) return;
    setBusy(true);
    try {
      const refundNoBill: NoBillReturn = {
        lines: [{ pack_id: Number(packId), quantity_base_units: qty }],
        reason,
        approval_id: approvalId,
      };
      if (note.trim() !== "") refundNoBill.reason_note = note.trim();
      const done = await api.recordReturnWithoutBill(refundNoBill);
      setToast(saved(done));
      setPackId("");
      setUnits("");
      setReason("");
      setNote("");
      onSaved?.();
    } catch (e) {
      setError(t("The return was not saved: {error}", { error: plainError(e, t) }));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div style={{ flex: 1, minHeight: 0, display: "flex", gap: 20, padding: "20px 24px" }}>
      <section style={{ ...card, flex: 1, minWidth: 0, display: "flex", flexDirection: "column", padding: 20, gap: 14 }}>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            void find(number);
          }}
          style={{ display: "flex", gap: 10, alignItems: "flex-end" }}
        >
          <div style={{ flex: 1, display: "flex", flexDirection: "column", gap: 6 }}>
            <label htmlFor="return-bill" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
              {t("Bill number")}
            </label>
            <input id="return-bill" value={number} onChange={(e) => setNumber(e.target.value)} placeholder="B1-W1-E1-000118" style={{ ...field, height: 46, fontSize: 15 }} />
          </div>
          <button type="submit" style={{ height: 46, padding: "0 20px", border: 0, borderRadius: 12, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
            {t("Find bill")}
          </button>
        </form>
        <span style={{ marginTop: -6, fontSize: 12, color: "#8A90A6" }}>{t("Returns are accepted within {days} days of the sale.", { days: windowDays })}</span>

        {bill && (
          <>
            <div style={{ display: "flex", alignItems: "center", gap: 12 }}>
              <div style={{ flex: 1, display: "flex", flexDirection: "column", gap: 3 }}>
                <span style={{ fontSize: 18, fontWeight: 600 }}>{bill.receipt_number}</span>
                <span style={{ fontSize: 13, color: "#6B7187" }}>
                  {dateTimeLabel(bill.occurred_at, t)} · {bill.customer_name ?? (bill.customer_id === null ? t("Walk-in") : t("Customer"))}
                  {bill.udhaar_paisa > 0 ? ` · ${t("{amount} on khata", { amount: rupees(BigInt(bill.udhaar_paisa)) })}` : ""}
                </span>
              </div>
              <span style={{ fontSize: 12, fontWeight: 500, padding: "4px 10px", borderRadius: 8, color: "#0E8A5F", background: "#E6F8F0" }}>{t("Within {days} days", { days: windowDays })}</span>
            </div>
            <div style={{ display: "grid", gridTemplateColumns: COLUMNS, gap: 10, padding: "8px 4px", borderBottom: "1px solid #ECEEF4", fontSize: 11, fontWeight: 600, letterSpacing: ".5px", color: "#8A90A6" }}>
              <span>{t("MEDICINE")}</span>
              <span>{t("SOLD")}</span>
              <span>{t("RETURN")}</span>
              <span style={{ textAlign: "end" }}>{t("REFUND")}</span>
            </div>
            <div style={{ flex: 1, minHeight: 0, overflow: "auto" }}>
              {lines.map((l) => {
                const q = picked[l.line_id] ?? 0;
                const wrong = unitsOf(l) === null;
                return (
                  <div key={l.line_id} style={{ display: "grid", gridTemplateColumns: COLUMNS, gap: 10, alignItems: "center", padding: "10px 4px", borderBottom: "1px solid #F3F4F8", fontSize: 14 }}>
                    <span style={{ display: "flex", flexDirection: "column", gap: 2 }}>
                      <span style={{ fontWeight: 500 }}>{l.name}</span>
                      <span style={{ fontSize: 12, color: "#8A90A6", display: "flex", gap: 6, alignItems: "center", flexWrap: "wrap" }}>
                        <span>{rupees(BigInt(l.paid_paisa))}</span>
                        {l.quantity_base_units > l.remaining_base_units && (
                          <span
                            data-testid={`returned-${l.line_id}`}
                            style={{ fontSize: 11, fontWeight: 600, padding: "1px 7px", borderRadius: 6, color: "#9A4A0A", background: "#FFF3E6" }}
                          >
                            {l.remaining_base_units === 0 ? t("All returned") : t("{n} returned", { n: l.quantity_base_units - l.remaining_base_units })}
                          </span>
                        )}
                        {l.remaining_base_units > 0 && <span>{t("{n} left to return", { n: l.remaining_base_units })}</span>}
                      </span>
                    </span>
                    <span style={{ color: "#6B7187" }}>{l.quantity_base_units}</span>
                    <span style={{ display: "flex", alignItems: "center", gap: 6, flexWrap: "wrap" }}>
                      <button type="button" aria-label={t("Less {name}", { name: l.name })} onClick={() => step(l, -1)} disabled={q === 0 || bill.voided} style={stepper}>
                        −
                      </button>
                      <input
                        data-testid={`return-qty-${l.line_id}`}
                        aria-label={t("Units of {name} to return", { name: l.name })}
                        aria-invalid={wrong ? true : undefined}
                        inputMode="numeric"
                        disabled={l.remaining_base_units === 0 || bill.voided}
                        value={typed[l.line_id] ?? "0"}
                        onFocus={(e) => e.target.select()}
                        onChange={(e) => {
                          const text = typedNumber(e.target.value);
                          setOverCap(false);
                          setError(null);
                          setTyped((current) => ({ ...current, [l.line_id]: text }));
                        }}
                        style={{ width: 48, height: 34, boxSizing: "border-box", border: "1px solid #E3E6EF", borderRadius: 9, padding: 0, textAlign: "center", fontSize: 14, fontWeight: 600, color: wrong ? "#D6334F" : "#1E2235" }}
                      />
                      <button type="button" aria-label={t("More {name}", { name: l.name })} onClick={() => step(l, 1)} disabled={q >= l.remaining_base_units || bill.voided} style={stepper}>
                        +
                      </button>
                      {l.pack_units > 1 && l.remaining_base_units >= l.pack_units && (
                        <button
                          type="button"
                          aria-label={t("One pack more of {name}", { name: l.name })}
                          onClick={() => step(l, l.pack_units)}
                          disabled={q + l.pack_units > l.remaining_base_units || bill.voided}
                          style={{ border: 0, background: "transparent", padding: 0, fontSize: 12, fontWeight: 500, color: "#6D4AFF" }}
                        >
                          + {t("Pack of {n}", { n: l.pack_units })}
                        </button>
                      )}
                      {wrong && <span className="field-error">{t("Enter a whole number up to {n}.", { n: l.remaining_base_units })}</span>}
                    </span>
                    <span style={{ textAlign: "end", fontWeight: 500 }}>{q > 0 ? rupees(lineRefund(l, q)) : "—"}</span>
                  </div>
                );
              })}
            </div>
            <p style={{ margin: 0, fontSize: 12, color: "#8A90A6" }}>{t("Returned medicines go to quarantine until a manager checks them. They are not sold again from the counter.")}</p>
          </>
        )}
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
        {!bill && api.bills && (
          <div style={{ display: "flex", flexDirection: "column", gap: 12, marginTop: 6 }}>
            <div style={{ display: "grid", gridTemplateColumns: "repeat(3, 1fr)", gap: 10 }}>
              <div style={tile}>
                <span style={{ fontSize: 12, color: "#6B7187" }}>{t("Returns today")}</span>
                <span data-testid="returns-today" style={{ fontSize: 20, fontWeight: 600 }}>{returnsToday}</span>
              </div>
              <div style={tile}>
                <span style={{ fontSize: 12, color: "#6B7187" }}>{t("Refunded today")}</span>
                <span data-testid="refunded-today" style={{ fontSize: 20, fontWeight: 600 }}>{rupees(refundedToday)}</span>
              </div>
              <div style={tile}>
                <span style={{ fontSize: 12, color: "#6B7187" }}>{t("Exchanges today")}</span>
                <span data-testid="exchanges-today" style={{ fontSize: 20, fontWeight: 600 }}>{exchangesToday}</span>
              </div>
            </div>
            <span style={{ fontSize: 11, fontWeight: 600, letterSpacing: ".5px", color: "#8A90A6" }}>{t("TODAY'S RETURNS")}</span>
            <ul aria-label={t("Today's returns")} style={{ listStyle: "none", margin: 0, padding: 0, display: "flex", flexDirection: "column", gap: 6 }}>
              {todays.map((b) => (
                <li key={b.doc_id}>
                  <button
                    type="button"
                    disabled={!b.against_receipt_number}
                    title={b.receipt_number}
                    onClick={() => {
                      if (!b.against_receipt_number) return;
                      setNumber(b.against_receipt_number);
                      void find(b.against_receipt_number);
                    }}
                    style={{ width: "100%", display: "flex", gap: 10, alignItems: "baseline", border: "1px solid #ECEEF4", borderRadius: 10, background: "#FFFFFF", padding: "10px 12px", textAlign: "start", fontSize: 13 }}
                  >
                    <span style={{ fontWeight: 600 }}>{shortNumber(b.receipt_number)}</span>
                    <span style={{ color: "#9A4A0A" }}>{t(KIND_LABELS[b.kind ?? ""] ?? "Return")}</span>
                    <span style={{ flex: 1, color: "#6B7187" }}>
                      {b.against_receipt_number ? t("Against {number}", { number: shortNumber(b.against_receipt_number) }) : t("No bill")}
                      {` · ${timeLabel(b.occurred_at, t)}`}
                    </span>
                    <span style={{ fontWeight: 500 }}>{rupees(BigInt(b.total_paisa))}</span>
                  </button>
                </li>
              ))}
              {todays.length === 0 && <li style={{ fontSize: 13, color: "#8A90A6" }}>{t("No returns yet today.")}</li>}
            </ul>
          </div>
        )}
      </section>

      <aside style={{ width: 360, flex: "none", display: "flex", flexDirection: "column", gap: 16 }}>
        <div style={{ ...card, padding: 20, display: "flex", flexDirection: "column", gap: 12 }}>
          <span style={{ fontSize: 16, fontWeight: 600 }}>{t("Refund")}</span>
          <div style={{ display: "flex", justifyContent: "space-between", fontSize: 14, color: "#6B7187" }}>
            <span>{t("Items returned")}</span>
            <span style={{ color: "#1E2235", fontWeight: 500 }}>{items}</span>
          </div>
          {khata > 0n && (
            <div style={{ display: "flex", justifyContent: "space-between", fontSize: 14, color: "#6B7187" }}>
              <span>{t("Off khata")}</span>
              <span style={{ color: "#1E2235", fontWeight: 500 }}>{rupees(khata)}</span>
            </div>
          )}
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "baseline" }}>
            <span style={{ fontSize: 14, color: "#6B7187" }}>{t("Refund in cash")}</span>
            <span
              data-testid="refund-total"
              data-paisa={String(refund)}
              aria-invalid={overCap ? "true" : undefined}
              style={{ fontSize: 22, fontWeight: 600, color: overCap ? "#D6334F" : "#1E2235", borderBottom: overCap ? "2px solid #D6334F" : "2px solid transparent" }}
            >
              {rupees(cash)}
            </span>
          </div>
          <button
            type="button"
            onClick={() => void submit()}
            disabled={busy || !canSubmit}
            style={{ height: 50, border: 0, borderRadius: 14, background: canSubmit && !busy ? "#6D4AFF" : "#C2B6F5", color: "#FFFFFF", fontSize: 16, fontWeight: 600 }}
          >
            {busy ? t("Saving…") : t("Refund {amount}", { amount: rupees(khata + cash) })}
          </button>
          <button
            type="button"
            onClick={() => bill && onExchange?.({ receipt_number: bill.receipt_number, lines: returnLines, credit_paisa: Number(refund), ...(udhaarLeft > 0n ? { khata_paisa: Number(udhaarLeft) } : {}) })}
            disabled={!canSubmit || !onExchange}
            style={{ height: 44, border: "1px solid #E3E6EF", borderRadius: 12, background: "#FFFFFF", fontSize: 14, fontWeight: 500 }}
          >
            {t("Exchange")}
          </button>
          {toast && (
            <p role="status" style={{ margin: 0, fontSize: 13, color: toast.kind === "ok" ? "#0E8A5F" : "#9A4A0A" }}>
              {toast.text}
            </p>
          )}
        </div>

        <div style={{ ...card, padding: 20, display: "flex", flexDirection: "column", gap: 10 }}>
          <button type="button" onClick={() => setNoBill((open) => !open)} aria-expanded={noBill} style={{ alignSelf: "flex-start", border: 0, background: "transparent", padding: 0, fontSize: 15, fontWeight: 600, color: "#5536E0" }}>
            {t("No bill?")}
          </button>
          <span style={{ fontSize: 13, color: "#6B7187" }}>{t("A return without a bill needs the approval of a user allowed to give it, with their own PIN, while the counter is online.")}</span>
          {noBill && (
            <>
              <label htmlFor="nobill-medicine" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068", marginBottom: -6 }}>
                {t("Medicine")}
              </label>
              <select id="nobill-medicine" value={packId} onChange={(e) => setPackId(e.target.value)} style={field}>
                  <option value="">{t("Pick a medicine")}</option>
                  {packs.map((p) => (
                    <option key={p.pack_id} value={String(p.pack_id)}>
                      {p.name} · {t("Pack of {n}", { n: p.pack_units })}
                    </option>
                  ))}
                </select>
              <label htmlFor="nobill-units" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068", marginBottom: -6 }}>
                {t("Units")}
              </label>
              <input id="nobill-units" inputMode="numeric" value={units} onChange={(e) => setUnits(typedNumber(e.target.value))} style={field} />
              {noBillRefund !== null && (
                <div style={{ display: "flex", justifyContent: "space-between", fontSize: 14, color: "#6B7187" }}>
                  <span>{t("Refund in cash")}</span>
                  <span data-testid="nobill-refund" data-paisa={String(noBillRefund)} style={{ color: "#1E2235", fontWeight: 600 }}>
                    {rupees(noBillRefund)}
                  </span>
                </div>
              )}
              <label htmlFor="nobill-reason" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068", marginBottom: -6 }}>
                {t("Reason")}
              </label>
              <select id="nobill-reason" value={reason} onChange={(e) => setReason(e.target.value)} style={field}>
                  <option value="">{t("Pick a reason")}</option>
                  {REASONS.map((r) => (
                    <option key={r.value} value={r.value}>
                      {t(r.label)}
                    </option>
                  ))}
                </select>
              <label htmlFor="nobill-note" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068", marginBottom: -6 }}>
                {t("Note")}
              </label>
              <input id="nobill-note" value={note} maxLength={200} onChange={(e) => setNote(e.target.value)} style={field} />
              <button type="button" onClick={askNoBillApproval} disabled={busy} style={{ height: 44, border: 0, borderRadius: 12, background: "#1E2235", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
                {t("Ask for approval")}
              </button>
            </>
          )}
        </div>
      </aside>

      {approving && (
        <ApprovalDialog
          action="return_without_bill"
          cashiers={api.cashiers}
          requestApproval={api.requestApproval}
          onApproved={(id) => void returnWithoutBill(id)}
          onClose={() => setApproving(false)}
        >
          {noBillPack && noBillRefund !== null && (
            <div style={{ display: "flex", justifyContent: "space-between", gap: 10, padding: "10px 12px", borderRadius: 10, background: "#F8F8FC", fontSize: 14, fontWeight: 600 }}>
              <span>
                {noBillUnits} × {noBillPack.name}
              </span>
              <span>{rupees(noBillRefund)}</span>
            </div>
          )}
        </ApprovalDialog>
      )}
    </div>
  );
}
