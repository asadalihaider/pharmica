// Slice 18: items not in the catalog at the counter (CAT-3, Q-214).
//
// Enter on a barcode (8 or more digits, or a GS1 code) that no synced pack has opens the dialog
// "New item" (role="dialog") with the barcode filled in and fields "Name" (optional with a
// barcode), "MRP per piece (Rs)" and "Quantity", and the button "Add to bill". The button "Item not
// in the catalog" opens the same dialog without a barcode: then the name is needed. A known
// barcode always adds its product. The item shows in the bill as a group named after it, marked
// "Not in catalog", and is sent as `provisional_lines` ({ scan_code?, name?, mrp_paisa,
// quantity_base_units }) after the catalog `lines`. The shell's refusal "name_only_cap: N" shows a
// role="alert" message containing "by name" and keeps the bill.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000 }];

afterEach(cleanup);

function api(completeSale = vi.fn(async (_sale: unknown) => ({ receipt_number: "B1-W1-E1-000001", printed: true }))) {
  return { catalog: vi.fn(async () => catalog), completeSale };
}

async function scan(code: string) {
  const search = await screen.findByLabelText(/scan a barcode or search medicines/i);
  fireEvent.change(search, { target: { value: code } });
  fireEvent.keyDown(search, { key: "Enter" });
  await act(async () => {});
}

function fillItem(fields: { name?: string; mrp: string; quantity?: string }) {
  const dialog = screen.getByRole("dialog", { name: /new item/i });
  if (fields.name !== undefined) fireEvent.change(within(dialog).getByLabelText(/^name/i), { target: { value: fields.name } });
  fireEvent.change(within(dialog).getByLabelText(/mrp per piece/i), { target: { value: fields.mrp } });
  if (fields.quantity !== undefined) fireEvent.change(within(dialog).getByLabelText(/^quantity/i), { target: { value: fields.quantity } });
  fireEvent.click(within(dialog).getByRole("button", { name: /add to bill/i }));
}

async function pay() {
  // An item not in the catalog needs the "Medicines checked" tap (RX-1, Q-234, slice 22b).
  const tap = screen.queryByRole("checkbox", { name: /medicines checked/i }) as HTMLInputElement | null;
  if (tap !== null && !tap.checked) fireEvent.click(tap);
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

describe("slice 18: items not in the catalog", () => {
  it("test_CAT_3_unknown_scan_offers_sell_as_new_item", async () => {
    const a = api();
    render(<SaleScreen api={a} />);

    await scan("8961234567890");
    const dialog = screen.getByRole("dialog", { name: /new item/i });
    expect(within(dialog).getByText("8961234567890")).toBeTruthy();
    fillItem({ mrp: "250", quantity: "2" });

    const row = screen.getByRole("group", { name: /8961234567890/ });
    expect(within(row).getByText(/not in catalog/i)).toBeTruthy();
    expect(screen.getByTestId("sale-total").getAttribute("data-paisa")).toBe("50000");
    await pay();

    const sent = a.completeSale.mock.calls[0][0] as { lines: unknown[]; provisional_lines: unknown[] };
    expect(sent.lines).toEqual([]);
    expect(sent.provisional_lines).toEqual([{ scan_code: "8961234567890", mrp_paisa: 25000, quantity_base_units: 2 }]);
  });

  it("test_CAT_3_item_not_in_catalog_needs_a_name", async () => {
    const a = api();
    render(<SaleScreen api={a} />);
    fireEvent.click(await screen.findByRole("button", { name: /item not in the catalog/i }));

    fillItem({ name: "  ", mrp: "120" });
    expect(screen.getByRole("dialog", { name: /new item/i }), "kept open without a name").toBeTruthy();
    expect(screen.queryByRole("group", { name: /desi/i })).toBeNull();

    fillItem({ name: "Desi ghutti", mrp: "120.50" });
    expect(screen.queryByRole("dialog", { name: /new item/i })).toBeNull();
    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    await pay();

    const sent = a.completeSale.mock.calls[0][0] as { lines: unknown[]; provisional_lines: unknown[] };
    expect(sent.lines).toEqual([{ pack_id: 21, quantity_base_units: 10 }]);
    expect(sent.provisional_lines).toEqual([{ name: "Desi ghutti", mrp_paisa: 12050, quantity_base_units: 1 }]);
  });

  it("test_CAT_3_known_scan_adds_the_product", async () => {
    const a = api();
    render(<SaleScreen api={a} />);

    await scan("08901234567890");

    expect(screen.queryByRole("dialog", { name: /new item/i })).toBeNull();
    expect(screen.getByRole("group", { name: /panadol/i })).toBeTruthy();
    await pay();
    expect((a.completeSale.mock.calls[0][0] as { provisional_lines?: unknown[] }).provisional_lines ?? []).toEqual([]);
  });

  it("test_CAT_3_cap_refusal_shown", async () => {
    const a = api(vi.fn(async () => {
      throw new Error("name_only_cap: 0");
    }));
    render(<SaleScreen api={a} />);
    fireEvent.click(await screen.findByRole("button", { name: /item not in the catalog/i }));
    fillItem({ name: "Desi ghutti", mrp: "120" });
    await pay();

    expect(screen.getByRole("alert").textContent).toMatch(/by name/i);
    expect(screen.getByRole("group", { name: /desi ghutti/i }), "the bill is kept").toBeTruthy();
  });
});
