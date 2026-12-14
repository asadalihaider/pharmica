// LOC-2 (slice 11; Q-157, Q-158): counter messages. When the counter refuses an action because of
// one field, that field is marked: aria-invalid="true" (drawn with a red border), a short message
// under it linked by aria-describedby, and focus moves to it. The error toast (role="alert") still
// says what went wrong; it hides by itself after 6 seconds, or as soon as the field at fault is
// edited, which also clears the field's mark. Success toasts are unchanged.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { LockScreen } from "./LockScreen";
import { SaleScreen } from "./SaleScreen";
import { ShiftPanel } from "./ShiftPanel";

const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000 }];

function saleApi() {
  return {
    catalog: vi.fn(async () => catalog),
    completeSale: vi.fn(async (_sale: unknown) => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    searchCustomers: vi.fn(async (_query: string) => []),
    createCustomer: vi.fn(async (_name: string, _phone: string) => {
      throw new Error("not used");
    }),
    promoCodes: vi.fn(async () => []),
  };
}

/** The field is marked as the one at fault, with this message under it, and has focus. */
function expectAtFault(field: HTMLElement, message: RegExp) {
  expect(field.getAttribute("aria-invalid")).toBe("true");
  const id = field.getAttribute("aria-describedby");
  expect(id).toBeTruthy();
  expect(document.getElementById(id!)?.textContent ?? "").toMatch(message);
  expect(document.activeElement).toBe(field);
}

function expectNotAtFault(field: HTMLElement) {
  expect(field.getAttribute("aria-invalid")).not.toBe("true");
}

async function startSale() {
  render(<SaleScreen api={saleApi()} maxDiscountPercent={10} />);
  fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
}

function chooseMethod(label: RegExp) {
  fireEvent.click(within(screen.getByRole("group", { name: /payment method/i })).getByRole("button", { name: label }));
}

async function pay() {
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

afterEach(() => {
  vi.useRealTimers();
  cleanup();
});

const shift = { shift_id: "0193b1f0-0000-7000-8000-000000000001", opened_at: "2026-12-10T08:00:00+05:00", opening_float_paisa: 10000 };

function shiftApi(open: boolean) {
  return {
    currentShift: vi.fn(async () => (open ? shift : null)),
    openShift: vi.fn(async () => shift),
    recordPayout: vi.fn(async () => ({})),
    closeShift: vi.fn(async () => {
      throw new Error("not used");
    }),
  };
}

describe("LOC-2 counter messages", () => {
  it("test_LOC_2_refusal_marks_field_red_with_message_and_focus", async () => {
    // Card without a reference: the Payment reference field.
    await startSale();
    chooseMethod(/^card$/i);
    await pay();
    expectAtFault(screen.getByLabelText(/payment reference/i), /reference/i);
    expect(screen.getByRole("alert")).toBeTruthy();
    cleanup();

    // Discount above the store's limit: the Discount field.
    await startSale();
    fireEvent.change(screen.getByLabelText(/^discount/i), { target: { value: "2" } });
    chooseMethod(/^card$/i);
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "C1" } });
    await pay();
    expectAtFault(screen.getByLabelText(/^discount/i), /limit/i);
    expectNotAtFault(screen.getByLabelText(/payment reference/i));
    cleanup();

    // Cash received below the bill: the Received field.
    await startSale();
    chooseMethod(/^cash$/i);
    fireEvent.change(screen.getByLabelText(/^received/i), { target: { value: "5" } });
    await pay();
    expectAtFault(screen.getByLabelText(/^received/i), /./);
    cleanup();

    // A split payment with no amount, then with no reference: that payment's field.
    await startSale();
    chooseMethod(/^card$/i);
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "C1" } });
    fireEvent.click(screen.getByText(/split payment/i));
    const second = within(screen.getByRole("group", { name: /^payment 2$/i }));
    fireEvent.change(second.getByLabelText(/^method/i), { target: { value: "raast" } });
    await pay();
    expectAtFault(second.getByLabelText(/^amount/i), /amount/i);
    fireEvent.change(second.getByLabelText(/^amount/i), { target: { value: "3" } });
    await pay();
    expectAtFault(second.getByLabelText(/payment reference/i), /reference/i);
    cleanup();

    // An invalid promo code: the Promo code field.
    await startSale();
    fireEvent.change(screen.getByLabelText(/promo code/i), { target: { value: "NOPE" } });
    fireEvent.click(screen.getByRole("button", { name: /^apply$/i }));
    await act(async () => {});
    expectAtFault(screen.getByLabelText(/promo code/i), /not valid/i);
    cleanup();

    // The picker: a phone in the wrong format, then a new customer without a name.
    await startSale();
    fireEvent.click(screen.getByRole("button", { name: /add customer/i }));
    const search = await screen.findByLabelText(/phone number or name/i);
    fireEvent.change(search, { target: { value: "0412345678" } });
    await act(async () => {});
    expect(search.getAttribute("aria-invalid")).toBe("true");
    expect(document.getElementById(search.getAttribute("aria-describedby") ?? "")?.textContent).toMatch(/11 digits starting with 03/);
    fireEvent.change(search, { target: { value: "03111111111" } });
    await act(async () => {});
    expectNotAtFault(search);
    fireEvent.click(await screen.findByRole("button", { name: /save and use/i }));
    await act(async () => {});
    expectAtFault(screen.getByLabelText(/new customer's name/i), /name/i);
    cleanup();

    // The shift: cash counted, opening float and pay-out amount.
    render(<ShiftPanel api={shiftApi(true)} />);
    await act(async () => {});
    fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
    await act(async () => {});
    expectAtFault(screen.getByLabelText(/cash counted/i), /cash counted/i);
    fireEvent.click(screen.getByRole("button", { name: /record pay-out/i }));
    await act(async () => {});
    expectAtFault(screen.getByLabelText(/^amount/i), /pay-out amount/i);
    cleanup();

    const closed = shiftApi(false);
    render(<ShiftPanel api={closed} />);
    await act(async () => {});
    // Above the largest amount the counter takes.
    fireEvent.change(screen.getByLabelText(/opening float/i), { target: { value: "100000000000" } });
    fireEvent.click(screen.getByRole("button", { name: /^open shift$/i }));
    await act(async () => {});
    expectAtFault(screen.getByLabelText(/opening float/i), /opening float/i);
    expect(closed.openShift).not.toHaveBeenCalled();
    cleanup();

    // A wrong PIN on the lock screen: the PIN field, emptied for the next try.
    const lockApi = {
      cashiers: vi.fn(async () => [{ user_id: 6, name: "sana@acme.example" }]),
      unlock: vi.fn(async () => {
        throw new Error("Wrong PIN");
      }),
    };
    render(<LockScreen api={lockApi} onUnlocked={vi.fn()} />);
    await act(async () => {});
    fireEvent.change(screen.getByLabelText(/pin/i), { target: { value: "1234" } });
    fireEvent.click(screen.getByRole("button", { name: /unlock/i }));
    await act(async () => {});
    expectAtFault(screen.getByLabelText(/pin/i), /pin/i);
  });

  it("test_LOC_2_error_toast_hides_after_six_seconds", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await startSale();
    chooseMethod(/^card$/i);
    await pay();
    expect(screen.getByRole("alert")).toBeTruthy();

    await act(async () => {
      vi.advanceTimersByTime(5_900);
    });
    expect(screen.queryByRole("alert")).toBeTruthy();
    await act(async () => {
      vi.advanceTimersByTime(200);
    });
    expect(screen.queryByRole("alert")).toBeNull();
    // The field keeps its mark until it is edited.
    expect(screen.getByLabelText(/payment reference/i).getAttribute("aria-invalid")).toBe("true");
  });

  it("test_LOC_2_error_clears_when_field_edited", async () => {
    await startSale();
    chooseMethod(/^card$/i);
    await pay();
    const reference = screen.getByLabelText(/payment reference/i);
    expect(screen.getByRole("alert")).toBeTruthy();

    fireEvent.change(reference, { target: { value: "C" } });
    expect(screen.queryByRole("alert")).toBeNull();
    expectNotAtFault(reference);
    expect(reference.getAttribute("aria-describedby") ?? "").toBe("");

    // The same holds on the shift screen.
    cleanup();
    render(<ShiftPanel api={shiftApi(true)} />);
    await act(async () => {});
    fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
    await act(async () => {});
    const counted = screen.getByLabelText(/cash counted/i);
    expect(screen.getByRole("alert")).toBeTruthy();
    fireEvent.change(counted, { target: { value: "1" } });
    expect(screen.queryByRole("alert")).toBeNull();
    expectNotAtFault(counted);
  });
});
