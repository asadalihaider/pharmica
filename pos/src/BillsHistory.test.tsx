// Owner testing slice 12 (Q-165, Q-166, Q-168, Q-169): returns, exchanges, cancellations and voids
// on the Bills screen with a bill's history; refunds in Today's sales; figures on the Returns
// screen.
//
// - `Bill` gains `kind` ("sale", "return", "exchange", "cancel", "void") and
//   `against_receipt_number`. A row shows the bill's short number ("#000003", full number on
//   hover) and, for all but a sale, a tag: Return, Exchange, Cancelled, Voided. Totals are signed.
// - `BillDetail` gains `kind`, `against_receipt_number`, `returned_lines` and `history`
//   (`{kind, doc_id, receipt_number, occurred_at, units, amount_paisa}`). The selected bill shows
//   "Against #000001" (a button that selects that bill) and, under its lines, a History list: one
//   button per entry ("Return #000003") that selects it, and "N units returned at another
//   counter" for kind "elsewhere".
// - `TodaySales.refund_paisa`: the dialog shows a Refunds row.
// - `ReturnsScreen` props `bills` (the same list) and `businessDate`: tiles "Returns today",
//   "Refunded today" and "Exchanges today", then the day's returns, exchanges, cancellations and
//   voids, newest first; one opens its original bill on the screen.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { BillsScreen } from "./BillsScreen";
import { ReturnsScreen } from "./ReturnsScreen";
import { TodaySalesModal } from "./TodaySalesModal";

const today = "2026-12-15";

function row(n: number, kind: string, total: number, against: number | null = null) {
  return {
    doc_id: `d${n}`,
    receipt_number: `B1-W1-E1-00000${n}`,
    device_sequence: n,
    occurred_at: `${today}T1${n}:00:00+05:00`,
    business_date: today,
    total_paisa: total,
    synced: true,
    item_count: 1,
    methods: ["cash"],
    kind,
    against_receipt_number: against === null ? null : `B1-W1-E1-00000${against}`,
  };
}

// Newest first: a void of 5, a cancel of 7 (not listed), the exchange 3 against 2, the return 2 against 1.
const bills = [row(6, "void", -400, 5), row(5, "sale", 400), row(4, "cancel", -150, 7), row(3, "exchange", 300, 2), row(2, "return", -100, 1), row(1, "sale", 300)];

function detail(docId: string) {
  const n = Number(docId.slice(1));
  const b = bills.find((x) => x.doc_id === docId)!;
  const base = {
    doc_id: docId,
    receipt_number: b.receipt_number,
    occurred_at: b.occurred_at,
    business_date: today,
    lines: [{ name: "Panadol 500mg", quantity_base_units: 3, pack_units: 10, amount_paisa: 300, discount_paisa: 0 }],
    discount_paisa: 0,
    cash_rounding_paisa: 0,
    tenders: [{ method: "cash", amount_paisa: b.total_paisa }],
    total_paisa: b.total_paisa,
    kind: b.kind,
    against_receipt_number: b.against_receipt_number,
    returned_lines: [] as { name: string; quantity_base_units: number; pack_units: number; amount_paisa: number; discount_paisa: number }[],
    history: [] as { kind: string; doc_id: string | null; receipt_number: string | null; occurred_at: string | null; units: number; amount_paisa: number }[],
  };
  if (n === 1)
    base.history = [
      { kind: "return", doc_id: "d2", receipt_number: "B1-W1-E1-000002", occurred_at: `${today}T12:00:00+05:00`, units: 1, amount_paisa: -100 },
      { kind: "elsewhere", doc_id: null, receipt_number: null, occurred_at: null, units: 2, amount_paisa: 0 },
    ];
  if (n === 2) {
    base.lines = [];
    base.returned_lines = [{ name: "Panadol 500mg", quantity_base_units: 1, pack_units: 1, amount_paisa: -100, discount_paisa: 0 }];
  }
  return Promise.resolve(base);
}

function api() {
  return { bills: vi.fn(async () => bills), detail: vi.fn(detail), reprint: vi.fn(async () => undefined) };
}

