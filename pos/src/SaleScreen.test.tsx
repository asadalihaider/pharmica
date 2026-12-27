// The sale screen (SaleScreen from ./SaleScreen), rebuilt in slice 9 to the approved POS design
// (docs/design/pos/Main.dc.html; Q-126, Q-127). Money is integer paisa and quantities integer base
// units (sale.schema.json).
//
// The screen takes an `api` prop (the Tauri commands in the app, a test double here):
//   catalog(): Promise<CatalogPack[]>   packs from synced state
//   completeSale(sale: SaleDraft): Promise<{ receipt_number: string; printed: boolean }>
//     resolves only after the shell has saved the bill (and then printed it) (SYN-2).
//   searchCustomers(query: string): Promise<CustomerSummary[]>   the shell's search_customers
//   createCustomer(name: string, phone: string): Promise<CustomerSummary>   create_customer
// CatalogPack: { pack_id, product_id, name, gtin, pack_units, pack_price_paisa }.
// CustomerSummary: { customer, name, phone, limit_paisa, balance_paisa, credit_remaining_paisa },
// where customer is { kind: "existing", customer_id } or { kind: "new", client_uuid, name, phone }.
// SaleDraft: { lines: { pack_id, quantity_base_units }[], tenders?, customer?, bill_discount? },
// every number an integer. Optional props: `cashierUserId`, `leaseLapsed` (SYN-4: when true, "Pay"
// is disabled and completeSale is never called) and `maxDiscountPercent` (PRM-2).
//
// The tests in the first block (slices 4, 6 and 6b) were rewritten for the new controls by Q-133;
// they check the same rules as before. Split payments stay (Q-134).
//
// Accessible names follow the design:
// - One card per product: a button whose accessible name contains the product name, however many
//   packs it has (packs of one product share its product_id), and the only button so named.
//   Clicking it adds one bill line for that product (quantity 1 of its pack), or adds 1 to that
//   product's line.
// - Each bill line is an element with role="group" whose accessible name is the product name. In it:
//   - for a product with more than one pack, a role="group" named "Sell by" holding one button per
//     pack in catalog order, aria-pressed="true" on the chosen pack (SAF-2: whole packs);
//   - a "Quantity" field: whole packs of the chosen pack, typed;
//   - an element with data-testid="line-amount" whose data-paisa is the line amount,
//     intdiv(quantity x pack_units x pack_price_paisa, pack_units) (SAF-2, Q-059).
//   The draft line is { pack_id: the chosen pack, quantity_base_units: quantity x pack_units }.
// - data-testid="sale-total", data-paisa: the bill total after the bill discount.
// - A role="group" named "Payment method" with buttons Cash, Card, Transfer and Credit. Transfer
//   shows a role="group" named "Transfer by" with buttons JazzCash, Easypaisa and Raast; Card and
//   Transfer show a "Payment reference" field. The draft's tenders are the whole total in the chosen
//   method: card, the chosen provider (jazzcash, easypaisa, raast; never "transfer"), or udhaar
//   for Credit, with the reference for card and transfers (ACC-4, sale.schema.json tenders).
// - The "Pay" button completes the sale; a refusal shows a role="alert" message and calls nothing.
// - Customer (SYN-1, ACC-1): an "Add customer" button opens the picker with a "Phone number or
//   name" field that searches with api.searchCustomers as the cashier types; each result is a
//   button whose accessible name contains the customer's name; a "Use customer" button makes the
//   picked customer the sale's customer, shown by name on the screen ("Walk-in" when none). The
//   draft carries `customer` exactly as the summary's `customer`. Credit needs a customer.
// - After the shell confirms the save, the counter goes straight to a new, empty bill for a
//   walk-in customer, with no "Next customer" button (Q-143); the bill's receipt number shows in
//   a short toast (role="status") at the top of the bill panel. Errors show as role="alert".
// - Bill discount (PRM-2, Q-127): a "Discount" field with "Rs" and "%" buttons (Rs by default),
//   typed once for the whole bill in whole rupees or whole percent. SaleScreen takes a
//   `maxDiscountPercent` prop, the store's limit from /sync/state (whole percent, default 0). A
//   discount above it (discount x 100 > subtotal x limit) is refused on the counter: a role="alert"
//   message and nothing is sent. Within it, the draft carries `bill_discount`:
//   { kind: "amount", amount_paisa } or { kind: "percent", percent } (the shell spreads it over the
//   lines), and the total shown is the subtotal less the discount.
// - Split payment (ACC-4, Q-134): one payment method by default. A "Split payment" control (a
//   button or link with that text) adds another payment: a role="group" named "Payment 2" (then
//   "Payment 3", ...) holding a "Method" select (option values cash, card, jazzcash, easypaisa,
//   raast), an "Amount" field in whole rupees and, for every method but cash, a "Payment reference"
//   field. The added payments are tendered as typed; the first method gets the rest of the total.
//   Tenders are in that order: the first method, then the added ones. A non-cash payment without a
//   reference is refused (role="alert", nothing sent).
//   A "Received" field (whole rupees) shows only when the first method is Cash; these tests do not
//   pay in cash first.
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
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


