// The shift panel on the sale screen (slice 6; SYN-6, ACC-4; Q-063, Q-064). Opens a shift with
// its float, records pay-outs and closes the shift with the counted cash. The shell computes the
// closing from its own documents; the panel shows the expected cash and variance only after the
// shell has saved the closing. Money is integer paisa.
//
// Slice 7 (SYN-8, Q-081): opening first checks the PC clock; when it looks wrong the cashier
// confirms today's date, which becomes the shift's business date.
import { useEffect, useState } from "react";
import { rupees } from "./SaleScreen";

export type Shift = { shift_id: string; opened_at: string; opening_float_paisa: number };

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
};

const PAYOUT_REASONS = [
  { value: "supplier", label: "Supplier" },
  { value: "expense", label: "Expense" },
  { value: "owner_drawing", label: "Owner drawing" },
  { value: "other", label: "Other" },
];

/** A whole, non-negative amount of paisa typed by the cashier, or null. */
function paisa(text: string, allowZero: boolean): number | null {
  const t = text.trim();
  if (!/^(0|[1-9][0-9]{0,12})$/.test(t)) return null;
  const n = Number(t);
  return n === 0 && !allowZero ? null : n;
}

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

export function ShiftPanel({ api, cashierUserId }: { api: ShiftApi; cashierUserId?: number }) {
  const [shift, setShift] = useState<Shift | null>(null);
  const [float, setFloat] = useState("0");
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

  useEffect(() => {
    let live = true;
    api
      .currentShift()
      .then((s) => live && setShift(s))
      .catch((e: unknown) => live && setError(message(e)));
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
      setError(message(e));
    } finally {
      setBusy(false);
    }
  }

  function open() {
    const amount = paisa(float, true);
    if (amount === null) {
      setError("Enter the opening float in whole paisa.");
      return;
    }
    void run(async () => {
      setClosing(null);
      const check = api.checkClock ? await api.checkClock() : null;
      if (check?.looks_wrong) {
        // Nothing opens until the cashier confirms today's date.
        setWrongClock({ check, float: amount });
        setConfirmedDate("");
        return;
      }
      setShift(await api.openShift(amount));
    });
  }

  function confirmDate() {
    if (wrongClock === null) return;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(confirmedDate)) {
      setError("Enter today's date.");
      return;
    }
    const { float: amount } = wrongClock;
    void run(async () => {
      setShift(await api.openShift(amount, confirmedDate));
      setWrongClock(null);
    });
  }

  function payout() {
    const amount = paisa(payoutAmount, false);
    if (amount === null) {
      setError("Enter the pay-out amount in whole paisa.");
      return;
    }
    const draft: PayoutDraft = { amount_paisa: amount, reason };
    if (note.trim() !== "") draft.note = note.trim();
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    void run(async () => {
      await api.recordPayout(draft);
      setPayoutAmount("");
      setNote("");
      setStatus("Pay-out saved.");
      setShift(await api.currentShift());
    });
  }

  function close() {
    const amount = paisa(counted, true);
    if (amount === null) {
      setError("Enter the counted cash in whole paisa.");
      return;
    }
    const draft: CloseDraft = { counted_cash_paisa: amount };
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    void run(async () => {
      const done = await api.closeShift(draft);
      setClosing(done);
      setCounted("");
      setShift(null);
    });
  }

  return (
    <section className="page">
      <h2>Shift</h2>
      {shift ? (
        <p className="note">
          Open since {shift.opened_at}, float {rupees(BigInt(shift.opening_float_paisa))}
        </p>
      ) : (
        <div className="card-box">
          <label>
            Opening float (paisa)
            <input inputMode="numeric" value={float} onChange={(e) => setFloat(e.target.value)} />
          </label>
          <button type="button" className="primary" onClick={open} disabled={busy}>
            Open shift
          </button>
          {wrongClock && (
            <div>
              <p>
                The PC clock looks wrong: it shows {wrongClock.check.device_time}. Confirm today's date to open the
                shift.
              </p>
              <label>
                Today's date
                <input type="date" value={confirmedDate} onChange={(e) => setConfirmedDate(e.target.value)} />
              </label>
              <button type="button" className="primary" onClick={confirmDate} disabled={busy}>
                Confirm date
              </button>
            </div>
          )}
        </div>
      )}
      <div className="card-box">
        <label>
          Pay-out amount (paisa)
          <input inputMode="numeric" value={payoutAmount} onChange={(e) => setPayoutAmount(e.target.value)} />
        </label>
        <label>
          Pay-out reason
          <select value={reason} onChange={(e) => setReason(e.target.value)}>
            {PAYOUT_REASONS.map((r) => (
              <option key={r.value} value={r.value}>
                {r.label}
              </option>
            ))}
          </select>
        </label>
        <label>
          Note
          <input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
        </label>
        <button type="button" className="primary" onClick={payout} disabled={busy}>
          Record pay-out
        </button>
      </div>
      <div className="card-box">
        <label>
          Counted cash (paisa)
          <input inputMode="numeric" value={counted} onChange={(e) => setCounted(e.target.value)} />
        </label>
        <button type="button" className="primary" onClick={close} disabled={busy}>
          Close shift
        </button>
      </div>
      {busy && <p>Saving…</p>}
      {closing && (
        <dl className="card-box">
          <dt>Sales</dt>
          <dd>{closing.sale_count}</dd>
          {closing.tender_totals.map((t) => (
            <div key={t.method}>
              <dt>{t.method}</dt>
              <dd>{rupees(BigInt(t.amount_paisa))}</dd>
            </div>
          ))}
          <dt>Pay-outs</dt>
          <dd>{rupees(BigInt(closing.payout_total_paisa))}</dd>
          <dt>Expected cash</dt>
          <dd data-testid="shift-expected" data-paisa={String(closing.expected_cash_paisa)}>
            {rupees(BigInt(closing.expected_cash_paisa))}
          </dd>
          <dt>Counted cash</dt>
          <dd>{rupees(BigInt(closing.counted_cash_paisa))}</dd>
          <dt>Variance</dt>
          <dd data-testid="shift-variance" data-paisa={String(closing.variance_paisa)}>
            {rupees(BigInt(closing.variance_paisa))}
          </dd>
        </dl>
      )}
      {status && <p role="status">{status}</p>}
      {error && (
        <p role="alert" className="err">
          {error}
        </p>
      )}
    </section>
  );
}
