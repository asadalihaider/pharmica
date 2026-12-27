// The shift panel on the sale screen (slice 6; SYN-6, ACC-4; Q-063, Q-064). Opens a shift with
// its float, records pay-outs and closes the shift with the counted cash. The shell computes the
// closing from its own documents; the panel shows the expected cash and variance only after the
// shell has saved the closing. Money is integer paisa.
//
// Slice 7 (SYN-8, Q-081): opening first checks the PC clock; when it looks wrong the cashier
// confirms today's date, which becomes the shift's business date.
//
// Slice 9 (Q-137, Q-144): laid out as docs/design/pos/Shift.dc.html: stat cards, the "Close the
// shift" card, after closing the takings by payment and the cash in the drawer with the
// variance, and "Pay out from the till" on the right. Cash counted, the opening float and
// pay-outs are typed in whole rupees with an "Rs" prefix and sent as paisa, rupees x 100 (Q-145).
// Closing shows a "Shift closed" toast and the summary on screen; the shell prints the summary
// on the receipt printer, and when that fails (`printed` false) the toast says so and the closing
// stands (Q-146).
import { type CSSProperties, useEffect, useRef, useState } from "react";
import { plainError } from "./errors";
import { ERROR_TOAST_MS, useFieldFault } from "./fieldError";
import { timeLabel } from "./format";
import { useT } from "./i18n";
import { typedNumber, wholeNumber } from "./numbers";
import { rupees } from "./SaleScreen";
import type { TodaySales } from "./TodaySalesModal";

export type Shift = { shift_id: string; opened_at: string; opening_float_paisa: number; business_date?: string };

export type ShiftClosing = {
  doc_id: string;
  shift_id: string;
  opening_float_paisa: number;
  expected_cash_paisa: number;
  counted_cash_paisa: number;
  variance_paisa: number;
  tender_totals: { method: string; amount_paisa: number }[];
  sale_count: number;
  payout_total_paisa: number;
  refund_total_paisa: number;
  /** Khata payments taken in the shift (SYN-6, Q-158; shift_close v3): how many, and by method. */
  khata_payment_count?: number;
  khata_payment_totals?: { method: string; amount_paisa: number }[];
  /** Returns and exchanges, voids, cancellations, and what refunds took off khata (shift_close v4, Q-162). */
  return_count?: number;
  void_count?: number;
  cancel_count?: number;
  khata_refund_total_paisa?: number;
  /** False when the shift summary did not print; the closing stands (Q-146). */
  printed?: boolean;
};

/** The open shift so far, from the counter's own documents (the shell's shift_summary, Q-137). */
export type ShiftSummary = {
  opening_float_paisa: number;
  sale_count: number;
  tender_totals: { method: string; amount_paisa: number }[];
  payout_total_paisa: number;
  expected_cash_paisa: number;
};

export type PayoutDraft = { amount_paisa: number; reason: string; note?: string; cashier_user_id?: number };

export type CloseDraft = { counted_cash_paisa: number; cashier_user_id?: number };

export type ClockCheck = { looks_wrong: boolean; device_time: string; device_date: string };

export type ShiftApi = {
  currentShift(): Promise<Shift | null>;
  /** The shell's check_clock (SYN-8); without it the shift opens at once. */
  checkClock?(): Promise<ClockCheck>;
  /** Without a date the shell's open_shift; with one (YYYY-MM-DD) open_shift_confirmed. */
  openShift(opening_float_paisa: number, confirmed_date?: string): Promise<Shift>;
  recordPayout(payout: PayoutDraft): Promise<unknown>;
  closeShift(close: CloseDraft): Promise<ShiftClosing>;
  /** The right side of the screen (Q-137): the open shift's figures, and today's sales by method. */
  summary?(): Promise<ShiftSummary | null>;
  todaySales?(): Promise<TodaySales>;
};

const TAKINGS: { method: string; label: string }[] = [
  { method: "cash", label: "Cash" },
  { method: "card", label: "Card" },
  { method: "jazzcash", label: "JazzCash" },
  { method: "easypaisa", label: "Easypaisa" },
  { method: "raast", label: "Raast" },
  { method: "udhaar", label: "Udhaar (on khata)" },
];

const PAYOUT_REASONS = [
  { value: "supplier", label: "Supplier" },
  { value: "expense", label: "Expense" },
  { value: "owner_drawing", label: "Owner drawing" },
  { value: "other", label: "Other" },
];