type Summary = {
  customer: { kind: "existing"; customer_id: number } | { kind: "new"; client_uuid: string; name: string; phone: string };
  name: string;
  phone: string | null;
  limit_paisa: number;
  balance_paisa: number;
  credit_remaining_paisa: number;
};

type Draft = {
  lines: { pack_id: number; quantity_base_units: number }[];
  tenders?: { method: string; amount_paisa: number; reference?: string }[];
  customer?: unknown;
  bill_discount?: unknown;
};

// Disprin: a tablet (pack 31, Rs 3.00) and a strip of 10 (pack 32, Rs 28.00) of one product.
const counterCatalog = [
  { pack_id: 31, product_id: 13, name: "Disprin 300mg", gtin: "08901234567901", pack_units: 1, pack_price_paisa: 300 },
  { pack_id: 32, product_id: 13, name: "Disprin 300mg", gtin: "08901234567902", pack_units: 10, pack_price_paisa: 2800 },
  { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000 },
  { pack_id: 22, product_id: 12, name: "Brufen syrup", gtin: null, pack_units: 1, pack_price_paisa: 999 },
];

const imran: Summary = {
  customer: { kind: "existing", customer_id: 42 },
  name: "Imran Ali",
  phone: "03001234567",
  limit_paisa: 1_000_000,
  balance_paisa: 245_000,
  credit_remaining_paisa: 755_000,
};

function counterApi(customers: Summary[] = [imran]) {
  let next = 1;
  return {
    catalog: vi.fn(async () => counterCatalog),
    completeSale: vi.fn(
      async (_sale: Draft): Promise<Completed> => ({
        receipt_number: `B2-W3-E2-${String(next++).padStart(6, "0")}`,
        printed: true,
      }),
    ),
    searchCustomers: vi.fn(async (query: string) =>
      customers.filter((c) => c.name.toLowerCase().includes(query.toLowerCase()) || (c.phone ?? "").includes(query.replace(/\D/g, "") || "x")),
    ),
    createCustomer: vi.fn(async (_name: string, _phone: string): Promise<Summary> => {
      throw new Error("not used");
    }),
  };
}

async function addProduct(name: RegExp) {
  fireEvent.click(await screen.findByRole("button", { name }));
}

function lineOf(name: RegExp): HTMLElement {
  return screen.getByRole("group", { name });
}

function paisa(el: HTMLElement): string | null {
  return el.getAttribute("data-paisa");
}

function lineAmount(name: RegExp): string | null {
  return paisa(within(lineOf(name)).getByTestId("line-amount"));
}

function total(): string | null {
  return paisa(screen.getByTestId("sale-total"));
}

/** The "Sell by" buttons of the product's line, in catalog order. */
function unitButtons(name: RegExp): HTMLElement[] {
  return within(within(lineOf(name)).getByRole("group", { name: /sell by/i })).getAllByRole("button");
}

function typeQuantity(name: RegExp, quantity: string) {
  fireEvent.change(within(lineOf(name)).getByLabelText(/quantity/i), { target: { value: quantity } });
}

function chooseMethod(label: RegExp) {
  fireEvent.click(within(screen.getByRole("group", { name: /payment method/i })).getByRole("button", { name: label }));
}

function payButton(): HTMLElement {
  return screen.getByRole("button", { name: /^pay(?!ment)/i });
}

async function pay() {
  fireEvent.click(payButton());
  await act(async () => {});
}

async function payByCard(reference: string) {
  chooseMethod(/^card$/i);
  fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: reference } });
  await pay();
}

function lastDraft(api: { completeSale: { mock: { calls: unknown[][] } } }): Draft {
  const calls = api.completeSale.mock.calls;
  return calls[calls.length - 1][0] as Draft;
}

async function pickCustomer(query: string, name: RegExp) {
  fireEvent.click(screen.getByRole("button", { name: /add customer/i }));
  fireEvent.change(await screen.findByLabelText(/phone number or name/i), { target: { value: query } });
  fireEvent.click(await screen.findByRole("button", { name }));
  fireEvent.click(screen.getByRole("button", { name: /use customer/i }));
  await act(async () => {});
}


afterEach(cleanup);

/** The added payment group "Payment n" (Q-134). */
function splitPayment(n: number): HTMLElement {
  return screen.getByRole("group", { name: new RegExp(`^payment ${n}$`, "i") });
}

/** Adds a payment with "Split payment" and fills its method, amount (whole rupees) and reference. */
function addSplitPayment(n: number, method: string, rupees: string, reference?: string) {
  fireEvent.click(screen.getByText(/split payment/i));
  const group = within(splitPayment(n));
  fireEvent.change(group.getByLabelText(/^method/i), { target: { value: method } });
  fireEvent.change(group.getByLabelText(/^amount/i), { target: { value: rupees } });
  if (reference !== undefined) fireEvent.change(group.getByLabelText(/payment reference/i), { target: { value: reference } });
}

