// Slice 12: returns, exchanges, cancellations and voids on the counter (RET-1, RET-2, RET-3, PRM-2,
// SYN-6; Q-162; docs/design/pos/Returns.dc.html).
//
// Screens under test:
// - `ReturnsScreen` from `./ReturnsScreen`, with props
//     api: {
//       findBill(receipt): Promise<FoundBill | null>            the shell's find_bill
//       offlineRefundLeft(): Promise<number | null>             null online (no cap)
//       recordReturn({ receipt_number, lines: [{ original_line_id, quantity_base_units }] })
//       recordReturnWithoutBill({ lines: [{ pack_id, quantity_base_units }], reason, reason_note?, approval_id })
//       catalog(): Promise<CatalogPack[]>
//       cashiers(): Promise<{ user_id, name, role }[]>
//       requestApproval(action, approverUserId, pin): Promise<string>
//     }
//     onExchange?(credit: { receipt_number, lines, credit_paisa }): void
//   A "Bill number" field and "Find bill"; each line with "Less <name>" and "More <name>" and its
//   quantity (data-testid return-qty-<line_id>); the refund (data-testid refund-total, data-paisa)
//   with what comes off khata and what is paid in cash; "Refund Rs X"; "Exchange"; "No bill?".
// - `ApprovalDialog` from `./ApprovalDialog`: "Approved by" (the counter's users), "PIN", "Approve".
// - `BillsScreen` gains "Return items", "Cancel bill" (not synced) and "Void bill" (synced).
// - `SaleScreen` gains an `exchange` credit row and sends `exchange` with the bill.
// - `ShiftPanel` shows a closed shift's refunds and counts.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ApprovalDialog } from "./ApprovalDialog";
import { BillsScreen } from "./BillsScreen";
import { ReturnsScreen } from "./ReturnsScreen";
import { SaleScreen } from "./SaleScreen";
import { ShiftPanel } from "./ShiftPanel";

const LINE_A = "0192f3a1-0000-7000-8000-0000000000a1";
const LINE_B = "0192f3a1-0000-7000-8000-0000000000b1";
const APPROVAL = "0192f3a1-7b2c-7d3e-8f40-123456789abc";

const bill = {
  device_id: 9,
  doc_id: "0192f3a1-0000-7000-8000-000000000005",
  receipt_number: "B2-W4-E1-000005",
  occurred_at: "2026-12-09T15:00:00+05:00",
  customer_id: null as number | null,
  customer_name: null as string | null,
  total_paisa: 1_300,
  udhaar_paisa: 0,
  own: false,
  synced: true,
  voided: false,
  lines: [
    { line_id: LINE_A, product_id: 11, name: "Panadol 500mg", pack_units: 10, quantity_base_units: 3, paid_paisa: 300, remaining_base_units: 3 },
    { line_id: LINE_B, product_id: 12, name: "Augmentin 625mg", pack_units: 6, quantity_base_units: 2, paid_paisa: 1_000, remaining_base_units: 1 },
  ],
};

const catalog = [
  { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 10, pack_price_paisa: 1_000, stock_base_units: 100, linked: true, form: "tablet", pinned_at: null, pack_name: null },
];

const users = [
  { user_id: 5, name: "Sana Malik", role: "cashier", photo: null },
  { user_id: 8, name: "Kamran Shah", role: "manager", photo: null },
];

function returnsApi(overrides: Record<string, unknown> = {}) {
  return {
    findBill: vi.fn(async (receipt: string) => (receipt.trim().toUpperCase() === bill.receipt_number ? structuredClone(bill) : null)),
    offlineRefundLeft: vi.fn(async () => null as number | null),
    recordReturn: vi.fn(async () => ({ doc_id: "d1", receipt_number: "B2-W3-E2-000031", device_sequence: 31, refund_paisa: 200, cash_refund_paisa: 200, khata_refund_paisa: 0, printed: true })),
    recordReturnWithoutBill: vi.fn(async () => ({ doc_id: "d2", receipt_number: "B2-W3-E2-000032", device_sequence: 32, refund_paisa: 300, cash_refund_paisa: 300, khata_refund_paisa: 0, printed: true })),
    catalog: vi.fn(async () => catalog),
    cashiers: vi.fn(async () => users),
    requestApproval: vi.fn(async () => APPROVAL),
    ...overrides,
  };
}

