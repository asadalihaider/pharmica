// Slice 11: the counter's Customers screen and khata payments (ACC-1, ACC-4, SYN-6; Q-157, Q-158;
// docs/design/pos/Customers.dc.html).
//
// The screen under test: `CustomersScreen` from `./CustomersScreen`, with props
//   api: {
//     customers(): Promise<CustomerRow[]>   the shell's customer_rows
//     recordKhataPayment(p: { customer_id, amount_paisa, method, reference?, cashier_user_id? }):
//       Promise<{ receipt_number: string; balance_after_paisa: number; printed: boolean }>
//   }
//   onSeeBills?(customer: { customer_id: number; name: string }): void
//   cashierUserId?: number
// CustomerRow: { customer_id, name, phone, limit_paisa, balance_paisa, last_bill (YYYY-MM-DD or
// null), alias (or null) }; balance_paisa is the balance the counter shows (posted, plus its own
// unposted udhaar, less its own unposted payments).
// UI as designed: three cards (data-testid card-customers, card-owed with data-paisa, card-near);
// a "Search customers" field; one row button per customer whose name contains the customer's
// name, with phone, khata, limit and last bill; the selected customer's panel (data-testid
// customer-panel) with "On khata", "Limit Rs X · Rs Y left", "Also billed as", "Take khata
// payment", a "Payment amount" field in whole rupees, a "Paid by" group (Cash, Card, Transfer;
// Transfer shows "Transfer by" JazzCash, Easypaisa, Raast; Card and Transfer show "Payment
// reference"), "Record payment", then "Received Rs X. Receipt printed." and the link "See this
// customer's bills →".
// Q-160: customers created on this counter and not yet sent by the server come with
// customer_id null, client_uuid and waiting_to_sync true. Their row says "Waiting to sync"; their
// panel says so, takes no payment and has no bills link.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { BillsScreen } from "./BillsScreen";
import { CustomersScreen } from "./CustomersScreen";
import { ShiftPanel } from "./ShiftPanel";

type Row = {
  customer_id: number | null;
  client_uuid?: string | null;
  waiting_to_sync?: boolean;
  name: string;
  phone: string | null;
  limit_paisa: number;
  balance_paisa: number;
  last_bill: string | null;
  alias: string | null;
};

const rows: Row[] = [
  { customer_id: 42, name: "Imran Ali", phone: "03001234567", limit_paisa: 1_000_000, balance_paisa: 245_000, last_bill: "2026-12-10", alias: "Ayesha Imran" },
  { customer_id: 43, name: "Bilal Traders", phone: "03001239876", limit_paisa: 2_000_000, balance_paisa: 1_210_000, last_bill: "2026-12-10", alias: null },
  { customer_id: 44, name: "Hamza Qureshi", phone: "03337788990", limit_paisa: 500_000, balance_paisa: 465_000, last_bill: "2026-12-08", alias: null },
  { customer_id: 45, name: "Usman Tariq", phone: "03129988776", limit_paisa: 0, balance_paisa: 0, last_bill: null, alias: null },
];

function customersApi(list: Row[] = rows) {
  let current = list.map((r) => ({ ...r }));
  return {
    customers: vi.fn(async () => current.map((r) => ({ ...r }))),
    recordKhataPayment: vi.fn(async (p: { customer_id: number; amount_paisa: number; method: string; reference?: string }) => {
      current = current.map((r) => (r.customer_id === p.customer_id ? { ...r, balance_paisa: r.balance_paisa - p.amount_paisa } : r));
      const after = current.find((r) => r.customer_id === p.customer_id)!.balance_paisa;
      return { receipt_number: "B2-W3-E2-000009", balance_after_paisa: after, printed: true };
    }),
  };
}

function rowButton(name: RegExp): HTMLElement {
  return screen.getByRole("button", { name });
}

function panel(): HTMLElement {
  return screen.getByTestId("customer-panel");
}

function paidBy(label: RegExp) {
  fireEvent.click(within(within(panel()).getByRole("group", { name: /paid by/i })).getByRole("button", { name: label }));
}