describe("SaleScreen", () => {
  it("test_SYN_2_sale_screen_shows_receipt_only_after_save_confirmed", async () => {
    let pending = deferred<Completed>();
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn((_sale: unknown) => pending.promise),
    };
    render(<SaleScreen api={api} />);

    await addProduct(/panadol/i);
    await payByCard("CARD-1");

    // Waiting for the shell's save: no receipt yet.
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(screen.queryByText(/B2-W3-E2-000001/)).toBeNull();

    // Save confirmed: the receipt shows.
    await act(async () => pending.resolve({ receipt_number: "B2-W3-E2-000001", printed: true }));
    expect(await screen.findByText(/B2-W3-E2-000001/)).toBeTruthy();

    // A save that fails shows an error and no receipt. The new bill is ready straight away (Q-143).
    pending = deferred<Completed>();
    await addProduct(/panadol/i);
    await payByCard("CARD-2");
    expect(api.completeSale).toHaveBeenCalledTimes(2);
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

    // 1 strip of 10 at Rs 12.50 = 1250 paisa; 2 bottles at Rs 9.99 = 1998 paisa.
    await addProduct(/panadol/i);
    await addProduct(/brufen/i);
    typeQuantity(/brufen/i, "2");

    chooseMethod(/^card$/i); // exact: only a cash payment rounds (Q-268)
    expect(lineAmount(/panadol/i)).toBe("1250");
    expect(lineAmount(/brufen/i)).toBe("1998");
    expect(total()).toBe("3248");

    await payByCard("CARD-1");
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = lastDraft(api);
    expect(draft.lines.map((l) => [l.pack_id, l.quantity_base_units])).toEqual([
      [21, 10],
      [22, 2],
    ]);
    expect(draft.tenders).toEqual([{ method: "card", amount_paisa: 3248, reference: "CARD-1" }]);
    for (const n of numbersIn(draft)) {
      expect(Number.isInteger(n)).toBe(true);
    }
  });

  it("test_SAF_2_line_amount_rounds_down", async () => {
    // SAF-2 (Q-059): intdiv(quantity_base_units x pack_price_paisa, pack_units) per line, in
    // integers. The screen sells whole packs, so quantity_base_units = packs x pack_units and the
    // amount is exact: no fraction of a paisa is ever added or lost.
    const api = {
      catalog: vi.fn(async () => [
        { pack_id: 23, product_id: 13, name: "Augmentin 625mg", gtin: null, pack_units: 10, pack_price_paisa: 1006 },
        { pack_id: 24, product_id: 14, name: "Insulin pen", gtin: null, pack_units: 3, pack_price_paisa: 33_333_333_333 },
      ]),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(<SaleScreen api={api} />);

    // 3 strips of 10 at Rs 10.06 = 3018 paisa; 11 strips = 11066 paisa.
    await addProduct(/augmentin/i);
    chooseMethod(/^card$/i); // exact: only a cash payment rounds (Q-268)
    typeQuantity(/augmentin/i, "3");
    expect(lineAmount(/augmentin/i)).toBe("3018");
    expect(total()).toBe("3018");
    typeQuantity(/augmentin/i, "11");
    expect(lineAmount(/augmentin/i)).toBe("11066");

    // Large amounts stay exact integers: 27 packs of 3 at 33,333,333,333 paisa.
    await addProduct(/insulin/i);
    typeQuantity(/insulin/i, "27");
    expect(lineAmount(/insulin/i)).toBe("899999999991");
    expect(total()).toBe("900000011057");

    await payByCard("CARD-1");
    expect(lastDraft(api).lines).toEqual([
      { pack_id: 23, quantity_base_units: 110 },
      { pack_id: 24, quantity_base_units: 81 },
    ]);
  });

  it("ACC_4 sale screen records split tenders", async () => {
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(<SaleScreen api={api} />);

    // 4 strips at Rs 12.50 = Rs 50.00: Rs 30.00 by card and Rs 20.00 in cash.
    await addProduct(/panadol/i);
    typeQuantity(/panadol/i, "4");
    expect(total()).toBe("5000");
    chooseMethod(/^card$/i);
    addSplitPayment(2, "cash", "20");

    // The card part needs a reference: refused with a message, nothing sent.
    await pay();
    expect(api.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();

    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "CARD-77" } });
    await pay();

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = lastDraft(api);
    expect(draft.tenders).toEqual([
      { method: "card", amount_paisa: 3000, reference: "CARD-77" },
      { method: "cash", amount_paisa: 2000 },
    ]);
    expect(draft.tenders?.[1].reference ?? null).toBeNull();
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
    fireEvent.click(screen.getByRole("button", { name: /add customer/i }));
    const search = await screen.findByLabelText(/phone number or name/i);
    expect(api.searchCustomers).not.toHaveBeenCalled();

    fireEvent.change(search, { target: { value: "bil" } });

    // Each result shows the credit remaining in rupees.
    const result = await screen.findByRole("button", { name: /bilal ahmed/i });
    expect(api.searchCustomers).toHaveBeenLastCalledWith("bil");
    expect(result.textContent).toContain("Rs 40.00");
    const offline = await screen.findByRole("button", { name: /bilal ayesha/i });
    expect(offline.textContent).toContain("Rs 0.00");

    // Choosing a result puts that customer in the sale, on credit within the limit.
    fireEvent.click(result);
    fireEvent.click(screen.getByRole("button", { name: /use customer/i }));
    await act(async () => {});
    expect(screen.getAllByText(/bilal ahmed/i).length).toBeGreaterThan(0);
    await addProduct(/panadol/i);
    chooseMethod(/^credit$/i);
    await pay();

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = lastDraft(api);
    expect(draft.customer).toEqual({ kind: "existing", customer_id: 42 });
    expect(draft.tenders).toEqual([{ method: "udhaar", amount_paisa: 1250 }]);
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

    // A phone with no customer offers to add one, named in "New customer's name".
    fireEvent.click(screen.getByRole("button", { name: /add customer/i }));
    fireEvent.change(await screen.findByLabelText(/phone number or name/i), { target: { value: "03007654321" } });
    const name = await screen.findByLabelText(/new customer's name/i);

    // Without a name the customer is not created and a message shows.
    fireEvent.click(screen.getByRole("button", { name: /save and use/i }));
    expect(await screen.findByRole("alert")).toBeTruthy();

    fireEvent.change(name, { target: { value: "Zainab Malik" } });
    fireEvent.click(screen.getByRole("button", { name: /save and use/i }));

    await waitFor(() => expect(api.createCustomer).toHaveBeenLastCalledWith("Zainab Malik", "03007654321"));
    expect((await screen.findAllByText(/zainab malik/i)).length).toBeGreaterThan(0);

    // The new customer travels with the sale, paid by card (no credit for a new customer, Q-008).
    await addProduct(/brufen/i);
    await payByCard("CARD-1");

    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = lastDraft(api);
    expect(draft.customer).toEqual({ kind: "new", client_uuid: clientUuid, name: "Zainab Malik", phone: "03007654321" });
  });
});

