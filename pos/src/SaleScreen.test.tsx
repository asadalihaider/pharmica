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
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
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
});
