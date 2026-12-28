// What the cashier types in a number field is never read as a bigger number: a decimal is refused
// with a message (SAF-2, ACC-4, LOC-2), and a bill cannot change while it saves (SYN-2).
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { type Completed, SaleScreen } from "./SaleScreen";
import { ShiftPanel } from "./ShiftPanel";

afterEach(cleanup);

const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 10, pack_price_paisa: 1000 }];

function saleApi(completeSale = vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B1-W1-E1-000001", printed: true }) as Completed)) {
  return { catalog: vi.fn(async () => catalog), completeSale, searchCustomers: vi.fn(async () => []) };
}

const type = (label: RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

async function onePanadol() {
  fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
}

async function pay() {
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

describe("Number entry on the counter", () => {
  it("test_SAF_2_a_decimal_quantity_is_refused", async () => {
    const api = saleApi();
    render(<SaleScreen api={api} maxDiscountPercent={10} />);
    await onePanadol();
    const quantity = within(screen.getByRole("group", { name: /panadol/i })).getByLabelText(/quantity/i) as HTMLInputElement;

    fireEvent.change(quantity, { target: { value: "2.5" } });
    expect(quantity.value).toBe("2.5");
    expect(quantity.getAttribute("aria-invalid")).toBe("true");
    await pay();
    expect(screen.getAllByRole("alert").some((a) => /whole quantity/i.test(a.textContent ?? ""))).toBe(true);
    expect(api.completeSale).not.toHaveBeenCalled();

    fireEvent.change(quantity, { target: { value: "2" } });
    expect(quantity.getAttribute("aria-invalid")).toBeNull();
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
  });

  it("test_ACC_4_decimal_cash_received_and_discount_are_refused", async () => {
    const api = saleApi();
    render(<SaleScreen api={api} maxDiscountPercent={50} />);
    await onePanadol();

    type(/received/i, "99.50");
    await pay();
    expect(screen.getAllByText(/enter the cash received in whole rupees/i).length).toBeGreaterThan(0);

    type(/received/i, "100");
    type(/^discount/i, "1.5");
    await pay();
    expect(screen.getAllByText(/enter the discount as a whole number/i).length).toBeGreaterThan(0);
    expect(api.completeSale).not.toHaveBeenCalled();

    // Thousands typed with commas are whole numbers.
    type(/^discount/i, "");
    type(/received/i, "1,000");
    expect(screen.getByTestId("change").getAttribute("data-paisa")).toBe("99000");
    // A misplaced comma is not.
    type(/received/i, "1,5");
    await pay();
    expect(api.completeSale).not.toHaveBeenCalled();
  });

  it("test_SYN_6_decimal_cash_counted_float_and_payout_are_refused", async () => {
    const shift = { shift_id: "s1", opened_at: "2026-12-10T08:00:00+05:00", opening_float_paisa: 0 };
    const api = {
      currentShift: vi.fn(async () => shift),
      openShift: vi.fn(async () => shift),
      recordPayout: vi.fn(async () => ({})),
      closeShift: vi.fn(async () => {
        throw new Error("not expected");
      }),
    };
    render(<ShiftPanel api={api} />);
    await screen.findByLabelText(/cash counted/i);
    for (const wrong of ["500.50", "1,5"]) {
      type(/cash counted/i, wrong);
      fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
      await act(async () => {});
      expect(screen.getAllByText(/cash counted in whole rupees/i).length).toBeGreaterThan(0);
      type(/^amount/i, wrong);
      fireEvent.click(screen.getByRole("button", { name: /record pay-out/i }));
      await act(async () => {});
      expect(screen.getAllByText(/pay-out amount in whole rupees/i).length).toBeGreaterThan(0);
    }
    expect(api.closeShift).not.toHaveBeenCalled();
    expect(api.recordPayout).not.toHaveBeenCalled();
  });

  it("test_SYN_2_the_bill_cannot_change_while_it_saves", async () => {
    let done!: (c: Completed) => void;
    const api = saleApi(vi.fn((_sale: unknown) => new Promise<Completed>((resolve) => (done = resolve))));
    const { container } = render(<SaleScreen api={api} />);
    await onePanadol();
    const search = screen.getByLabelText(/scan a barcode or search/i);
    search.focus();
    fireEvent.keyDown(window, { key: "F12" });
    await act(async () => {});

    expect((container.firstElementChild as HTMLElement).hasAttribute("inert")).toBe(true);
    fireEvent.keyDown(window, { key: "F4" });
    expect(screen.queryByRole("dialog")).toBeNull();

    await act(async () => done({ receipt_number: "B1-W1-E1-000001", printed: true } as Completed));
    expect((container.firstElementChild as HTMLElement).hasAttribute("inert")).toBe(false);
    // The next scan goes to the search box again.
    expect(document.activeElement).toBe(search);
  });
});