describe("SaleScreen (slice 9)", () => {
  it("test_SAF_2_unit_switch_changes_pack_and_price", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);

    // One card for the product, not one per pack; clicking it adds one line.
    expect(await screen.findAllByRole("button", { name: /disprin/i })).toHaveLength(1);
    await addProduct(/disprin/i);
    expect(unitButtons(/disprin/i)).toHaveLength(2);

    // Strips: 2 strips = 20 tablets at Rs 28.00 a strip.
    fireEvent.click(unitButtons(/disprin/i)[1]);
    expect(unitButtons(/disprin/i)[1].getAttribute("aria-pressed")).toBe("true");
    typeQuantity(/disprin/i, "2");
    expect(lineAmount(/disprin/i)).toBe("5600");
    expect(total()).toBe("5600");

    // Switch the same line to single tablets: 2 tablets at Rs 3.00.
    fireEvent.click(unitButtons(/disprin/i)[0]);
    expect(unitButtons(/disprin/i)[0].getAttribute("aria-pressed")).toBe("true");
    expect(unitButtons(/disprin/i)[1].getAttribute("aria-pressed")).toBe("false");
    expect(lineAmount(/disprin/i)).toBe("600");
    expect(total()).toBe("600");

    // And back to strips; the draft sells the chosen pack in base units.
    fireEvent.click(unitButtons(/disprin/i)[1]);
    expect(lineAmount(/disprin/i)).toBe("5600");
    await payByCard("CARD-1");
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).lines).toEqual([{ pack_id: 32, quantity_base_units: 20 }]);
    for (const n of numbersIn(lastDraft(api))) expect(Number.isInteger(n)).toBe(true);
  });

  it("test_SAF_2_typed_quantity_updates_line_amount", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);

    await addProduct(/panadol/i);
    await addProduct(/brufen/i);
    chooseMethod(/^card$/i); // exact: only a cash payment rounds (Q-268)
    expect(lineAmount(/panadol/i)).toBe("1000");
    expect(lineAmount(/brufen/i)).toBe("999");
    expect(total()).toBe("1999");

    // 4 strips of 10 at Rs 10.00 and 3 bottles at Rs 9.99, typed.
    typeQuantity(/panadol/i, "4");
    typeQuantity(/brufen/i, "3");
    expect(lineAmount(/panadol/i)).toBe("4000");
    expect(lineAmount(/brufen/i)).toBe("2997");
    expect(total()).toBe("6997");

    // Clicking the card again adds one to the line, not a second line.
    await addProduct(/brufen/i);
    expect(screen.getAllByRole("group", { name: /brufen/i })).toHaveLength(1);
    expect(lineAmount(/brufen/i)).toBe("3996");
    expect(total()).toBe("7996");

    await payByCard("CARD-2");
    expect(lastDraft(api).lines).toEqual([
      { pack_id: 21, quantity_base_units: 40 },
      { pack_id: 22, quantity_base_units: 4 },
    ]);
  });

  it("test_ACC_4_transfer_needs_provider_and_reference", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);
    await addProduct(/panadol/i);

    chooseMethod(/^transfer$/i);
    const provider = (name: RegExp) =>
      within(screen.getByRole("group", { name: /transfer by/i })).getByRole("button", { name });
    for (const name of [/jazzcash/i, /easypaisa/i, /raast/i]) expect(provider(name)).toBeTruthy();
    fireEvent.click(provider(/easypaisa/i));
    expect(provider(/easypaisa/i).getAttribute("aria-pressed")).toBe("true");

    // No reference: refused, nothing sent.
    await pay();
    expect(api.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();

    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "EP-5521" } });
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).tenders).toEqual([{ method: "easypaisa", amount_paisa: 1000, reference: "EP-5521" }]);
  });

  it("test_ACC_4_split_payment_adds_second_method_with_amount", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);
    await addProduct(/panadol/i);

    // One payment method by default.
    expect(screen.queryByRole("group", { name: /^payment 2$/i })).toBeNull();

    // Rs 10.00: Easypaisa for the rest, plus Rs 4.00 by JazzCash.
    chooseMethod(/^transfer$/i);
    fireEvent.click(within(screen.getByRole("group", { name: /transfer by/i })).getByRole("button", { name: /easypaisa/i }));
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "EP-1" } });
    addSplitPayment(2, "jazzcash", "4");

    // The added transfer needs its own reference.
    await pay();
    expect(api.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();

    fireEvent.change(within(splitPayment(2)).getByLabelText(/payment reference/i), { target: { value: "JC-9" } });
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).tenders).toEqual([
      { method: "easypaisa", amount_paisa: 600, reference: "EP-1" },
      { method: "jazzcash", amount_paisa: 400, reference: "JC-9" },
    ]);
    for (const n of numbersIn(lastDraft(api))) expect(Number.isInteger(n)).toBe(true);
  });

  it("test_ACC_1_credit_needs_a_customer", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);
    await addProduct(/panadol/i);
    expect(screen.getAllByText(/walk-in/i).length).toBeGreaterThan(0);

    // Credit for a walk-in customer: refused, nothing sent.
    chooseMethod(/^credit$/i);
    await pay();
    expect(api.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();

    // With a customer the bill goes on their khata.
    await pickCustomer("0300123", /imran ali/i);
    expect(api.searchCustomers).toHaveBeenCalled();
    expect(screen.getAllByText(/imran ali/i).length).toBeGreaterThan(0);
    chooseMethod(/^credit$/i);
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    const draft = lastDraft(api);
    expect(draft.customer).toEqual({ kind: "existing", customer_id: 42 });
    expect(draft.tenders).toEqual([{ method: "udhaar", amount_paisa: 1000 }]);
  });

  it("test_PRM_2_bill_discount_above_limit_shows_refusal", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} maxDiscountPercent={10} />);
    await addProduct(/panadol/i);
    expect(total()).toBe("1000");
    const discount = screen.getByLabelText(/^discount/i);

    // Rs 2.00 off Rs 10.00 is 20%, above the store's 10%: refused on the counter.
    fireEvent.change(discount, { target: { value: "2" } });
    await payByCard("CARD-3");
    expect(api.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert").textContent).toMatch(/discount|limit/i);

    // Rs 1.00 is the limit itself: accepted.
    fireEvent.change(screen.getByLabelText(/^discount/i), { target: { value: "1" } });
    expect(total()).toBe("900");
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).bill_discount).toEqual({ kind: "amount", amount_paisa: 100 });
    expect(lastDraft(api).tenders).toEqual([{ method: "card", amount_paisa: 900, reference: "CARD-3" }]);
    for (const n of numbersIn(lastDraft(api))) expect(Number.isInteger(n)).toBe(true);

    // In percent: 11% is refused, 10% accepted.
    cleanup();
    const inPercent = counterApi();
    render(<SaleScreen api={inPercent} maxDiscountPercent={10} />);
    await addProduct(/panadol/i);
    fireEvent.click(screen.getByRole("button", { name: /^%$/ }));
    fireEvent.change(screen.getByLabelText(/^discount/i), { target: { value: "11" } });
    await payByCard("CARD-4");
    expect(inPercent.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();
    fireEvent.change(screen.getByLabelText(/^discount/i), { target: { value: "10" } });
    expect(total()).toBe("900");
    await pay();
    expect(inPercent.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(inPercent).bill_discount).toEqual({ kind: "percent", percent: 10 });

    // With the store's limit at 0, any discount is refused.
    cleanup();
    const zero = counterApi();
    render(<SaleScreen api={zero} maxDiscountPercent={0} />);
    await addProduct(/panadol/i);
    fireEvent.change(screen.getByLabelText(/^discount/i), { target: { value: "1" } });
    await payByCard("CARD-5");
    expect(zero.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();
  });

  it("test_ACC_1_customer_resets_to_walk_in_after_sale", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);
    await addProduct(/panadol/i);
    await pickCustomer("Imran", /imran ali/i);

    chooseMethod(/^credit$/i);
    await pay();
    expect(lastDraft(api).customer).toEqual({ kind: "existing", customer_id: 42 });
    expect(await screen.findByText(/B2-W3-E2-000001/)).toBeTruthy();

    // The next bill starts straight away for a walk-in customer (Q-143: no "Next customer").
    expect(screen.queryByRole("button", { name: /next customer/i })).toBeNull();
    expect(screen.getAllByText(/walk-in/i).length).toBeGreaterThan(0);
    await addProduct(/brufen/i);
    await payByCard("CARD-6");
    expect(api.completeSale).toHaveBeenCalledTimes(2);
    const next = lastDraft(api);
    expect(next.customer ?? null).toBeNull();
    expect(next.lines).toEqual([{ pack_id: 22, quantity_base_units: 1 }]);
  });
});