const aside = () => screen.getByRole("complementary", { name: /selected bill/i });

afterEach(cleanup);

describe("Bill history", () => {
  it("test_RET_1_bills_screen_marks_returns_and_shows_history", async () => {
    render(<BillsScreen api={api() as never} businessDate={today} />);
    await act(async () => {});

    // Rows: short numbers, kind tags, signed totals.
    const rowOf = (receipt: string) => screen.getAllByRole("button", { name: new RegExp(receipt) }).find((b) => b.hasAttribute("aria-pressed"))!;
    const ret = rowOf("B1-W1-E1-000002");
    expect(ret.textContent).toMatch(/#000002/);
    expect(within(ret).getByText(/^return$/i)).toBeTruthy();
    expect(ret.textContent).toMatch(/-Rs 1\.00/);
    expect(within(rowOf("B1-W1-E1-000003")).getByText(/^exchange$/i)).toBeTruthy();
    expect(within(rowOf("B1-W1-E1-000004")).getByText(/^cancelled$/i)).toBeTruthy();
    expect(within(rowOf("B1-W1-E1-000006")).getByText(/^voided$/i)).toBeTruthy();
    expect(within(rowOf("B1-W1-E1-000001")).queryByText(/^(return|exchange|cancelled|voided)$/i)).toBeNull();

    // Bill 1's history: its return, then units taken back at another counter.
    fireEvent.click(rowOf("B1-W1-E1-000001"));
    await act(async () => {});
    const history = within(aside()).getByRole("list", { name: /history/i });
    expect(within(history).getByText(/2 units returned at another counter/i)).toBeTruthy();
    fireEvent.click(within(history).getByRole("button", { name: /return #000002/i }));
    await act(async () => {});

    // The return: against bill 1, its returned line, and a way back.
    expect(within(aside()).getByText(/^return$/i)).toBeTruthy();
    expect(within(aside()).getByText(/returned/i)).toBeTruthy();
    fireEvent.click(within(aside()).getByRole("button", { name: /against #000001/i }));
    await act(async () => {});
    expect(rowOf("B1-W1-E1-000001").getAttribute("aria-pressed")).toBe("true");
  });

  it("test_RET_1_today_sales_shows_refunds", async () => {
    const load = vi.fn(async () => ({ business_date: today, bill_count: 3, total_paisa: 1_000, refund_paisa: 650, tenders: [{ method: "cash", amount_paisa: 1_000 }] }));
    render(<TodaySalesModal load={load} onClose={() => undefined} />);
    await act(async () => {});
    const refunds = screen.getByTestId("today-refunds");
    expect(refunds.textContent).toMatch(/refunds/i);
    expect(refunds.textContent).toMatch(/− Rs 6\.50/);
  });

  it("test_RET_1_returns_screen_today_figures", async () => {
    const findBill = vi.fn(async () => null);
    const returnsApi = {
      findBill,
      offlineRefundLeft: vi.fn(async () => null),
      recordReturn: vi.fn(),
      recordReturnWithoutBill: vi.fn(),
      catalog: vi.fn(async () => []),
      cashiers: vi.fn(async () => []),
      requestApproval: vi.fn(),
      bills: vi.fn(async () => bills),
    };
    render(<ReturnsScreen api={returnsApi as never} businessDate={today} />);
    await act(async () => {});
    expect(screen.getByTestId("returns-today").textContent).toMatch(/1/);
    // Refunds: return 1.00 + cancel 1.50 + void 4.00.
    expect(screen.getByTestId("refunded-today").textContent).toMatch(/Rs 6\.50/);
    expect(screen.getByTestId("exchanges-today").textContent).toMatch(/1/);

    const list = screen.getByRole("list", { name: /today's returns/i });
    const items = within(list).getAllByRole("button");
    expect(items.map((b) => /#00000(\d)/.exec(b.textContent ?? "")?.[1])).toEqual(["6", "4", "3", "2"]);
    // One opens its original bill.
    fireEvent.click(items[3]);
    await act(async () => {});
    expect(findBill).toHaveBeenCalledWith("B1-W1-E1-000001");
  });
});
