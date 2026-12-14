// Slice 10: one customer per phone and a name on the bill (ACC-1; Q-128, Q-149, Q-150), on the
// customer picker of the sale screen as designed (docs/design/pos/Main.dc.html, "Customer" dialog).
//
// SaleScreen and its api as in SaleScreen.test.tsx. New here:
// - Search (Q-150): when what is typed in "Phone number or name" has digits, it is a phone search:
//   nothing is listed until it has at least 4 digits, and then the customers whose phone contains
//   those digits (spaces and dashes typed are ignored). Otherwise it is a name search: nothing is
//   listed until at least 2 letters are typed. The shell's search_customers (api.searchCustomers)
//   does the looking up; the fake below answers for any query, so the picker itself must hold
//   back below the thresholds.
// - Each result row (a button named with the customer's name) shows the initial, the name, and
//   "<phone> · khata Rs X" (X: the khata balance).
// - A new customer is offered only when the phone search finds no one for a mobile number of 11
//   digits starting 03 (Q-152; at 10 digits or more in another format the format is asked for):
//   "No customer with this phone. Add them as new:", the "New customer's name" field, "A new
//   customer starts with no udhaar limit until a manager sets one." and the button "Save and use".
//   A known phone is never created again: the picker shows the existing customer (Q-128).
// - Picking a customer shows "Name on this bill" (a text field, prefilled with the customer's
//   name), the hint "Change it when a family member buys on this account. The bill still goes on
//   <name>'s khata." and the button "Use customer".
// - The sale's draft carries `bill_name`: what was typed there, or the customer's name when left
//   blank (sale.schema.json bill_name, at most 80 characters); a walk-in bill carries none. The
//   customer chip shows the bill name and "CUSTOMER · <phone>". The shell prints it on the
//   receipt (tests/customers_by_phone.rs).
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

type Completed = { receipt_number: string; printed: boolean };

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
  bill_name?: string;
};

const catalog = [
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

const sara: Summary = {
  customer: { kind: "existing", customer_id: 43 },
  name: "Sara Ahmed",
  phone: "03214567890",
  limit_paisa: 500_000,
  balance_paisa: 0,
  credit_remaining_paisa: 500_000,
};

const bilal: Summary = {
  customer: { kind: "existing", customer_id: 44 },
  name: "Bilal Traders",
  phone: "03001239876",
  limit_paisa: 2_000_000,
  balance_paisa: 1_210_000,
  credit_remaining_paisa: 790_000,
};

/** As the shell's search: by phone digits when the query has digits, else by name; never empty-handed by itself. */
function fakeSearch(customers: Summary[]) {
  return vi.fn(async (query: string) => {
    const digits = query.replace(/\D/g, "");
    return customers.filter((c) =>
      digits !== "" ? (c.phone ?? "").includes(digits) : c.name.toLowerCase().includes(query.trim().toLowerCase()),
    );
  });
}

function api(customers: Summary[] = [imran, sara, bilal]) {
  return {
    catalog: vi.fn(async () => catalog),
    completeSale: vi.fn(async (_sale: Draft): Promise<Completed> => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    searchCustomers: fakeSearch(customers),
    createCustomer: vi.fn(async (name: string, phone: string): Promise<Summary> => ({
      customer: { kind: "new", client_uuid: "0190a6f0-2222-7000-8000-000000000001", name, phone },
      name,
      phone,
      limit_paisa: 0,
      balance_paisa: 0,
      credit_remaining_paisa: 0,
    })),
  };
}

afterEach(cleanup);

/** Long enough for the picker's debounced search to have run and rendered. */
async function settle() {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 400));
  });
}

async function openPicker(): Promise<HTMLElement> {
  fireEvent.click(screen.getByRole("button", { name: /add customer/i }));
  return screen.findByRole("dialog", { name: /customer/i });
}

async function typeInPicker(picker: HTMLElement, text: string) {
  fireEvent.change(within(picker).getByLabelText(/phone number or name/i), { target: { value: text } });
  await settle();
}

/** The result rows in the picker, by the customer names they show. */
function resultNames(picker: HTMLElement): string[] {
  return [imran, sara, bilal].map((c) => c.name).filter((n) => within(picker).queryByRole("button", { name: new RegExp(n, "i") }) !== null);
}

function lastDraft(a: { completeSale: { mock: { calls: unknown[][] } } }): Draft {
  const calls = a.completeSale.mock.calls;
  return calls[calls.length - 1][0] as Draft;
}

async function payByCard(reference: string) {
  fireEvent.click(within(screen.getByRole("group", { name: /payment method/i })).getByRole("button", { name: /^card$/i }));
  fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: reference } });
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

async function ready(a: ReturnType<typeof api>) {
  render(<SaleScreen api={a} />);
  await screen.findByRole("button", { name: /panadol/i });
}

