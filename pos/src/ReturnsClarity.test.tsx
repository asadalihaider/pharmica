// Returns and bills say what is true: local times, typed quantities, the refund before the
// approval, a voided bill, and people by name (RET-1, RET-2, RET-3, PRM-1, LOC-1).
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ApprovalDialog } from "./ApprovalDialog";
import { BillsScreen } from "./BillsScreen";
import { localYmd } from "./format";
import { ReturnsScreen } from "./ReturnsScreen";

afterEach(cleanup);

// The server sends its times in UTC: 7:30 pm there is 12:30 am the next day in Karachi.
const bill = {
  device_id: 1,
  doc_id: "d1",
  receipt_number: "B1-W1-E1-000005",
  occurred_at: "2026-12-09T19:30:00+00:00",
  customer_id: null,
  total_paisa: 30_000,
  udhaar_paisa: 0,
  own: false,
  synced: true,
  voided: false,
  lines: [{ line_id: "l1", product_id: 11, name: "Panadol 500mg", pack_units: 10, quantity_base_units: 300, paid_paisa: 30_000, remaining_base_units: 295 }],
};

function returnsApi() {
  return {
    findBill: async () => bill,
    offlineRefundLeft: async () => null,
    recordReturn: vi.fn(async (_r: unknown) => ({ receipt_number: "B1-W1-E1-000006", refund_paisa: 100, cash_refund_paisa: 100, khata_refund_paisa: 0, printed: true })),
    recordReturnWithoutBill: vi.fn(async () => ({ receipt_number: "B1-W1-E1-000007", refund_paisa: 300, cash_refund_paisa: 300, khata_refund_paisa: 0, printed: true })),
    catalog: async () => [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 10, pack_price_paisa: 1_075 }],
    cashiers: async () => [{ user_id: 8, name: "kamran.shah@acme.example", role: "manager" }],
    requestApproval: vi.fn(async () => "a1"),
  };
}

async function openBill() {
  const api = returnsApi();
  render(<ReturnsScreen api={api} />);
  fireEvent.change(screen.getByLabelText(/bill number/i), { target: { value: "5" } });
  fireEvent.click(screen.getByRole("button", { name: /find bill/i }));
  await act(async () => {});
  return api;
}

const quantity = () => screen.getByTestId("return-qty-l1") as HTMLInputElement;
const type = (value: string) => fireEvent.change(quantity(), { target: { value } });

describe("Returns and bills say what is true", () => {
  it("test_RET_1_a_bill_from_the_server_shows_the_local_date_and_time", async () => {
    await openBill();
    expect(screen.getByText(/10 Dec 2026, 12:30 am/)).toBeTruthy();
  });

  it("test_RET_1_the_returned_quantity_is_typed_or_added_by_the_pack", async () => {
    const api = await openBill();
    type("120");
    expect(screen.getByTestId("refund-total").dataset.paisa).toBe("12000");
    fireEvent.click(screen.getByRole("button", { name: /one pack more of panadol/i }));
    expect(quantity().value).toBe("130");

    // More than is left, or not a whole number, cannot be refunded.
    for (const wrong of ["296", "2.5"]) {
      type(wrong);
      expect(quantity().getAttribute("aria-invalid")).toBe("true");
      expect((screen.getByRole("button", { name: /^refund/i }) as HTMLButtonElement).disabled).toBe(true);
    }
    expect(screen.getByText(/whole number up to 295/i)).toBeTruthy();

    type("295");
    fireEvent.click(screen.getByRole("button", { name: /^refund/i }));
    await act(async () => {});
    expect(api.recordReturn).toHaveBeenCalledWith({ receipt_number: bill.receipt_number, lines: [{ original_line_id: "l1", quantity_base_units: 295 }] });
  });

  it("test_RET_2_the_refund_shows_before_and_during_the_approval", async () => {
    render(<ReturnsScreen api={returnsApi()} />);
    fireEvent.click(screen.getByRole("button", { name: /no bill/i }));
    await act(async () => {});
    fireEvent.change(screen.getByLabelText(/^medicine/i), { target: { value: "21" } });
    fireEvent.change(screen.getByLabelText(/^units/i), { target: { value: "3" } });
    // 3 of 10 units at Rs 10.75 is Rs 3.22: Rs 3 in cash.
    expect(screen.getByTestId("nobill-refund").dataset.paisa).toBe("300");
    fireEvent.change(screen.getByLabelText(/^reason/i), { target: { value: "damaged" } });
    fireEvent.click(screen.getByRole("button", { name: /ask for approval/i }));
    await act(async () => {});
    const dialog = within(screen.getByRole("dialog"));
    expect(dialog.getByText(/3 × Panadol 500mg/)).toBeTruthy();
    expect(dialog.getByText(/Rs 3\.00/)).toBeTruthy();
  });

  it("test_PRM_1_an_approver_without_a_name_shows_a_readable_one", async () => {
    render(<ApprovalDialog action="void_bill" cashiers={returnsApi().cashiers} requestApproval={vi.fn()} onApproved={vi.fn()} onClose={vi.fn()} />);
    expect(await screen.findByRole("option", { name: "Kamran Shah" })).toBeTruthy();
    expect(screen.queryByText(/acme\.example/)).toBeNull();
  });

  it("test_RET_3_a_voided_bill_is_marked_and_cannot_be_voided_again", async () => {
    const day = localYmd();
    const row = { occurred_at: `${day}T10:00:00+05:00`, business_date: day, synced: true, cashier_name: "sana@acme.example" };
    const bills = [
      { ...row, doc_id: "v", receipt_number: "B1-W1-E1-000003", device_sequence: 3, total_paisa: -500, kind: "void", against_receipt_number: "B1-W1-E1-000001" },
      { ...row, doc_id: "b", receipt_number: "B1-W1-E1-000002", device_sequence: 2, total_paisa: 400, kind: "sale" },
      { ...row, doc_id: "a", receipt_number: "B1-W1-E1-000001", device_sequence: 1, total_paisa: 500, kind: "sale" },
    ];
    const api = { bills: async () => bills, reprint: vi.fn(), cancel: vi.fn(), voidBill: vi.fn() };
    render(<BillsScreen api={api} onReturn={vi.fn()} />);
    const voided = await screen.findByRole("button", { name: /000001/ });
    expect(voided.textContent).toMatch(/voided/i);

    fireEvent.click(voided);
    await act(async () => {});
    expect(screen.queryByRole("button", { name: /void bill/i })).toBeNull();
    expect(screen.queryByRole("button", { name: /return items/i })).toBeNull();
    expect(screen.getByText(/· Sana$/)).toBeTruthy();

    const other = screen.getByRole("button", { name: /000002/ });
    expect(other.textContent).not.toMatch(/voided/i);
    fireEvent.click(other);
    await act(async () => {});
    expect(screen.getByRole("button", { name: /void bill/i })).toBeTruthy();
  });
});