/** Whole rupees typed by the cashier, as paisa (rupees x 100), or null (Q-145). */
function rupeesTyped(text: string, allowZero: boolean): number | null {
  const n = wholeNumber(text);
  return n === null || (n === 0 && !allowZero) ? null : n * 100;
}

/** How long the "Shift closed" toast stays. */
const TOAST_MS = 4_000;

const card: CSSProperties = {
  background: "#FFFFFF",
  border: "1px solid #ECEEF4",
  borderRadius: 16,
  boxShadow: "0 1px 2px rgba(30,34,53,.04)",
};

type Field = "float" | "date" | "payout" | "counted";

// Labels in TAKINGS and PAYOUT_REASONS are English keys of the i18n table.
function StatCard({ label, value, bg, stroke, icon }: { label: string; value: string; bg: string; stroke: string; icon: string }) {
  return (
    <div style={{ ...card, padding: 18, display: "flex", alignItems: "center", gap: 14 }}>
      <span style={{ width: 48, height: 48, flex: "none", borderRadius: 14, background: bg, display: "flex", alignItems: "center", justifyContent: "center" }}>
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke={stroke} strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
          <path d={icon} />
        </svg>
      </span>
      <div style={{ display: "flex", flexDirection: "column", gap: 2 }}>
        <span style={{ fontSize: 13, color: "#6B7187" }}>{label}</span>
        <span style={{ fontSize: 22, fontWeight: 600 }}>{value}</span>
      </div>
    </div>
  );
}

function Row({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div style={{ display: "flex", justifyContent: "space-between", fontSize: 14 }}>
      <span style={{ color: "#6B7187" }}>{label}</span>
      <span style={strong ? { fontWeight: 500 } : undefined}>{value}</span>
    </div>
  );
}