describe("Customer picker by phone (slice 10)", () => {
  it("test_ACC_1_picker_searches_by_phone_from_four_digits", async () => {
    const a = api();
    await ready(a);
    const picker = await openPicker();

    // The design's picker.
    expect(within(picker).getByText("Search by phone number. One phone is one khata account.")).toBeTruthy();
    expect((within(picker).getByLabelText(/phone number or name/i) as HTMLInputElement).placeholder).toBe("Phone number, e.g. 0300 1234567");

    // Three digits: nothing listed yet, though the shell would match.
    await typeInPicker(picker, "030");
    expect(resultNames(picker)).toEqual([]);

    // Four digits: every customer whose phone contains them.
    await typeInPicker(picker, "0300");
    await waitFor(() => expect(resultNames(picker)).toEqual(["Imran Ali", "Bilal Traders"]));

    // Digits anywhere in the number, with spaces typed: contained, not only at the start.
    await typeInPicker(picker, "4567 890");
    await waitFor(() => expect(resultNames(picker)).toEqual(["Sara Ahmed"]));
    await typeInPicker(picker, "0300 123");
    await waitFor(() => expect(resultNames(picker)).toEqual(["Imran Ali", "Bilal Traders"]));

    // A row: the initial, the name, and "phone · khata Rs X".
    const row = within(picker).getByRole("button", { name: /imran ali/i });
    expect(row.textContent).toContain("Imran Ali");
    expect(within(row).getByText("I")).toBeTruthy();
    expect(row.textContent).toMatch(/0300\s?1234567\s·\skhata Rs 2,?450\.00/);
  });

  it("test_ACC_1_picker_searches_by_name_from_two_letters", async () => {
    const a = api();
    await ready(a);
    const picker = await openPicker();

    // One letter: nothing, though "a" is in every name.
    await typeInPicker(picker, "a");
    expect(resultNames(picker)).toEqual([]);

    // Two letters: names containing them, case-insensitively.
    await typeInPicker(picker, "sA");
    await waitFor(() => expect(resultNames(picker)).toEqual(["Sara Ahmed"]));
    await typeInPicker(picker, "ra");
    await waitFor(() => expect(resultNames(picker)).toEqual(["Imran Ali", "Sara Ahmed", "Bilal Traders"]));

    // A name search never offers a new customer: a new customer needs a phone.
    await typeInPicker(picker, "Zainab");
    expect(resultNames(picker)).toEqual([]);
    expect(within(picker).queryByText(/no customer with this phone/i)).toBeNull();
    expect(within(picker).queryByRole("button", { name: /save and use/i })).toBeNull();
  });

  it("test_ACC_1_picker_offers_new_customer_only_from_ten_digits", async () => {
    const a = api();
    await ready(a);
    const picker = await openPicker();

    // Nine digits with no match: not yet a phone number, nothing offered.
    await typeInPicker(picker, "033355500");
    expect(within(picker).queryByText(/no customer with this phone/i)).toBeNull();
    expect(within(picker).queryByLabelText(/new customer's name/i)).toBeNull();
    expect(within(picker).queryByRole("button", { name: /save and use/i })).toBeNull();

    // Ten digits with no match: not a mobile number (Q-152), so the format is asked for instead.
    await typeInPicker(picker, "0333555000");
    expect(await within(picker).findByRole("alert")).toBeTruthy();
    expect(within(picker).getByRole("alert").textContent).toMatch(/11 digits starting with 03/);
    expect(within(picker).queryByRole("button", { name: /save and use/i })).toBeNull();
    await typeInPicker(picker, "1333555000");
    expect(within(picker).queryByRole("button", { name: /save and use/i })).toBeNull();

    // A mobile number, 11 digits starting 03, with no match: add them as new.
    await typeInPicker(picker, "03335550001");
    expect(await within(picker).findByText("No customer with this phone. Add them as new:")).toBeTruthy();
    expect(within(picker).getByLabelText(/new customer's name/i)).toBeTruthy();
    expect(within(picker).getByText("A new customer starts with no udhaar limit until a manager sets one.")).toBeTruthy();
    expect(within(picker).getByRole("button", { name: /^save and use$/i })).toBeTruthy();
    expect(within(picker).queryByRole("button", { name: /^use customer$/i })).toBeNull();

    // Saved and used: created with that phone, and on the bill.
    fireEvent.change(within(picker).getByLabelText(/new customer's name/i), { target: { value: "Zainab Malik" } });
    fireEvent.click(within(picker).getByRole("button", { name: /^save and use$/i }));
    await waitFor(() => expect(a.createCustomer).toHaveBeenCalledTimes(1));
    expect(a.createCustomer.mock.calls[0][0]).toBe("Zainab Malik");
    expect(a.createCustomer.mock.calls[0][1].replace(/\D/g, "")).toBe("03335550001");
    await waitFor(() => expect(screen.queryByRole("dialog", { name: /customer/i })).toBeNull());
    expect(screen.getAllByText(/zainab malik/i).length).toBeGreaterThan(0);

    // Ten digits that match someone: no new customer offered.
    const again = await openPicker();
    await typeInPicker(again, "0321456789");
    await waitFor(() => expect(resultNames(again)).toEqual(["Sara Ahmed"]));
    expect(within(again).queryByText(/no customer with this phone/i)).toBeNull();
    expect(within(again).queryByRole("button", { name: /save and use/i })).toBeNull();
  });

  it("test_ACC_1_picked_customer_shows_name_on_this_bill_prefilled", async () => {
    const a = api();
    await ready(a);
    const picker = await openPicker();
    await typeInPicker(picker, "0300 1234567");

    // Before a pick there is no bill name.
    expect(within(picker).queryByLabelText(/name on this bill/i)).toBeNull();

    fireEvent.click(await within(picker).findByRole("button", { name: /imran ali/i }));
    const billName = within(picker).getByLabelText("Name on this bill") as HTMLInputElement;
    expect(billName.value).toBe("Imran Ali");
    expect(within(picker).getByText("Change it when a family member buys on this account. The bill still goes on Imran Ali's khata.")).toBeTruthy();
    expect(within(picker).getByRole("button", { name: /^use customer$/i })).toBeTruthy();

    // Picking someone else refills it.
    await typeInPicker(picker, "0300");
    fireEvent.click(await within(picker).findByRole("button", { name: /bilal traders/i }));
    expect((within(picker).getByLabelText("Name on this bill") as HTMLInputElement).value).toBe("Bilal Traders");
    expect(within(picker).getByText(/the bill still goes on bilal traders's khata\./i)).toBeTruthy();

    // The other buttons of the design.
    expect(within(picker).getByRole("button", { name: /walk-in customer/i })).toBeTruthy();
    expect(within(picker).getByRole("button", { name: /^cancel$/i })).toBeTruthy();
  });

  it("test_ACC_1_bill_name_sent_on_sale_and_printed_on_receipt", async () => {
    const a = api();
    await ready(a);

    // A daughter buys on Imran's khata: her name goes on the bill.
    let picker = await openPicker();
    await typeInPicker(picker, "03001234567");
    fireEvent.click(await within(picker).findByRole("button", { name: /imran ali/i }));
    fireEvent.change(within(picker).getByLabelText("Name on this bill"), { target: { value: "  Nadia Imran " } });
    fireEvent.click(within(picker).getByRole("button", { name: /^use customer$/i }));
    await act(async () => {});

    // The chip shows the bill name and "CUSTOMER · phone".
    expect(screen.getAllByText("Nadia Imran").length).toBeGreaterThan(0);
    expect(screen.getAllByText(/^CUSTOMER · 0300\s?1234567$/).length).toBeGreaterThan(0);

    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    await payByCard("CARD-1");
    expect(a.completeSale).toHaveBeenCalledTimes(1);
    let draft = lastDraft(a);
    expect(draft.customer).toEqual({ kind: "existing", customer_id: 42 });
    expect(draft.bill_name).toBe("Nadia Imran");

    // Left blank: the customer's own name.
    picker = await openPicker();
    await typeInPicker(picker, "03001234567");
    fireEvent.click(await within(picker).findByRole("button", { name: /imran ali/i }));
    fireEvent.change(within(picker).getByLabelText("Name on this bill"), { target: { value: "   " } });
    fireEvent.click(within(picker).getByRole("button", { name: /^use customer$/i }));
    await act(async () => {});
    expect(screen.getAllByText("Imran Ali").length).toBeGreaterThan(0);
    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    await payByCard("CARD-2");
    draft = lastDraft(a);
    expect(draft.customer).toEqual({ kind: "existing", customer_id: 42 });
    expect(draft.bill_name ?? "Imran Ali").toBe("Imran Ali");

    // A walk-in bill carries no bill name.
    fireEvent.click(await screen.findByRole("button", { name: /brufen/i }));
    await payByCard("CARD-3");
    draft = lastDraft(a);
    expect(draft.customer ?? null).toBeNull();
    expect(draft.bill_name ?? null).toBeNull();
  });

  it("test_ACC_1_new_customer_with_known_phone_uses_existing_customer", async () => {
    const a = api();
    await ready(a);

    // The full number typed with spaces and dashes finds the customer who has it: the picker
    // offers that customer, not a new one.
    const picker = await openPicker();
    await typeInPicker(picker, "0300-123 4567");
    await waitFor(() => expect(resultNames(picker)).toEqual(["Imran Ali"]));
    expect(within(picker).queryByText(/no customer with this phone/i)).toBeNull();
    expect(within(picker).queryByLabelText(/new customer's name/i)).toBeNull();
    expect(within(picker).queryByRole("button", { name: /save and use/i })).toBeNull();

    fireEvent.click(within(picker).getByRole("button", { name: /imran ali/i }));
    fireEvent.click(within(picker).getByRole("button", { name: /^use customer$/i }));
    await act(async () => {});
    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    await payByCard("CARD-1");

    expect(a.createCustomer).not.toHaveBeenCalled();
    expect(lastDraft(a).customer).toEqual({ kind: "existing", customer_id: 42 });
  });
});