// Slice 9, added round (owner answers 2026-12-14).
//
// CAT-1 (Q-136): the product panel. CatalogPack also carries `form` (string or null) and
// `pinned_at` (RFC 3339 string or null) from the shell's catalog, which lists pinned products first
// (oldest pinned_at first), then the rest by name. SaleScreen takes a `medicinesOnScreen` prop, the
// counter's "Medicines on screen" number from the POS settings (default 24 when not given). With
// no search typed, the panel shows at most that many product cards, in that order (pinned first,
// oldest first, then by name); the panel scrolls. A search lists every match, however many.
//
// ACC-4 (Q-138): change on a split payment. With Cash as the first method the "Received" field
// shows; the change is Received less the cash part of the bill only: the cash the first method
// takes (each method appears once on a bill, Q-141). It shows in an element with
// data-testid="change" whose data-paisa is the change in paisa. Received below the cash part is
// refused: a role="alert" message and nothing is sent.

/** n products "Medicine 01".."Medicine n", one pack each, in the shell's order: pinned first. */
function panelCatalog(n: number, pinned: [number, string][]) {
  const item = (i: number, pinned_at: string | null) => ({
    pack_id: 100 + i,
    product_id: 200 + i,
    name: `Medicine ${String(i).padStart(2, "0")}`,
    gtin: `0890000000${String(100 + i).padStart(4, "0")}`,
    pack_units: 10,
    pack_price_paisa: 1000 + i,
    form: "tablet",
    pinned_at,
  });
  const pinnedIds = pinned.map(([i]) => i);
  return [
    ...pinned.map(([i, at]) => item(i, at)),
    ...Array.from({ length: n }, (_, k) => k + 1)
      .filter((i) => !pinnedIds.includes(i))
      .map((i) => item(i, null)),
  ];
}