async function record() {
  fireEvent.click(within(panel()).getByRole("button", { name: /record payment/i }));
  await act(async () => {});
}

afterEach(cleanup);

describe("CustomersScreen", () => {
  it("test_ACC_1_customers_screen_cards_rows_and_panel", async () => {
    render(<CustomersScreen api={customersApi()} />);
    await act(async () => {});

    expect(screen.getByTestId("card-customers").textContent).toContain("4");
    expect(screen.getByTestId("card-owed").getAttribute("data-paisa")).toBe("1920000");
    expect(screen.getByTestId("card-owed").textContent).toContain("Rs 19,200.00");
    // At or above 90% of a limit above 0: Hamza (93%) only.
    expect(screen.getByTestId("card-near").textContent).toContain("1");

    for (const header of ["CUSTOMER", "PHONE", "KHATA", "LIMIT", "LAST BILL"]) expect(screen.getByText(header)).toBeTruthy();
    const imran = rowButton(/imran ali/i);
    for (const text of ["Imran Ali", "0300 1234567", "Rs 2,450.00", "Rs 10,000.00", "10 Dec"]) expect(imran.textContent).toContain(text);
    expect(rowButton(/usman tariq/i).textContent).toContain("—");

    // The first customer is selected; the panel shows the balance, limit and alias.
    const p = within(panel());
    expect(p.getByText("Imran Ali")).toBeTruthy();
    expect(panel().textContent).toContain("On khata");
    expect(panel().textContent).toContain("Rs 2,450.00");
    expect(panel().textContent).toContain("Limit Rs 10,000.00 · Rs 7,550.00 left");
    expect(panel().textContent).toContain("Also billed as: Ayesha Imran");
    expect(panel().textContent).toContain("Take khata payment");

    // Picking another row shows them; no alias line when none.
    fireEvent.click(rowButton(/bilal traders/i));
    expect(panel().textContent).toContain("Bilal Traders");
    expect(panel().textContent).not.toContain("Also billed as");
  });

  it("test_ACC_1_customers_screen_search_by_phone_or_name", async () => {
    render(<CustomersScreen api={customersApi()} />);
    await act(async () => {});
    const search = screen.getByLabelText(/search customers/i);
    expect(search.getAttribute("placeholder")).toBe("Search by phone or name");

    fireEvent.change(search, { target: { value: "0300 123" } });
    expect(screen.queryByRole("button", { name: /imran ali/i })).toBeTruthy();
    expect(screen.queryByRole("button", { name: /bilal traders/i })).toBeTruthy();
    expect(screen.queryByRole("button", { name: /hamza/i })).toBeNull();

    fireEvent.change(search, { target: { value: "hamza" } });
    expect(screen.queryByRole("button", { name: /hamza qureshi/i })).toBeTruthy();
    expect(screen.queryByRole("button", { name: /imran ali/i })).toBeNull();
  });

  it("test_ACC_1_take_khata_payment_records_and_shows_received", async () => {
    const api = customersApi();
    render(<CustomersScreen api={api} cashierUserId={7} />);
    await act(async () => {});

    fireEvent.change(within(panel()).getByLabelText(/payment amount/i), { target: { value: "1000" } });
    // Cash by default: no reference field.
    expect(within(panel()).queryByLabelText(/payment reference/i)).toBeNull();
    await record();

    expect(api.recordKhataPayment).toHaveBeenCalledTimes(1);
    expect(api.recordKhataPayment.mock.calls[0][0]).toEqual({ customer_id: 42, amount_paisa: 100_000, method: "cash", cashier_user_id: 7 });
    expect(panel().textContent).toContain("Received Rs 1,000.00. Receipt printed.");
    // The list is read again: the new balance shows on the row and in the panel.
    expect(api.customers).toHaveBeenCalledTimes(2);
    expect(rowButton(/imran ali/i).textContent).toContain("Rs 1,450.00");
    expect(panel().textContent).toContain("Rs 1,450.00");
    // The amount field is cleared for the next payment.
    expect((within(panel()).getByLabelText(/payment amount/i) as HTMLInputElement).value).toBe("");

    // Only digits are typed into the amount.
    fireEvent.change(within(panel()).getByLabelText(/payment amount/i), { target: { value: "5a0" } });
    expect((within(panel()).getByLabelText(/payment amount/i) as HTMLInputElement).value).toBe("50");
  });

  it("test_ACC_1_khata_payment_above_balance_refused_on_amount_field", async () => {
    const api = customersApi();
    render(<CustomersScreen api={api} />);
    await act(async () => {});
    fireEvent.click(rowButton(/hamza qureshi/i));

    const amount = within(panel()).getByLabelText(/payment amount/i);
    fireEvent.change(amount, { target: { value: "4651" } });
    await record();

    expect(api.recordKhataPayment).not.toHaveBeenCalled();
    expect(amount.getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(amount);
    const message = document.getElementById(amount.getAttribute("aria-describedby") ?? "");
    expect(message?.textContent).toBe("The payment is more than the khata balance (Rs 4,650.00).");

    // No amount, or 0, is refused too.
    fireEvent.change(amount, { target: { value: "0" } });
    await record();
    expect(api.recordKhataPayment).not.toHaveBeenCalled();
    expect(amount.getAttribute("aria-invalid")).toBe("true");

    // The whole balance goes through; a customer with nothing owed cannot pay.
    fireEvent.change(amount, { target: { value: "4650" } });
    expect(amount.getAttribute("aria-invalid")).not.toBe("true");
    await record();
    expect(api.recordKhataPayment).toHaveBeenCalledTimes(1);
    fireEvent.click(rowButton(/usman tariq/i));
    expect((within(panel()).getByRole("button", { name: /record payment/i }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("test_ACC_4_khata_payment_transfer_needs_reference", async () => {
    const api = customersApi();
    render(<CustomersScreen api={api} />);
    await act(async () => {});
    fireEvent.change(within(panel()).getByLabelText(/payment amount/i), { target: { value: "500" } });

    paidBy(/^transfer$/i);
    const wallets = within(within(panel()).getByRole("group", { name: /transfer by/i }));
    fireEvent.click(wallets.getByRole("button", { name: /raast/i }));
    await record();
    expect(api.recordKhataPayment).not.toHaveBeenCalled();
    const reference = within(panel()).getByLabelText(/payment reference/i);
    expect(reference.getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(reference);

    fireEvent.change(reference, { target: { value: " RST-88 " } });
    await record();
    expect(api.recordKhataPayment.mock.calls[0][0]).toEqual({ customer_id: 42, amount_paisa: 50_000, method: "raast", reference: "RST-88" });

    // Card needs one too.
    fireEvent.change(within(panel()).getByLabelText(/payment amount/i), { target: { value: "100" } });
    paidBy(/^card$/i);
    fireEvent.change(within(panel()).getByLabelText(/payment reference/i), { target: { value: "AUTH 1" } });
    await record();
    expect(api.recordKhataPayment.mock.calls[1][0]).toEqual({ customer_id: 42, amount_paisa: 10_000, method: "card", reference: "AUTH 1" });
  });

  it("test_ACC_1_see_customer_bills_filters_bills", async () => {
    const onSeeBills = vi.fn();
    render(<CustomersScreen api={customersApi()} onSeeBills={onSeeBills} />);
    await act(async () => {});
    fireEvent.click(screen.getByText(/see this customer's bills/i));
    expect(onSeeBills).toHaveBeenCalledWith({ customer_id: 42, name: "Imran Ali" });

    // The Bills screen shows only that customer's bills, with a way back to all.
    cleanup();
    const bill = (n: number, customer_id: number | null, customer_name: string | null) => ({
      doc_id: `doc-${n}`,
      receipt_number: `B2-W3-E2-00000${n}`,
      device_sequence: n,
      occurred_at: "2026-12-10T10:0" + n + ":00+05:00",
      business_date: "2026-12-10",
      total_paisa: 1000 * n,
      synced: true,
      customer_id,
      customer_name,
      item_count: 1,
      methods: ["cash"],
    });
    const billsApi = { bills: vi.fn(async () => [bill(3, 42, "Imran Ali"), bill(2, null, null), bill(1, 42, "Imran Ali")]), reprint: vi.fn(async () => {}) };
    const onClear = vi.fn();
    render(<BillsScreen api={billsApi} businessDate="2026-12-10" customer={{ customer_id: 42, name: "Imran Ali" }} onClearCustomer={onClear} />);
    await act(async () => {});
    expect(screen.getAllByText("B2-W3-E2-000003").length).toBeGreaterThan(0);
    expect(screen.getAllByText("B2-W3-E2-000001").length).toBeGreaterThan(0);
    expect(screen.queryByText("B2-W3-E2-000002")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: /show all bills/i }));
    expect(onClear).toHaveBeenCalled();
  });

  it("test_SYN_6_closed_shift_shows_khata_payments", async () => {
    const openShift = { shift_id: "0193b1f0-0000-7000-8000-000000000001", opened_at: "2026-12-10T08:00:00+05:00", opening_float_paisa: 10000 };
    const api = {
      currentShift: vi.fn(async () => openShift),
      openShift: vi.fn(async () => openShift),
      recordPayout: vi.fn(async () => ({})),
      closeShift: vi.fn(async () => ({
        doc_id: "0193b2a4-6c1e-7d2a-9f10-3b4c5d6e7f80",
        shift_id: openShift.shift_id,
        opening_float_paisa: 10000,
        expected_cash_paisa: 16700,
        counted_cash_paisa: 16700,
        variance_paisa: 0,
        tender_totals: [{ method: "cash", amount_paisa: 200 }],
        sale_count: 1,
        payout_total_paisa: 0,
        refund_total_paisa: 0,
        khata_payment_count: 3,
        khata_payment_totals: [
          { method: "cash", amount_paisa: 6500 },
          { method: "card", amount_paisa: 3000 },
        ],
        printed: true,
      })),
    };
    render(<ShiftPanel api={api} />);
    await act(async () => {});
    fireEvent.change(await screen.findByLabelText(/cash counted/i), { target: { value: "167" } });
    fireEvent.click(screen.getByRole("button", { name: /close shift/i }));
    await act(async () => {});

    const khata = await screen.findByTestId("shift-khata");
    expect(khata.getAttribute("data-paisa")).toBe("9500");
    expect(khata.textContent).toContain("Khata payments");
    expect(khata.textContent).toContain("3");
    expect(khata.textContent).toContain("Rs 95.00");
  });

  it("test_ACC_1_customers_screen_shows_waiting_to_sync_customers", async () => {
    const zainab: Row = { customer_id: null, client_uuid: "0193b1f0-0000-7000-8000-00000000abcd", waiting_to_sync: true, name: "Zainab Malik", phone: "03007654321", limit_paisa: 0, balance_paisa: 0, last_bill: "2026-12-15", alias: null };
    const api = customersApi([...rows, zainab]);
    const onSeeBills = vi.fn();
    render(<CustomersScreen api={api} onSeeBills={onSeeBills} />);
    await act(async () => {});

    expect(screen.getByTestId("card-customers").textContent).toContain("5");
    const row = rowButton(/zainab malik/i);
    expect(row.textContent).toContain("0300 7654321");
    expect(row.textContent).toContain("Waiting to sync");
    expect(rowButton(/imran ali/i).textContent).not.toContain("Waiting to sync");

    fireEvent.click(row);
    expect(panel().textContent).toContain("Zainab Malik");
    expect(panel().textContent).toContain("Waiting to sync");
    expect(panel().textContent).toContain("Khata payments can be taken after the next sync.");
    expect((within(panel()).getByRole("button", { name: /record payment/i }) as HTMLButtonElement).disabled).toBe(true);
    expect(within(panel()).queryByText(/see this customer's bills/i)).toBeNull();

    // Search finds her by phone too.
    fireEvent.change(screen.getByLabelText(/search customers/i), { target: { value: "0300 765" } });
    expect(screen.queryByRole("button", { name: /zainab malik/i })).toBeTruthy();
    expect(screen.queryByRole("button", { name: /imran ali/i })).toBeNull();
  });
});
