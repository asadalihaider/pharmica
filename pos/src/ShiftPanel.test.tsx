// SYN-6 (slice 6): the shift panel on the sale screen closes the shift with the counted cash and
// shows the expected cash and the variance the shell computed (shift_close.schema.json; Q-064).
//
// The panel under test: `ShiftPanel` from `./ShiftPanel`, with an `api` prop (the Tauri commands
// in the app, a test double here):
//   currentShift(): Promise<Shift | null>
//   openShift(opening_float_paisa: number): Promise<Shift>
//   recordPayout(payout: { amount_paisa: number; reason: string; note?: string }): Promise<unknown>
//   closeShift(close: { counted_cash_paisa: number; cashier_user_id?: number }): Promise<ShiftClosing>
//     resolves only after the shell has saved the closing document.
// Shift: { shift_id, opened_at, opening_float_paisa }.
// ShiftClosing: { doc_id, shift_id, opening_float_paisa, expected_cash_paisa, counted_cash_paisa,
//   variance_paisa, tender_totals: { method, amount_paisa }[], sale_count, payout_total_paisa,
//   refund_total_paisa }, all money integer paisa.
// UI: a "Cash counted" field in whole rupees (Shift.dc.html; arbiter under Q-144, Q-145), passed
// to the shell as paisa (rupees x 100), and a "Close shift" button; once closed, elements
// with data-testid="shift-expected" and data-testid="shift-variance" whose data-paisa attributes
// are the expected cash and the variance in paisa.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ShiftPanel } from "./ShiftPanel";

type ShiftClosing = {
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
  printed?: boolean;
};

const openShift = { shift_id: "0193b1f0-0000-7000-8000-000000000001", opened_at: "2026-12-10T08:00:00+05:00", opening_float_paisa: 10000 };

afterEach(cleanup);

describe("ShiftPanel", () => {
  it("SYN_6 shift panel closes with counted cash and shows variance", async () => {
    let resolveClose!: (closing: ShiftClosing) => void;
    const api = {
      currentShift: vi.fn(async () => openShift),
      openShift: vi.fn(async (_float: number) => openShift),
      recordPayout: vi.fn(async (_payout: unknown) => ({})),
      closeShift: vi.fn(
        (_close: { counted_cash_paisa: number }) =>
          new Promise<ShiftClosing>((resolve) => {
            resolveClose = resolve;
          }),
      ),
    };
    render(<ShiftPanel api={api} />);
    await act(async () => {});

    fireEvent.change(await screen.findByLabelText(/cash counted/i), { target: { value: "103" } });
    fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
    await act(async () => {});

    expect(api.closeShift).toHaveBeenCalledTimes(1);
    const close = api.closeShift.mock.calls[0][0];
    expect(close).toEqual(expect.objectContaining({ counted_cash_paisa: 10300 }));
    expect(Number.isInteger(close.counted_cash_paisa)).toBe(true);

    // Until the shell has saved the closing, no result is shown.
    expect(screen.queryByTestId("shift-variance")).toBeNull();

    await act(async () =>
      resolveClose({
        doc_id: "0193b2a4-6c1e-7d2a-9f10-3b4c5d6e7f80",
        shift_id: openShift.shift_id,
        opening_float_paisa: 10000,
        expected_cash_paisa: 10350,
        counted_cash_paisa: 10300,
        variance_paisa: -50,
        tender_totals: [{ method: "cash", amount_paisa: 500 }],
        sale_count: 1,
        payout_total_paisa: 150,
        refund_total_paisa: 0,
      }),
    );

    expect((await screen.findByTestId("shift-expected")).getAttribute("data-paisa")).toBe("10350");
    expect(screen.getByTestId("shift-variance").getAttribute("data-paisa")).toBe("-50");
  });

  // Q-146 (owner, 2026-12-14): the shell prints the shift summary when the shift closes;
  // ShiftClosing gains `printed` (false when the printer failed). A print failure does not undo
  // the closing: the result shows as usual, with a toast (role="status" or role="alert") that
  // says the summary did not print.
  it("test_SYN_6_shift_summary_print_failure_shows_toast", async () => {
    const api = {
      currentShift: vi.fn(async () => openShift),
      openShift: vi.fn(async (_float: number) => openShift),
      recordPayout: vi.fn(async (_payout: unknown) => ({})),
      closeShift: vi.fn(
        async (_close: { counted_cash_paisa: number }): Promise<ShiftClosing> => ({
          doc_id: "0193b2a4-6c1e-7d2a-9f10-3b4c5d6e7f81",
          shift_id: openShift.shift_id,
          opening_float_paisa: 10000,
          expected_cash_paisa: 10350,
          counted_cash_paisa: 10300,
          variance_paisa: -50,
          tender_totals: [{ method: "cash", amount_paisa: 500 }],
          sale_count: 1,
          payout_total_paisa: 150,
          refund_total_paisa: 0,
          printed: false,
        }),
      ),
    };
    render(<ShiftPanel api={api} />);
    await act(async () => {});
    fireEvent.change(await screen.findByLabelText(/cash counted/i), { target: { value: "103" } });
    fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
    await act(async () => {});

    // The closing stands.
    expect((await screen.findByTestId("shift-variance")).getAttribute("data-paisa")).toBe("-50");
    // And a toast says the summary did not print.
    const toasts = [...screen.queryAllByRole("status"), ...screen.queryAllByRole("alert")];
    expect(toasts.some((t) => /print/i.test(t.textContent ?? ""))).toBe(true);
  });
});
