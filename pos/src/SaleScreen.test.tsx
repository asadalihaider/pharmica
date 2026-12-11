// SYN-2 (slice 4): the sale screen shows a receipt only after the shell confirms the bill is
// saved, and works in integer paisa and base units (sale.schema.json).
//
// The screen under test: `SaleScreen` from `./SaleScreen`, with a `api` prop (the Tauri
// commands in the app, a test double here):
//   catalog(): Promise<CatalogPack[]>   packs from synced state
//   completeSale(sale: SaleDraft): Promise<{ receipt_number: string; printed: boolean }>
//     resolves only after the shell has saved the bill (and then printed it).
// CatalogPack: { pack_id, product_id, name, gtin, pack_units, pack_price_paisa }.
// SaleDraft: { lines: { pack_id, quantity_base_units }[] } plus any other fields, all numbers integers.
// UI: a "Quantity" field (base units), one button per pack named by its product name that adds a
// line with that quantity, a "Complete sale" button, an element with data-testid="sale-total"
// whose data-paisa attribute is the bill total in paisa, and a role="alert" message on failure.
//
// ACC-4 (slice 6): tender entry on the same screen. A "Tender method" select (option values cash,
// card, jazzcash, easypaisa, raast, udhaar), a "Tender amount" field in integer paisa, a
// "Reference" field and an "Add tender" button. A card or wallet tender without a reference is
// not added and shows a role="alert" message. The draft sent to completeSale carries
// tenders: { method, amount_paisa, reference? }[] in the order added (sale.schema.json tenders).
//
// SYN-1 (slice 6b, Q-073): customer selection on the same screen. `api` gains two members,
// optional on SaleApi so screens built without them (the tests above) still type-check:
//   searchCustomers(query: string): Promise<CustomerSummary[]>   the shell's search_customers
//   createCustomer(name: string, phone: string): Promise<CustomerSummary>   create_customer
// CustomerSummary, as the shell sends it: { customer, name, phone: string | null, limit_paisa,
// balance_paisa, credit_remaining_paisa }, where customer is the reference for the sale:
// { kind: "existing", customer_id } or { kind: "new", client_uuid, name, phone } (sale.schema.json
// customer). Nothing is searched until the cashier types.
// UI: a "Customer search" field; typing searches with the text typed (calling searchCustomers as
// the cashier types, at most a short debounce). Each result is a button whose accessible name
// contains the customer's name and whose text shows the credit remaining as rupees() (e.g.
// "Rs 40.00"). Clicking a result makes it the sale's customer. A "New customer" button shows
// "Customer name" and "Customer phone" fields and a "Create customer" button, which calls
// createCustomer and makes the created customer the sale's customer; a failure shows a
// role="alert" message. The chosen customer's name shows on the screen, and the draft sent to
// completeSale carries `customer` exactly as the summary's `customer`.
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

type Completed = { receipt_number: string; printed: boolean };

const catalog = [
  { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1250 },
  { pack_id: 22, product_id: 12, name: "Brufen syrup", gtin: null, pack_units: 1, pack_price_paisa: 999 },
];

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

function numbersIn(value: unknown): number[] {
  if (typeof value === "number") return [value];
  if (Array.isArray(value)) return value.flatMap(numbersIn);
  if (value !== null && typeof value === "object") return Object.values(value).flatMap(numbersIn);
  return [];
}

async function addLine(name: RegExp, quantity: number) {
  fireEvent.change(screen.getByLabelText(/quantity/i), { target: { value: String(quantity) } });
  fireEvent.click(await screen.findByRole("button", { name }));
}

afterEach(cleanup);