export function ShiftPanel({ api, cashierUserId }: { api: ShiftApi; cashierUserId?: number }) {
  const t = useT();
  const [shift, setShift] = useState<Shift | null>(null);
  const [float, setFloat] = useState("");
  const [payoutAmount, setPayoutAmount] = useState("");
  const [reason, setReason] = useState("expense");
  const [note, setNote] = useState("");
  const [counted, setCounted] = useState("");
  const [closing, setClosing] = useState<ShiftClosing | null>(null);
  const [wrongClock, setWrongClock] = useState<{ check: ClockCheck; float: number } | null>(null);
  const [confirmedDate, setConfirmedDate] = useState("");
  const [busy, setBusy] = useState(false);
  const [status, setStatus] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [summary, setSummary] = useState<ShiftSummary | null>(null);
  const [toast, setToast] = useState<{ warn: boolean; text: string } | null>(null);
  const fields = useFieldFault<Field>();
  // A pay-out of more than the drawer should hold, waiting for the cashier to confirm (Q-267).
  const [overDrawer, setOverDrawer] = useState<{ draft: PayoutDraft; expected: number } | null>(null);

  useEffect(() => {
    if (toast === null) return;
    const timer = setTimeout(() => setToast(null), TOAST_MS);
    return () => clearTimeout(timer);
  }, [toast]);

  // An error hides by itself (LOC-2).
  useEffect(() => {
    if (error === null) return;
    const timer = setTimeout(() => setError(null), ERROR_TOAST_MS);
    return () => clearTimeout(timer);
  }, [error]);

  /** A refusal because of one field: the field is marked and the message shown (LOC-2). */
  function refuse(field: Field, text: string) {
    setError(text);
    fields.refuse(field, text);
  }

  /** Editing the field at fault clears its mark and the message (LOC-2). */
  function edited(field: Field) {
    if (fields.fault === field) {
      fields.clear(field);
      setError(null);
    }
  }

  // The pay-outs so far are read again whenever the shift changes or a pay-out is saved.
  useEffect(() => {
    let live = true;
    api.summary?.().then(
      (s) => live && setSummary(s),
      () => live && setSummary(null),
    );
    return () => {
      live = false;
    };
  }, [api, shift, closing, status]);

  useEffect(() => {
    let live = true;
    api
      .currentShift()
      .then((s) => live && setShift(s))
      .catch((e: unknown) => live && setError(plainError(e, t)));
    return () => {
      live = false;
    };
  }, [api]);

  async function run(action: () => Promise<void>) {
    if (busy) return;
    setBusy(true);
    setError(null);
    setStatus(null);
    try {
      await action();
    } catch (e) {
      setError(plainError(e, t));
    } finally {
      setBusy(false);
    }
  }

  function open() {
    const amount = rupeesTyped(float === "" ? "0" : float, true);
    if (amount === null) {
      refuse("float", t("Enter the opening float in whole rupees."));
      return;
    }
    void run(async () => {
      const check = api.checkClock ? await api.checkClock() : null;
      if (check?.looks_wrong) {
        // Nothing opens until the cashier confirms today's date.
        setWrongClock({ check, float: amount });
        setConfirmedDate("");
        return;
      }
      setShift(await api.openShift(amount));
      setClosing(null);
    });
  }

  function confirmDate() {
    if (wrongClock === null) return;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(confirmedDate)) {
      refuse("date", t("Enter today's date."));
      return;
    }
    const { float: amount } = wrongClock;
    void run(async () => {
      setShift(await api.openShift(amount, confirmedDate));
      setWrongClock(null);
      setClosing(null);
    });
  }

  function payout() {
    const amount = rupeesTyped(payoutAmount, false);
    if (amount === null) {
      refuse("payout", t("Enter the pay-out amount in whole rupees."));
      return;
    }
    const draft: PayoutDraft = { amount_paisa: amount, reason };
    if (note.trim() !== "") draft.note = note.trim();
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    void run(async () => {
      const expected = shift ? ((await api.summary?.())?.expected_cash_paisa ?? null) : null;
      if (expected !== null && amount > expected) {
        setOverDrawer({ draft, expected });
        return;
      }
      await savePayout(draft);
    });
  }

  async function savePayout(draft: PayoutDraft) {
    setOverDrawer(null);
    await api.recordPayout(draft);
    setPayoutAmount("");
    setNote("");
    setStatus(t("Pay-out of {amount} saved.", { amount: rupees(BigInt(draft.amount_paisa)) }));
    setShift(await api.currentShift());
  }

  function close() {
    const amount = rupeesTyped(counted, true);
    if (amount === null) {
      refuse("counted", t("Enter the cash counted in whole rupees."));
      return;
    }
    const draft: CloseDraft = { counted_cash_paisa: amount };
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    void run(async () => {
      const done = await api.closeShift(draft);
      setClosing(done);
      setCounted("");
      setShift(null);
      setToast(
        done.printed === false
          ? { warn: true, text: t("Shift closed. The summary did not print.") }
          : { warn: false, text: t("Shift closed") },
      );
    });
  }

  /** "Open the next shift": back to the opening form. */
  function next() {
    setClosing(null);
    setFloat("");
    setError(null);
    setStatus(null);
  }

  const payouts = shift ? (summary?.payout_total_paisa ?? 0) : (closing?.payout_total_paisa ?? 0);
  const openingFloat = shift ? shift.opening_float_paisa : closing?.opening_float_paisa;

  const cashSales = closing ? (closing.tender_totals.find((t) => t.method === "cash")?.amount_paisa ?? 0) : 0;
  const khataTotal = (closing?.khata_payment_totals ?? []).reduce((sum, x) => sum + x.amount_paisa, 0);
  const cashKhata = closing?.khata_payment_totals?.find((x) => x.method === "cash")?.amount_paisa ?? 0;
  const variance = closing?.variance_paisa ?? 0;
  const varLabel = t(variance === 0 ? "Balanced" : variance < 0 ? "Short" : "Over");
  const varBg = variance === 0 ? "#E6F8F0" : variance < 0 ? "#FFF0F3" : "#FFF3E6";
  const varColor = variance === 0 ? "#0E8A5F" : variance < 0 ? "#D6334F" : "#B4580C";

  return (
    <div style={{ flex: 1, minHeight: 0, display: "flex", gap: 20, padding: "20px 24px" }}>
      <section style={{ position: "relative", flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 16 }}>
        {toast && (
          <div role="status" style={{ position: "absolute", top: -10, left: "50%", transform: "translateX(-50%)", zIndex: 5, padding: "10px 16px", borderRadius: 12, border: `1px solid ${toast.warn ? "#FFD9B0" : "#CFEFE0"}`, background: toast.warn ? "#FFF6EA" : "#E6F8F0", color: toast.warn ? "#B4580C" : "#0E8A5F", fontSize: 13, fontWeight: 500, boxShadow: "0 10px 24px rgba(30,34,53,.12)" }}>
            {toast.text}
          </div>
        )}
        <div style={{ display: "grid", gridTemplateColumns: "repeat(3, minmax(0, 1fr))", gap: 14 }}>
          <StatCard label={t("Shift opened")} value={shift ? timeLabel(shift.opened_at, t) : closing ? t("Closed") : t("Not open")} bg="#F1EDFF" stroke="#6D4AFF" icon="M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18M12 7v5l3 2" />
          <StatCard label={t("Opening float")} value={openingFloat === undefined ? "—" : rupees(BigInt(openingFloat))} bg="#E3F8FC" stroke="#0B8DA6" icon="M5 6h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2zM16 12h2M3 10h18" />
          <StatCard label={t("Pay-outs")} value={rupees(BigInt(payouts))} bg="#FFF0F5" stroke="#D0407A" icon="M12 3v12M7 10l5 5 5-5M4 21h16" />
        </div>

        {shift && (
          <div style={{ ...card, flex: 1, boxShadow: undefined, padding: 26, display: "flex", flexDirection: "column", gap: 14 }}>
            <span style={{ fontSize: 22, fontWeight: 600 }}>{t("Close the shift")}</span>
            <p style={{ margin: 0, maxWidth: 560, fontSize: 15, lineHeight: 1.55, color: "#4A5068" }}>
              {t("Count the cash in the drawer, notes and coins together, and enter the total. The counter knows every bill it made, so the closing is final even before it syncs.")}
            </p>
            <label htmlFor="counted" style={{ marginTop: 6, fontSize: 14, fontWeight: 500 }}>
              {t("Cash counted")}
            </label>
            {/* The button sits beside the input, not at the bottom of the card (Q-156). */}
            <div style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
              <div style={{ width: 380, height: 52, boxSizing: "border-box", display: "flex", alignItems: "center", gap: 8, padding: "0 14px", border: "1px solid #E3E6EF", borderRadius: 10, background: "#FFFFFF" }}>
                <span style={{ fontSize: 20, fontWeight: 600, color: "#6B7187" }}>Rs</span>
                <input
                  {...fields.marks("counted")}
                  id="counted"
                  inputMode="numeric"
                  value={counted}
                  onChange={(e) => {
                    setCounted(typedNumber(e.target.value));
                    edited("counted");
                  }} style={{ width: "100%", border: 0, background: "transparent", fontSize: 24, fontWeight: 600 }} />
              </div>
              <button
                type="button"
                onClick={close}
                disabled={busy}
                style={{ height: 52, padding: "0 20px", borderRadius: 8, border: 0, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}
              >
                {t("Close shift and print summary")}
              </button>
            </div>
            {fields.message("counted")}
          </div>
        )}

        {!shift && closing && (
          <div style={{ ...card, boxShadow: undefined, flex: 1, minHeight: 0, display: "flex", overflow: "hidden" }}>
            <div style={{ flex: 1, display: "flex", flexDirection: "column", overflow: "auto" }}>
              <div style={{ padding: "14px 22px", background: "#F1EDFF", fontSize: 13, fontWeight: 500, color: "#4B3A99", display: "flex", justifyContent: "space-between" }}>
                <span>{t(closing.sale_count === 1 ? "Takings by payment · {n} bill" : "Takings by payment · {n} bills", { n: closing.sale_count })}</span>
                <span>{t("Amount")}</span>
              </div>
              {TAKINGS.map((row) => (
                <div key={row.method} style={{ display: "flex", justifyContent: "space-between", padding: "12px 22px", borderBottom: "1px solid #F0F1F6", fontSize: 15 }}>
                  <span>{t(row.label)}</span>
                  <span style={{ fontWeight: 500 }}>{rupees(BigInt(closing.tender_totals.find((x) => x.method === row.method)?.amount_paisa ?? 0))}</span>
                </div>
              ))}
              {/* Khata payments are not takings: they pay off udhaar (SYN-6, Q-158). */}
              <div data-testid="shift-khata" data-paisa={String(khataTotal)} style={{ display: "flex", justifyContent: "space-between", padding: "12px 22px", borderBottom: "1px solid #F0F1F6", fontSize: 15, background: "#F8F8FC" }}>
                <span>
                  {t("Khata payments")} <span style={{ color: "#6B7187" }}>· {closing.khata_payment_count ?? 0}</span>
                </span>
                <span style={{ fontWeight: 500 }}>{rupees(BigInt(khataTotal))}</span>
              </div>
              {/* Refunds (Q-162): the cash ones count in the drawer; these came off khata. */}
              {(closing.return_count ?? 0) + (closing.void_count ?? 0) + (closing.cancel_count ?? 0) > 0 && (
                <div data-testid="shift-refunds" style={{ display: "flex", justifyContent: "space-between", padding: "12px 22px", borderBottom: "1px solid #F0F1F6", fontSize: 15, background: "#FFF5F7" }}>
                  <span style={{ display: "flex", flexDirection: "column", gap: 2 }}>
                    <span>{t("Refunds off khata")}</span>
                    <span style={{ fontSize: 13, color: "#6B7187" }}>
                      {[
                        t((closing.return_count ?? 0) === 1 ? "{n} return" : "{n} returns", { n: closing.return_count ?? 0 }),
                        t((closing.void_count ?? 0) === 1 ? "{n} void" : "{n} voids", { n: closing.void_count ?? 0 }),
                        t("{n} cancelled", { n: closing.cancel_count ?? 0 }),
                      ].join(" · ")}
                    </span>
                  </span>
                  <span style={{ fontWeight: 500 }}>− {rupees(BigInt(closing.khata_refund_total_paisa ?? 0))}</span>
                </div>
              )}
            </div>
            <div style={{ width: 360, borderLeft: "1px solid #ECEEF4", padding: "20px 22px", display: "flex", flexDirection: "column", gap: 10 }}>
              <span style={{ fontSize: 17, fontWeight: 600 }}>{t("Cash in drawer")}</span>
              <Row label={t("Opening float")} value={rupees(BigInt(closing.opening_float_paisa))} />
              <Row label={t("Cash sales")} value={`+ ${rupees(BigInt(cashSales))}`} />
              {cashKhata !== 0 && <Row label={t("Cash khata payments")} value={`+ ${rupees(BigInt(cashKhata))}`} />}
              <Row label={t("Pay-outs")} value={`− ${rupees(BigInt(closing.payout_total_paisa))}`} />
              {closing.refund_total_paisa !== 0 && <Row label={t("Refunds")} value={`− ${rupees(BigInt(closing.refund_total_paisa))}`} />}
              <div style={{ display: "flex", justifyContent: "space-between", fontSize: 15, fontWeight: 600, paddingTop: 10, borderTop: "1px solid #ECEEF4" }}>
                <span>{t("Expected")}</span>
                <span data-testid="shift-expected" data-paisa={String(closing.expected_cash_paisa)}>
                  {rupees(BigInt(closing.expected_cash_paisa))}
                </span>
              </div>
              <div style={{ display: "flex", justifyContent: "space-between", fontSize: 15 }}>
                <span style={{ color: "#6B7187" }}>{t("Counted")}</span>
                <span style={{ fontWeight: 500 }}>{rupees(BigInt(closing.counted_cash_paisa))}</span>
              </div>
              <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", padding: "12px 14px", borderRadius: 12, background: varBg }}>
                <span style={{ fontSize: 14, fontWeight: 600, color: varColor }}>{varLabel}</span>
                <span style={{ fontSize: 22, fontWeight: 600, color: varColor }} data-testid="shift-variance" data-paisa={String(variance)}>
                  {rupees(BigInt(variance < 0 ? -variance : variance))}
                </span>
              </div>
              <div style={{ flex: 1 }} />
              <button type="button" onClick={next} style={{ height: 52, borderRadius: 14, border: 0, background: "#6D4AFF", color: "#FFFFFF", fontSize: 15, fontWeight: 600 }}>
                {t("Open the next shift")}
              </button>
            </div>
          </div>
        )}

        {!shift && !closing && (
          <div style={{ ...card, boxShadow: undefined, flex: 1, padding: 26, display: "flex", flexDirection: "column", gap: 14 }}>
            <span style={{ fontSize: 22, fontWeight: 600 }}>{t("Open a shift")}</span>
            <p style={{ margin: 0, maxWidth: 560, fontSize: 15, lineHeight: 1.55, color: "#4A5068" }}>{t("Count the cash you start the day with and enter it as the opening float.")}</p>
            <label htmlFor="float" style={{ marginTop: 6, fontSize: 14, fontWeight: 500 }}>
              {t("Opening float")}
            </label>
            <div style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
              <div style={{ width: 380, height: 52, boxSizing: "border-box", display: "flex", alignItems: "center", gap: 8, padding: "0 14px", border: "1px solid #E3E6EF", borderRadius: 10, background: "#FFFFFF" }}>
                <span style={{ fontSize: 20, fontWeight: 600, color: "#6B7187" }}>Rs</span>
                <input
                  {...fields.marks("float")}
                  id="float"
                  inputMode="numeric"
                  placeholder="0"
                  value={float}
                  onChange={(e) => {
                    setFloat(typedNumber(e.target.value));
                    edited("float");
                  }} style={{ width: "100%", border: 0, background: "transparent", fontSize: 24, fontWeight: 600 }} />
              </div>
              <button type="button" onClick={open} disabled={busy} style={{ height: 52, padding: "0 20px", borderRadius: 8, border: 0, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
                {t("Open shift")}
              </button>
            </div>
            {fields.message("float")}
            {wrongClock && (
              <div style={{ display: "flex", flexDirection: "column", gap: 10, padding: "12px 14px", borderRadius: 12, background: "#FFF3E6", color: "#9A4A0A", fontSize: 14 }}>
                <span>{t("The PC clock looks wrong: it shows {time}. Confirm today's date to open the shift.", { time: wrongClock.check.device_time })}</span>
                <label style={{ display: "flex", flexDirection: "column", gap: 6, fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
                  {t("Today's date")}
                  <input
                    {...fields.marks("date")}
                    type="date"
                    value={confirmedDate}
                    onChange={(e) => {
                      setConfirmedDate(e.target.value);
                      edited("date");
                    }} style={{ height: 44, width: 220, border: "1px solid #E3E6EF", borderRadius: 10, padding: "0 12px", fontSize: 15, background: "#FFFFFF" }} />
                  {fields.message("date")}
                </label>
                <button type="button" onClick={confirmDate} disabled={busy} style={{ alignSelf: "flex-start", height: 44, padding: "0 20px", borderRadius: 12, border: 0, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
                  {t("Confirm date")}
                </button>
              </div>
            )}
          </div>
        )}

        {busy && <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Saving…")}</span>}
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
      </section>

      <aside style={{ ...card, boxShadow: undefined, width: 360, flex: "none", boxSizing: "border-box", padding: 22, display: "flex", flexDirection: "column", gap: 12 }}>
        <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Pay out from the till")}</span>
        <p style={{ margin: 0, fontSize: 13, lineHeight: 1.5, color: "#6B7187" }}>{t("Cash taken out during the shift, so the closing still balances.")}</p>
        <label htmlFor="pamount" style={{ marginTop: 4, fontSize: 13, fontWeight: 500 }}>
          {t("Amount")}
        </label>
        <div style={{ height: 44, boxSizing: "border-box", display: "flex", alignItems: "center", gap: 8, padding: "0 12px", border: "1px solid #E3E6EF", borderRadius: 8, background: "#FFFFFF" }}>
          <span style={{ fontSize: 17, fontWeight: 600, color: "#6B7187" }}>Rs</span>
          <input
            {...fields.marks("payout")}
            id="pamount"
            inputMode="numeric"
            value={payoutAmount}
            onChange={(e) => {
              setPayoutAmount(typedNumber(e.target.value));
              setOverDrawer(null);
              edited("payout");
            }} style={{ width: "100%", minWidth: 0, border: 0, background: "transparent", fontSize: 20, fontWeight: 600 }} />
        </div>
        {fields.message("payout")}
        {/* A styled drop-down instead of a grid of buttons (Q-155, Q-156). */}
        <label htmlFor="preason" style={{ marginTop: 4, fontSize: 13, fontWeight: 500 }}>
          {t("Reason")}
        </label>
        <ReasonPicker value={reason} onChange={setReason} label={(v) => t(PAYOUT_REASONS.find((r) => r.value === v)?.label ?? v)} />
        <label htmlFor="pnote" style={{ marginTop: 4, fontSize: 13, fontWeight: 500 }}>
          {t("Note")}
        </label>
        <input id="pnote" placeholder={t("Tea and milk for the staff")} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} style={{ height: 44, boxSizing: "border-box", border: "1px solid #E3E6EF", borderRadius: 8, padding: "0 12px", fontSize: 14 }} />
        <div style={{ flex: 1 }} />
        {status && (
          <span role="status" style={{ fontSize: 13, color: "#0E8A5F" }}>
            {status}
          </span>
        )}
        {overDrawer && (
          <div role="alertdialog" aria-label={t("More than the drawer holds")} style={{ display: "flex", flexDirection: "column", gap: 10, padding: "12px 14px", borderRadius: 12, background: "#FFF3E6", color: "#9A4A0A", fontSize: 13 }}>
            <span>{t("The drawer should hold {amount}, less than this pay-out. Check the amount.", { amount: rupees(BigInt(overDrawer.expected)) })}</span>
            <div style={{ display: "flex", gap: 8 }}>
              <button type="button" onClick={() => setOverDrawer(null)} style={{ height: 36, padding: "0 14px", borderRadius: 8, border: "1px solid #E3E6EF", background: "#FFFFFF", color: "#1E2235", fontSize: 13, fontWeight: 500 }}>
                {t("Go back")}
              </button>
              <button type="button" disabled={busy} onClick={() => void run(() => savePayout(overDrawer.draft))} style={{ height: 36, padding: "0 14px", borderRadius: 8, border: 0, background: "#B4580C", color: "#FFFFFF", fontSize: 13, fontWeight: 600 }}>
                {t("Record anyway")}
              </button>
            </div>
          </div>
        )}
        <button type="button" onClick={payout} disabled={busy || overDrawer !== null} style={{ alignSelf: "flex-start", height: 40, padding: "0 18px", borderRadius: 8, border: "1px solid #6D4AFF", background: "#FFFFFF", color: "#6D4AFF", fontSize: 14, fontWeight: 600 }}>
          {t("Record pay-out")}
        </button>
      </aside>
    </div>
  );
}

/** The pay-out reason as a drop-down drawn like the other inputs, not the native one (Q-156). */
function ReasonPicker({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: (v: string) => string }) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!open) return;
    const away = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
    };
    const esc = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false);
    };
    document.addEventListener("mousedown", away);
    document.addEventListener("keydown", esc);
    return () => {
      document.removeEventListener("mousedown", away);
      document.removeEventListener("keydown", esc);
    };
  }, [open]);
  return (
    <div ref={ref} style={{ position: "relative" }}>
      <button
        id="preason"
        type="button"
        aria-haspopup="listbox"
        aria-expanded={open}
        onClick={() => setOpen((o) => !o)}
        style={{ width: "100%", height: 44, boxSizing: "border-box", display: "flex", alignItems: "center", justifyContent: "space-between", gap: 8, border: `1px solid ${open ? "#6D4AFF" : "#E3E6EF"}`, borderRadius: 8, padding: "0 12px", fontSize: 14, background: "#FFFFFF", color: "#1E2235", textAlign: "start" }}
      >
        <span>{label(value)}</span>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#6B7187" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" style={{ transform: open ? "rotate(180deg)" : undefined }}>
          <path d="M6 9l6 6 6-6" />
        </svg>
      </button>
      {open && (
        <div role="listbox" aria-labelledby="preason" style={{ position: "absolute", insetInline: 0, top: 48, zIndex: 20, padding: 4, background: "#FFFFFF", border: "1px solid #E3E6EF", borderRadius: 8, boxShadow: "0 8px 24px rgba(30,34,53,.12)" }}>
          {PAYOUT_REASONS.map((r) => {
            const sel = r.value === value;
            return (
              <div
                key={r.value}
                role="option"
                aria-selected={sel}
                tabIndex={0}
                onClick={() => {
                  onChange(r.value);
                  setOpen(false);
                }}
                onKeyDown={(e) => {
                  if (e.key === "Enter" || e.key === " ") {
                    e.preventDefault();
                    onChange(r.value);
                    setOpen(false);
                  }
                }}
                style={{ padding: "9px 10px", borderRadius: 6, fontSize: 14, cursor: "pointer", background: sel ? "#F1EDFF" : "transparent", color: sel ? "#5536E0" : "#1E2235", fontWeight: sel ? 600 : 400 }}
              >
                {label(r.value)}
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