/** The product cards on the panel, as "Medicine NN", in screen order. */
function cardsShown(): string[] {
  return screen
    .queryAllByRole("button", { name: /medicine \d\d/i })
    .map((b) => (b.textContent ?? "").match(/Medicine \d\d/)?.[0] ?? "?");
}

function searchMedicines(text: string) {
  fireEvent.change(screen.getByLabelText(/search medicines/i), { target: { value: text } });
}

function changeShown(): string | null {
  return paisa(screen.getByTestId("change"));
}

function typeReceived(rupeesTyped: string) {
  fireEvent.change(screen.getByLabelText(/^received/i), { target: { value: rupeesTyped } });
}

describe("SaleScreen (slice 9, added round)", () => {
  it("test_CAT_1_counter_shows_pinned_first_up_to_medicines_on_screen", async () => {
    const pinned: [number, string][] = [
      [29, "2026-12-14T03:00:00Z"],
      [5, "2026-12-14T04:00:00Z"],
      [17, "2026-12-14T05:00:00Z"],
    ];
    const list = panelCatalog(30, pinned);
    const api = { ...counterApi(), catalog: vi.fn(async () => list) };

    // Default 24: the three pinned (oldest first), then the rest by name.
    render(<SaleScreen api={api} />);
    await waitFor(() => expect(cardsShown().length).toBeGreaterThan(0));
    const rest = Array.from({ length: 30 }, (_, k) => k + 1)
      .filter((i) => ![29, 5, 17].includes(i))
      .map((i) => `Medicine ${String(i).padStart(2, "0")}`);
    expect(cardsShown()).toEqual(["Medicine 29", "Medicine 05", "Medicine 17", ...rest.slice(0, 21)]);

    // A search lists every match, beyond the 24.
    searchMedicines("medicine");
    await waitFor(() => expect(cardsShown().length).toBe(30));
    searchMedicines("");
    await waitFor(() => expect(cardsShown().length).toBe(24));
    cleanup();

    // The counter's own number: 2 shows only the two oldest pinned products.
    render(<SaleScreen api={api} medicinesOnScreen={2} />);
    await waitFor(() => expect(cardsShown().length).toBeGreaterThan(0));
    expect(cardsShown()).toEqual(["Medicine 29", "Medicine 05"]);

    // A search still lists all its matches: Medicine 10 to 19.
    searchMedicines("Medicine 1");
    await waitFor(() => expect(cardsShown().length).toBe(10));
    expect([...cardsShown()].sort()).toEqual(Array.from({ length: 10 }, (_, k) => `Medicine 1${k}`));

    // A medicine found by search can be sold even though it is not on the panel.
    fireEvent.click(screen.getByRole("button", { name: /medicine 13/i }));
    await act(async () => {});
    expect(screen.getByRole("group", { name: /medicine 13/i })).toBeTruthy();

    // Fewer products than the number: all of them.
    cleanup();
    const few = panelCatalog(3, []);
    render(<SaleScreen api={{ ...counterApi(), catalog: vi.fn(async () => few) }} />);
    await waitFor(() => expect(cardsShown()).toEqual(["Medicine 01", "Medicine 02", "Medicine 03"]));
  });

  it("test_ACC_4_split_payment_change_from_cash_part_only", async () => {
    // Q-151 (owner, 2026-12-14): with split payments Received is not used; payments above the
    // bill are change, given back out of the cash payment. A Rs 585.00 bill.
    const bill = [{ pack_id: 41, product_id: 51, name: "Augmentin 625mg", gtin: null, pack_units: 1, pack_price_paisa: 58500 }];
    const api = { ...counterApi(), catalog: vi.fn(async () => bill) };
    render(<SaleScreen api={api} />);
    await addProduct(/augmentin/i);
    expect(total()).toBe("58500");

    // Card first, JazzCash Rs 300 and cash Rs 500 added: Rs 800 for Rs 585, change Rs 215.
    chooseMethod(/^card$/i);
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "CARD-1" } });
    addSplitPayment(2, "jazzcash", "300", "JC-1");
    addSplitPayment(3, "cash", "500");
    // Received stays on screen, 0 and disabled (Q-153).
    expect((screen.getByLabelText(/^received/i) as HTMLInputElement).disabled).toBe(true);
    expect((screen.getByLabelText(/^received/i) as HTMLInputElement).value).toBe("0");
    await waitFor(() => expect(changeShown()).toBe("21500"));

    // The card takes nothing; the cash tender is what the shop keeps (Rs 500 less Rs 215).
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).tenders).toEqual([
      { method: "jazzcash", amount_paisa: 30000, reference: "JC-1" },
      { method: "cash", amount_paisa: 28500 },
    ]);
    for (const n of numbersIn(lastDraft(api))) expect(Number.isInteger(n)).toBe(true);
    cleanup();

    // Q-153: cash first and cash added (Rs 100) with card Rs 400: cash takes the rest (Rs 85),
    // and the two cash amounts go out as one cash payment of Rs 185.
    const again = { ...counterApi(), catalog: vi.fn(async () => bill) };
    render(<SaleScreen api={again} />);
    await addProduct(/augmentin/i);
    chooseMethod(/^cash$/i);
    addSplitPayment(2, "card", "400", "CARD-2");
    addSplitPayment(3, "cash", "100");
    await pay();
    expect(again.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(again).tenders).toEqual([
      { method: "cash", amount_paisa: 18500 },
      { method: "card", amount_paisa: 40000, reference: "CARD-2" },
    ]);
  });
});