async function findBill(receipt = "b2-w4-e1-000005") {
  fireEvent.change(screen.getByLabelText(/bill number/i), { target: { value: receipt } });
  fireEvent.click(screen.getByRole("button", { name: /find bill/i }));
  await act(async () => {});
}

function qty(lineId: string): string {
  return (screen.getByTestId(`return-qty-${lineId}`) as HTMLInputElement).value;
}

function refundTotal(): HTMLElement {
  return screen.getByTestId("refund-total");
}

afterEach(cleanup);

describe("Returns (slice 12)", () => {
  it("test_RET_1_returns_screen_find_bill_and_pick_quantities", async () => {
    const api = returnsApi();
    render(<ReturnsScreen api={api} />);
    await findBill();
    expect(api.findBill).toHaveBeenCalledWith("b2-w4-e1-000005");
    expect(screen.getByText("B2-W4-E1-000005")).toBeTruthy();
    expect(screen.getByText("Panadol 500mg")).toBeTruthy();
    expect(qty(LINE_A)).toBe("0");

    // + and − stay within what is left of each line.
    const more = screen.getByRole("button", { name: /more panadol/i });
    fireEvent.click(more);
    fireEvent.click(more);
    expect(qty(LINE_A)).toBe("2");
    // 2 of 3 units paid Rs 3: Rs 2.
    expect(refundTotal().dataset.paisa).toBe("200");
    fireEvent.click(more);
    fireEvent.click(more);
    expect(qty(LINE_A)).toBe("3");
    expect(refundTotal().dataset.paisa).toBe("300");
    fireEvent.click(screen.getByRole("button", { name: /less panadol/i }));
    expect(qty(LINE_A)).toBe("2");

    const moreB = screen.getByRole("button", { name: /more augmentin/i });
    fireEvent.click(moreB);
    fireEvent.click(moreB);
    expect(qty(LINE_B)).toBe("1");
    // The last unit of a line takes the rest of what was paid: Rs 10 - Rs 5.
    expect(refundTotal().dataset.paisa).toBe("700");

    // An unknown number says so.
    await findBill("B2-W4-E1-999999");
    expect(screen.getByRole("alert").textContent).toMatch(/no bill/i);
  });

  it("test_RET_1_returns_screen_names_store_return_window", async () => {
    // The store accepts returns within 30 days (Q-163): the screen says so.
    const api = returnsApi({ returnWindowDays: vi.fn(async () => 30) });
    render(<ReturnsScreen api={api} />);
    await act(async () => {});
    expect(screen.getByText(/within 30 days/i)).toBeTruthy();
    await findBill("B2-W4-E1-999999");
    expect(screen.getByRole("alert").textContent).toMatch(/last 30 days/i);
  });

  it("test_RET_1_returns_screen_shows_units_already_returned", async () => {
    // Augmentin: 2 sold, 1 left, so 1 came back before; a fully returned line says so and its
    // + is off (owner testing slice 12, 2026-12-15).
    const done = structuredClone(bill);
    done.lines[0].remaining_base_units = 0;
    const api = returnsApi({ findBill: vi.fn(async () => done) });
    render(<ReturnsScreen api={api} />);
    await findBill();
    expect(screen.getByTestId(`returned-${LINE_B}`).textContent).toMatch(/1 returned/i);
    expect(screen.getByTestId(`returned-${LINE_A}`).textContent).toMatch(/all returned/i);
    expect((screen.getByRole("button", { name: /more panadol/i }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("test_RET_1_refund_records_return_and_prints_slip", async () => {
    const api = returnsApi();
    render(<ReturnsScreen api={api} />);
    await findBill();
    fireEvent.click(screen.getByRole("button", { name: /more panadol/i }));
    fireEvent.click(screen.getByRole("button", { name: /more panadol/i }));
    fireEvent.click(screen.getByRole("button", { name: /^refund rs 2\.00$/i }));
    await act(async () => {});

    expect(api.recordReturn).toHaveBeenCalledWith({
      receipt_number: "B2-W4-E1-000005",
      lines: [{ original_line_id: LINE_A, quantity_base_units: 2 }],
    });
    expect(screen.getByText(/return B2-W3-E2-000031 saved\. refund slip printed\./i)).toBeTruthy();
    // Read again for the next return.
    expect(api.findBill).toHaveBeenCalledTimes(2);
  });

  it("test_RET_1_return_above_offline_cap_marks_field", async () => {
    const api = returnsApi({ offlineRefundLeft: vi.fn(async () => 100) });
    render(<ReturnsScreen api={api} />);
    await findBill();
    fireEvent.click(screen.getByRole("button", { name: /more panadol/i }));
    fireEvent.click(screen.getByRole("button", { name: /more panadol/i }));
    fireEvent.click(screen.getByRole("button", { name: /^refund/i }));
    await act(async () => {});

    expect(api.recordReturn).not.toHaveBeenCalled();
    expect(screen.getByRole("alert").textContent).toMatch(/offline.*Rs 1\.00/i);
    expect(refundTotal().getAttribute("aria-invalid")).toBe("true");
  });

  it("test_RET_1_exchange_carries_credit_to_sale_screen", async () => {
    const api = returnsApi();
    const onExchange = vi.fn();
    render(<ReturnsScreen api={api} onExchange={onExchange} />);
    await findBill();
    fireEvent.click(screen.getByRole("button", { name: /more panadol/i }));
    fireEvent.click(screen.getByRole("button", { name: /^exchange$/i }));
    expect(onExchange).toHaveBeenCalledWith({
      receipt_number: "B2-W4-E1-000005",
      lines: [{ original_line_id: LINE_A, quantity_base_units: 1 }],
      credit_paisa: 100,
    });
    cleanup();

    // The sale screen shows the credit and sends it with the bill.
    const saleApi = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_draft: unknown) => ({ receipt_number: "B2-W3-E2-000040", printed: true })),
    };
    const onClear = vi.fn();
    render(
      <SaleScreen
        api={saleApi}
        exchange={{ receipt_number: "B2-W4-E1-000005", lines: [{ original_line_id: LINE_A, quantity_base_units: 1 }], credit_paisa: 100 }}
        onClearExchange={onClear}
      />,
    );
    await act(async () => {});
    // One line: the bill's short number (its last part), the full number on hover (owner, 2026-12-15).
    const creditRow = screen.getByTestId("exchange-credit");
    expect(creditRow.textContent).toMatch(/#000005/);
    expect(creditRow.textContent).not.toMatch(/B2-W4-E1/);
    expect(creditRow.querySelector("[title]")?.getAttribute("title")).toMatch(/B2-W4-E1-000005/);
    expect(within(creditRow).getByRole("button", { name: /remove exchange/i })).toBeTruthy();
    fireEvent.click(await screen.findByRole("button", { name: /panadol 500mg/i }));
    // A pack of 10 at Rs 10, less the Rs 1 credit.
    expect(screen.getByTestId("sale-total").dataset.paisa).toBe("900");
    fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
    await act(async () => {});
    const draft = saleApi.completeSale.mock.calls[0][0] as Record<string, unknown>;
    expect(draft.exchange).toEqual({ receipt_number: "B2-W4-E1-000005", lines: [{ original_line_id: LINE_A, quantity_base_units: 1 }] });
    expect(draft.tenders).toEqual([{ method: "cash", amount_paisa: 900 }]);
    expect(onClear).toHaveBeenCalled();
  });

  it("test_RET_2_no_bill_return_with_reason_and_approval", async () => {
    const api = returnsApi();
    render(<ReturnsScreen api={api} />);
    fireEvent.click(screen.getByRole("button", { name: /no bill\?/i }));
    await act(async () => {});
    fireEvent.change(screen.getByLabelText(/^medicine$/i), { target: { value: "21" } });
    fireEvent.change(screen.getByLabelText(/^units$/i), { target: { value: "3" } });
    fireEvent.change(screen.getByLabelText(/^reason$/i), { target: { value: "damaged" } });
    fireEvent.change(screen.getByLabelText(/^note$/i), { target: { value: "strip unopened" } });
    fireEvent.click(screen.getByRole("button", { name: /ask for approval/i }));
    await act(async () => {});

    const dialog = screen.getByRole("dialog", { name: /approval/i });
    fireEvent.change(within(dialog).getByLabelText(/approved by/i), { target: { value: "8" } });
    fireEvent.change(within(dialog).getByLabelText(/^pin$/i), { target: { value: "1357" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});

    expect(api.requestApproval).toHaveBeenCalledWith("return_without_bill", 8, "1357");
    expect(api.recordReturnWithoutBill).toHaveBeenCalledWith({
      lines: [{ pack_id: 21, quantity_base_units: 3 }],
      reason: "damaged",
      reason_note: "strip unopened",
      approval_id: APPROVAL,
    });
    expect(screen.getByText(/return B2-W3-E2-000032 saved/i)).toBeTruthy();
  });

  it("test_PRM_2_approval_dialog_user_and_pin", async () => {
    const requestApproval = vi.fn(async () => {
      throw "wrong_pin";
    });
    const onApproved = vi.fn();
    render(
      <ApprovalDialog
        action="void_bill"
        cashiers={async () => users}
        requestApproval={requestApproval}
        onApproved={onApproved}
        onClose={() => undefined}
      />,
    );
    await act(async () => {});
    const dialog = screen.getByRole("dialog", { name: /approval/i });
    // Every user of the counter can be picked; the manager comes first.
    const options = within(dialog).getAllByRole("option").map((o) => o.textContent);
    expect(options).toEqual(["Kamran Shah", "Sana Malik"]);
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});
    expect(requestApproval).not.toHaveBeenCalled();
    expect(within(dialog).getByRole("alert").textContent).toMatch(/pin/i);

    fireEvent.change(within(dialog).getByLabelText(/^pin$/i), { target: { value: "0000" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});
    expect(requestApproval).toHaveBeenCalledWith("void_bill", 8, "0000");
    expect(within(dialog).getByRole("alert").textContent).toMatch(/wrong pin/i);
    expect(onApproved).not.toHaveBeenCalled();
    // A refused PIN is cleared, to be typed again.
    expect((within(dialog).getByLabelText(/^pin$/i) as HTMLInputElement).value).toBe("");

    requestApproval.mockImplementationOnce(async () => {
      throw "server unreachable: offline";
    });
    fireEvent.change(within(dialog).getByLabelText(/^pin$/i), { target: { value: "1357" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});
    expect(within(dialog).getByRole("alert").textContent).toMatch(/server/i);

    requestApproval.mockImplementationOnce(async () => APPROVAL as never);
    fireEvent.change(within(dialog).getByLabelText(/^pin$/i), { target: { value: "1357" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});
    expect(onApproved).toHaveBeenCalledWith(APPROVAL);
  });

  it("test_RET_3_bills_screen_cancel_and_void", async () => {
    const today = "2026-12-10";
    const bills = [
      { doc_id: "a", receipt_number: "B2-W3-E2-000002", device_sequence: 2, occurred_at: "2026-12-10T10:00:00+05:00", business_date: today, total_paisa: 400, synced: false },
      { doc_id: "b", receipt_number: "B2-W3-E2-000001", device_sequence: 1, occurred_at: "2026-12-10T09:30:00+05:00", business_date: today, total_paisa: 300, synced: true },
    ];
    const api = {
      bills: vi.fn(async () => bills),
      reprint: vi.fn(async () => undefined),
      cancel: vi.fn(async () => ({ refund_paisa: 400, cash_refund_paisa: 400, khata_refund_paisa: 0, receipt_number: "B2-W3-E2-000003", printed: true })),
      voidBill: vi.fn(async () => ({ refund_paisa: 300, cash_refund_paisa: 300, khata_refund_paisa: 0, receipt_number: "B2-W3-E2-000004", printed: true })),
      cashiers: vi.fn(async () => users),
      requestApproval: vi.fn(async () => APPROVAL),
    };
    const onReturn = vi.fn();
    render(<BillsScreen api={api} businessDate={today} onReturn={onReturn} />);
    await act(async () => {});

    // The unsynced bill is selected first: it can be cancelled, not voided.
    const aside = () => screen.getByRole("complementary", { name: /selected bill/i });
    expect(within(aside()).queryByRole("button", { name: /void bill/i })).toBeNull();
    fireEvent.click(within(aside()).getByRole("button", { name: /return items/i }));
    expect(onReturn).toHaveBeenCalledWith("B2-W3-E2-000002");

    fireEvent.click(within(aside()).getByRole("button", { name: /cancel bill/i }));
    fireEvent.click(within(aside()).getByRole("button", { name: /confirm cancel/i }));
    await act(async () => {});
    expect(api.cancel).not.toHaveBeenCalled();
    expect(screen.getByRole("alert").textContent).toMatch(/reason/i);
    fireEvent.change(within(aside()).getByLabelText(/^reason$/i), { target: { value: "Typed the wrong pack" } });
    fireEvent.click(within(aside()).getByRole("button", { name: /confirm cancel/i }));
    await act(async () => {});
    expect(api.cancel).toHaveBeenCalledWith("B2-W3-E2-000002", "Typed the wrong pack");
    expect(screen.getByText(/bill B2-W3-E2-000002 cancelled/i)).toBeTruthy();

    // The synced bill is voided with an approval.
    fireEvent.click(screen.getByRole("button", { name: /B2-W3-E2-000001/ }));
    expect(within(aside()).queryByRole("button", { name: /cancel bill/i })).toBeNull();
    fireEvent.click(within(aside()).getByRole("button", { name: /void bill/i }));
    fireEvent.change(within(aside()).getByLabelText(/^reason$/i), { target: { value: "customer left" } });
    fireEvent.click(within(aside()).getByRole("button", { name: /ask for approval/i }));
    await act(async () => {});
    const dialog = screen.getByRole("dialog", { name: /approval/i });
    fireEvent.change(within(dialog).getByLabelText(/^pin$/i), { target: { value: "1357" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});
    expect(api.requestApproval).toHaveBeenCalledWith("void_bill", 8, "1357");
    expect(api.voidBill).toHaveBeenCalledWith("B2-W3-E2-000001", "customer left", APPROVAL);
    expect(screen.getByText(/bill B2-W3-E2-000001 voided/i)).toBeTruthy();
  });

  it("test_SYN_6_closed_shift_shows_refunds", async () => {
    const closing = {
      doc_id: "c",
      shift_id: "s",
      opening_float_paisa: 0,
      expected_cash_paisa: 500,
      counted_cash_paisa: 500,
      variance_paisa: 0,
      tender_totals: [{ method: "cash", amount_paisa: 1_200 }],
      sale_count: 3,
      payout_total_paisa: 0,
      refund_total_paisa: 700,
      khata_payment_count: 0,
      khata_payment_totals: [],
      return_count: 2,
      void_count: 1,
      cancel_count: 1,
      khata_refund_total_paisa: 600,
      printed: true,
    };
    const api = {
      currentShift: vi.fn(async () => ({ shift_id: "s", opened_at: "2026-12-10T09:00:00+05:00", opening_float_paisa: 0, business_date: "2026-12-10" })),
      openShift: vi.fn(),
      recordPayout: vi.fn(),
      closeShift: vi.fn(async () => closing),
    };
    render(<ShiftPanel api={api as never} />);
    await act(async () => {});
    fireEvent.change(await screen.findByLabelText(/cash counted/i), { target: { value: "5" } });
    fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
    await act(async () => {});
    const confirm = screen.queryByRole("button", { name: /yes, close/i });
    if (confirm) {
      fireEvent.click(confirm);
      await act(async () => {});
    }

    expect(screen.getByText("− Rs 7.00")).toBeTruthy();
    expect(screen.getByText(/off khata/i)).toBeTruthy();
    expect(screen.getByText("− Rs 6.00")).toBeTruthy();
    expect(screen.getByText(/2 returns · 1 void · 1 cancelled/i)).toBeTruthy();
  });
});
