// Slice 21: a sale beyond counted stock at the counter (STK-5, Q-194, Q-198).
//
// The shell decides (its Rust tests cover when): online, with sell-through off, it refuses a sale
// that takes a counted product below zero with an error whose text contains "not_enough_stock".
// The sale screen then keeps the bill and shows a role="alert" message containing "Not enough
// stock", with a "Manager override" button when the screen has `api.requestApproval` and
// `api.cashiers`. That opens the approval dialog (ApprovalDialog: "Approved by", "PIN",
// "Approve") for action "stock_override"; once approved, the same bill is sent again with
// `stock_override_approval_id` set to the approval_id.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000 }];
const APPROVAL = "0192f3a1-7b2c-7d3e-8f40-123456789abc";

afterEach(cleanup);

function stockApi() {
  return {
    catalog: vi.fn(async () => catalog),
    completeSale: vi.fn(async (sale: { stock_override_approval_id?: string }) => {
      if (sale.stock_override_approval_id === undefined) throw new Error("not_enough_stock: 11");
      return { receipt_number: "B2-W3-E2-000001", printed: true };
    }),
    cashiers: vi.fn(async () => [
      { user_id: 5, name: "Sana (cashier)", role: "cashier" },
      { user_id: 8, name: "Bilal (manager)", role: "manager" },
    ]),
    requestApproval: vi.fn(async () => APPROVAL),
  };
}

async function sellPanadol() {
  fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

describe("slice 21: negative stock at the counter", () => {
  it("test_STK_5_online_sale_beyond_counted_stock_refused", async () => {
    const api = stockApi();
    render(<SaleScreen api={api} />);
    await sellPanadol();

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(screen.getByRole("alert").textContent).toMatch(/not enough stock/i);
    expect(screen.getByRole("group", { name: /panadol/i }), "the bill is kept").toBeTruthy();
    expect(screen.queryByText(/B2-W3-E2-000001/)).toBeNull();

    // Without approvals on this screen there is no override to offer.
    cleanup();
    render(<SaleScreen api={{ catalog: api.catalog, completeSale: api.completeSale }} />);
    await sellPanadol();
    expect(screen.getByRole("alert").textContent).toMatch(/not enough stock/i);
    expect(screen.queryByRole("button", { name: /manager override/i })).toBeNull();
  });

  it("test_STK_5_manager_override_lets_line_through", async () => {
    const api = stockApi();
    render(<SaleScreen api={api} />);
    await sellPanadol();

    fireEvent.click(screen.getByRole("button", { name: /manager override/i }));
    await act(async () => {});
    const dialog = screen.getByRole("dialog", { name: /approval/i });
    fireEvent.change(within(dialog).getByLabelText(/approved by/i), { target: { value: "8" } });
    fireEvent.change(within(dialog).getByLabelText(/^pin$/i), { target: { value: "1357" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^approve$/i }));
    await act(async () => {});

    expect(api.requestApproval).toHaveBeenCalledWith("stock_override", 8, "1357");
    expect(api.completeSale).toHaveBeenCalledTimes(2);
    const second = api.completeSale.mock.calls[1][0] as { lines: unknown; stock_override_approval_id?: string };
    expect(second.stock_override_approval_id).toBe(APPROVAL);
    expect(second.lines).toEqual([{ pack_id: 21, quantity_base_units: 10 }]);
    expect(await screen.findByText(/B2-W3-E2-000001/)).toBeTruthy();
  });
});