// ACC-4 (Q-141, 2026-12-14): split payment controls.
// - Each added payment ("Payment n" group) has a "Remove payment" button; removing it gives its
//   amount back to the first method (which takes the rest of the total).
// - Each method appears once on a bill: in every added payment's "Method" select, the option of
//   a method already used (by the first method or another added payment) is disabled.
// - Q-151 (owner, 2026-12-14) replaces the refusal of payments that reach or pass the bill:
//   with split payments Received is not used, payments above the bill are change (data-testid
//   "change") given back out of the cash payment, and refused when no cash payment covers it.

/** A Rs 585.00 bill on the screen. */
async function bill585() {
  const bill = [{ pack_id: 41, product_id: 51, name: "Augmentin 625mg", gtin: null, pack_units: 1, pack_price_paisa: 58500 }];
  const api = { ...counterApi(), catalog: vi.fn(async () => bill) };
  render(<SaleScreen api={api} />);
  await addProduct(/augmentin/i);
  expect(total()).toBe("58500");
  return api;
}

function methodOption(n: number, label: RegExp): HTMLOptionElement {
  return within(within(splitPayment(n)).getByLabelText(/^method/i)).getByRole("option", { name: label }) as HTMLOptionElement;
}

describe("SaleScreen split payment controls (Q-141)", () => {
  it("test_ACC_4_split_payment_can_be_removed", async () => {
    const api = await bill585();
    chooseMethod(/^cash$/i);
    addSplitPayment(2, "card", "400", "CARD-1");
    // Split payments do not use Received (Q-151); no change on Rs 585 paid exactly.
    // Received stays on screen, 0 and disabled (Q-153).
    expect((screen.getByLabelText(/^received/i) as HTMLInputElement).disabled).toBe(true);
    expect((screen.getByLabelText(/^received/i) as HTMLInputElement).value).toBe("0");
    await waitFor(() => expect(changeShown()).toBe("0"));

    fireEvent.click(within(splitPayment(2)).getByRole("button", { name: /remove payment/i }));
    await act(async () => {});
    expect(screen.queryByRole("group", { name: /^payment 2$/i })).toBeNull();

    // The Rs 400 goes back to cash: change from Rs 1000 on Rs 585 is Rs 415.
    typeReceived("1000");
    await waitFor(() => expect(changeShown()).toBe("41500"));
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).tenders).toEqual([{ method: "cash", amount_paisa: 58500 }]);
  });

  it("test_ACC_4_split_payment_method_used_once", async () => {
    await bill585();

    // Cash first: cash can still be added (Q-153), card is free.
    chooseMethod(/^cash$/i);
    addSplitPayment(2, "card", "100", "CARD-2");
    expect(methodOption(2, /^cash$/i).disabled).toBe(false);
    expect(methodOption(2, /^card$/i).disabled).toBe(false);

    // A third payment: not card (payment 2); cash still allowed (Q-153).
    addSplitPayment(3, "jazzcash", "100", "JC-3");
    expect(methodOption(3, /^cash$/i).disabled).toBe(false);
    expect(methodOption(3, /^card$/i).disabled).toBe(true);
    expect(methodOption(3, /^jazzcash$/i).disabled).toBe(false);
    expect(methodOption(3, /^easypaisa$/i).disabled).toBe(false);
    // Payment 2 cannot take JazzCash, used by payment 3.
    expect(methodOption(2, /^jazzcash$/i).disabled).toBe(true);
    cleanup();

    // A transfer first: its provider is the used method.
    await bill585();
    chooseMethod(/^transfer$/i);
    fireEvent.click(within(screen.getByRole("group", { name: /transfer by/i })).getByRole("button", { name: /easypaisa/i }));
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "EP-4" } });
    addSplitPayment(2, "cash", "100");
    expect(methodOption(2, /^easypaisa$/i).disabled).toBe(true);
    expect(methodOption(2, /^jazzcash$/i).disabled).toBe(false);
    expect(methodOption(2, /^cash$/i).disabled).toBe(false);
  });

  it("test_ACC_4_split_payments_above_bill_give_change_from_cash_only", async () => {
    // Q-151: Rs 585 bill, cash first, card Rs 700 added. The Rs 115 above the bill could only
    // come back as cash, but no cash was paid: refused, nothing sent.
    let api = await bill585();
    chooseMethod(/^cash$/i);
    addSplitPayment(2, "card", "700", "CARD-7");
    await pay();
    expect(api.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert").textContent).toMatch(/only be given from a cash payment/i);
    cleanup();

    // Exactly the total goes through: the first method takes nothing.
    api = await bill585();
    chooseMethod(/^cash$/i);
    addSplitPayment(2, "card", "585", "CARD-8");
    await waitFor(() => expect(changeShown()).toBe("0"));
    await pay();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(api).tenders).toEqual([{ method: "card", amount_paisa: 58500, reference: "CARD-8" }]);
  });
});