describe("SaleScreen", () => {
  it("test_SYN_2_sale_screen_shows_receipt_only_after_save_confirmed", async () => {
    let pending = deferred<Completed>();
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn((_sale: unknown) => pending.promise),
    };
    render(<SaleScreen api={api} />);

    await addLine(/panadol/i, 4);
    fireEvent.click(screen.getByRole("button", { name: /complete sale/i }));

    // Waiting for the shell's save: no receipt yet.
    await act(async () => {});
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(screen.queryByText(/B2-W3-E2-000001/)).toBeNull();

    // Save confirmed: the receipt shows.
    await act(async () => pending.resolve({ receipt_number: "B2-W3-E2-000001", printed: true }));
    expect(await screen.findByText(/B2-W3-E2-000001/)).toBeTruthy();

    // A save that fails shows an error and no receipt.
    pending = deferred<Completed>();
    await addLine(/panadol/i, 1);
    fireEvent.click(screen.getByRole("button", { name: /complete sale/i }));
    await act(async () => pending.reject(new Error("database is locked")));
    expect(await screen.findByRole("alert")).toBeTruthy();
    expect(screen.queryByText(/B2-W3-E2-000002/)).toBeNull();
  });

  it("test_SYN_2_sale_screen_totals_are_integer_paisa", async () => {
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(<SaleScreen api={api} />);

    // 4 tablets of a 10-tablet pack at Rs 12.50 = 500 paisa; 2 bottles at Rs 9.99 = 1998 paisa.
    await addLine(/panadol/i, 4);
    await addLine(/brufen/i, 2);

    expect(screen.getByTestId("sale-total").getAttribute("data-paisa")).toBe("2498");

    fireEvent.click(screen.getByRole("button", { name: /complete sale/i }));
    await act(async () => {});

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = api.completeSale.mock.calls[0][0] as { lines: { pack_id: number; quantity_base_units: number }[] };
    expect(draft.lines.map((l) => [l.pack_id, l.quantity_base_units])).toEqual([
      [21, 4],
      [22, 2],
    ]);
    for (const n of numbersIn(draft)) {
      expect(Number.isInteger(n)).toBe(true);
    }
  });

  it("test_SAF_2_line_amount_rounds_down", async () => {
    // SAF-2 (Q-059): intdiv(quantity_base_units x pack_price_paisa, pack_units) per line.
    const api = {
      catalog: vi.fn(async () => [
        { pack_id: 23, product_id: 13, name: "Augmentin 625mg", gtin: null, pack_units: 10, pack_price_paisa: 1006 },
      ]),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(<SaleScreen api={api} />);

    // 3 units = 301.8 paisa -> 301; 8 units = 804.8 paisa -> 804.
    await addLine(/augmentin/i, 3);
    expect(screen.getByTestId("sale-total").getAttribute("data-paisa")).toBe("301");
    await addLine(/augmentin/i, 8);
    expect(screen.getByTestId("sale-total").getAttribute("data-paisa")).toBe("1105");
  });

  it("ACC_4 sale screen records split tenders", async () => {
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(<SaleScreen api={api} />);

    // 4 tablets at Rs 12.50 a strip of 10 = 500 paisa, paid 200 cash + 300 card.
    await addLine(/panadol/i, 4);
    const addTender = (method: string, amount: number, reference: string) => {
      fireEvent.change(screen.getByLabelText(/tender method/i), { target: { value: method } });
      fireEvent.change(screen.getByLabelText(/tender amount/i), { target: { value: String(amount) } });
      fireEvent.change(screen.getByLabelText(/reference/i), { target: { value: reference } });
      fireEvent.click(screen.getByRole("button", { name: /add tender/i }));
    };

    addTender("cash", 200, "");
    // A card tender needs a reference: refused with a message, not added.
    addTender("card", 300, "");
    expect(screen.getByRole("alert")).toBeTruthy();
    addTender("card", 300, "CARD-77");

    fireEvent.click(screen.getByRole("button", { name: /complete sale/i }));
    await act(async () => {});

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = api.completeSale.mock.calls[0][0] as { tenders: { method: string; amount_paisa: number; reference?: string }[] };
    expect(draft.tenders).toEqual([
      { method: "cash", amount_paisa: 200 },
      { method: "card", amount_paisa: 300, reference: "CARD-77" },
    ]);
    expect(draft.tenders[0].reference ?? null).toBeNull();
    for (const n of numbersIn(draft)) {
      expect(Number.isInteger(n)).toBe(true);
    }
  });

  it("SYN_1 sale screen searches customers and shows credit remaining", async () => {
    const bilal = {
      customer: { kind: "existing" as const, customer_id: 42 },
      name: "Bilal Ahmed",
      phone: "03211234567",
      limit_paisa: 5000,
      balance_paisa: 1000,
      credit_remaining_paisa: 4000,
    };
    const ayesha = {
      customer: { kind: "new" as const, client_uuid: "0190a6f0-0000-7000-8000-00000000abcd", name: "Bilal Ayesha", phone: "03001112222" },
      name: "Bilal Ayesha",
      phone: "03001112222",
      limit_paisa: 0,
      balance_paisa: 0,
      credit_remaining_paisa: 0,
    };
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
      searchCustomers: vi.fn(async (query: string) => (/bil/i.test(query) ? [bilal, ayesha] : [])),
      createCustomer: vi.fn(async (_name: string, _phone: string) => {
        throw new Error("not used");
      }),
    };
    render(<SaleScreen api={api} />);
    await screen.findByRole("button", { name: /panadol/i });

    // Nothing is searched before the cashier types.
    expect(api.searchCustomers).not.toHaveBeenCalled();

    fireEvent.change(screen.getByLabelText(/customer search/i), { target: { value: "bil" } });

    // Each result shows the credit remaining in rupees.
    const result = await screen.findByRole("button", { name: /bilal ahmed/i });
    expect(api.searchCustomers).toHaveBeenLastCalledWith("bil");
    expect(result.textContent).toContain("Rs 40.00");
    const offline = await screen.findByRole("button", { name: /bilal ayesha/i });
    expect(offline.textContent).toContain("Rs 0.00");

    // Choosing a result puts that customer in the sale, with an udhaar tender up to the credit.
    fireEvent.click(result);
    expect(screen.getAllByText(/bilal ahmed/i).length).toBeGreaterThan(0);
    await addLine(/panadol/i, 4);
    fireEvent.change(screen.getByLabelText(/tender method/i), { target: { value: "udhaar" } });
    fireEvent.change(screen.getByLabelText(/tender amount/i), { target: { value: "500" } });
    fireEvent.click(screen.getByRole("button", { name: /add tender/i }));
    fireEvent.click(screen.getByRole("button", { name: /complete sale/i }));
    await act(async () => {});

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = api.completeSale.mock.calls[0][0] as { customer?: unknown; tenders?: unknown };
    expect(draft.customer).toEqual({ kind: "existing", customer_id: 42 });
    expect(draft.tenders).toEqual([{ method: "udhaar", amount_paisa: 500 }]);
    expect(api.createCustomer).not.toHaveBeenCalled();
    for (const n of numbersIn(draft)) {
      expect(Number.isInteger(n)).toBe(true);
    }
  });

  it("SYN_1 sale screen creates a new customer and adds it to the sale", async () => {
    const clientUuid = "0190a6f0-1111-7000-8000-000000001234";
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
      searchCustomers: vi.fn(async (_query: string) => []),
      createCustomer: vi.fn(async (name: string, phone: string) => {
        // As the shell: a name and a phone are required (sale.schema.json customer).
        if (name.trim() === "" || phone.trim() === "") throw new Error("a new customer needs a name and a phone");
        return {
          customer: { kind: "new" as const, client_uuid: clientUuid, name, phone },
          name,
          phone,
          limit_paisa: 0,
          balance_paisa: 0,
          credit_remaining_paisa: 0,
        };
      }),
    };
    render(<SaleScreen api={api} />);
    await screen.findByRole("button", { name: /panadol/i });

    fireEvent.click(screen.getByRole("button", { name: /new customer/i }));

    // Without a phone the customer is not created and a message shows.
    fireEvent.change(screen.getByLabelText(/customer name/i), { target: { value: "Zainab Malik" } });
    fireEvent.click(screen.getByRole("button", { name: /create customer/i }));
    expect(await screen.findByRole("alert")).toBeTruthy();

    fireEvent.change(screen.getByLabelText(/customer name/i), { target: { value: "Zainab Malik" } });
    fireEvent.change(screen.getByLabelText(/customer phone/i), { target: { value: "03007654321" } });
    fireEvent.click(screen.getByRole("button", { name: /create customer/i }));

    await waitFor(() => expect(api.createCustomer).toHaveBeenLastCalledWith("Zainab Malik", "03007654321"));
    expect((await screen.findAllByText(/zainab malik/i)).length).toBeGreaterThan(0);

    // The new customer travels with the sale, paid in cash (no credit for a new customer, Q-008).
    await addLine(/brufen/i, 1);
    fireEvent.click(screen.getByRole("button", { name: /complete sale/i }));
    await act(async () => {});

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = api.completeSale.mock.calls[0][0] as { customer?: unknown };
    expect(draft.customer).toEqual({ kind: "new", client_uuid: clientUuid, name: "Zainab Malik", phone: "03007654321" });
  });
});