// Q-143 (owner, 2026-12-14).
// - SYN-2: after the shell confirms the save, the counter goes straight to a new bill: no "Next
//   customer" button, no bill lines, total 0, a walk-in customer, ready for the next product. The
//   saved bill's receipt number shows in a short toast with role="status".
// - ACC-4: an added payment is removed with an icon button labelled "Remove payment" (accessible
//   name from aria-label or title, no "Remove" text shown) beside its Amount field: the button's
//   parent element holds the "Amount" field too.
describe("SaleScreen (Q-143)", () => {
  it("test_SYN_2_sale_saved_shows_toast_and_starts_new_bill", async () => {
    const api = counterApi();
    render(<SaleScreen api={api} />);
    await addProduct(/panadol/i);
    await pickCustomer("Imran", /imran ali/i);
    await payByCard("CARD-9");
    expect(api.completeSale).toHaveBeenCalledTimes(1);

    // The receipt number in a toast; no "Next customer" button.
    await waitFor(() =>
      expect(screen.getAllByRole("status").some((s) => /B2-W3-E2-000001/.test(s.textContent ?? ""))).toBe(true),
    );
    expect(screen.queryByRole("button", { name: /next customer/i })).toBeNull();

    // The new bill is empty, for a walk-in customer, and ready.
    expect(screen.queryByRole("group", { name: /panadol/i })).toBeNull();
    expect(total()).toBe("0");
    expect(screen.getAllByText(/walk-in/i).length).toBeGreaterThan(0);
    expect(screen.queryByText(/imran ali/i)).toBeNull();

    await addProduct(/brufen/i);
    chooseMethod(/^card$/i); // exact: only a cash payment rounds (Q-268)
    expect(total()).toBe("999");
    await payByCard("CARD-10");
    expect(api.completeSale).toHaveBeenCalledTimes(2);
    expect(lastDraft(api).lines).toEqual([{ pack_id: 22, quantity_base_units: 1 }]);
    expect(lastDraft(api).customer ?? null).toBeNull();
  });

  it("test_ACC_4_split_payment_remove_icon_beside_amount", async () => {
    await bill585();
    chooseMethod(/^cash$/i);
    addSplitPayment(2, "card", "100", "CARD-11");

    const group = within(splitPayment(2));
    const remove = group.getByRole("button", { name: /remove payment/i });
    const amount = group.getByLabelText(/^amount/i);
    expect(remove.textContent ?? "").not.toMatch(/remove/i);
    expect(remove.parentElement?.contains(amount)).toBe(true);
  });
});
