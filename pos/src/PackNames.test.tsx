// Slice 10: pack and unit names on the counter (CAT-1; Q-146, Q-147, Q-149), as designed
// (docs/design/pos/Main.dc.html: "Strip of 10" on cards, "Tablet / Strip / Box" in the Sell by
// switch, "= 20 tablets" in the line detail).
//
// - CatalogPack (the shell's catalog) gains `pack_name` (string or null): the catalogue pack name
//   from /sync/state (PackItem.pack_name), for example "Strip", "Box", "Bottle".
// - The unit word comes from the product's `form` (the linked concept's dosage form) through a
//   fixed map in `./units` (Q-149), case-insensitive:
//     tablet → Tablet, capsule → Capsule, syrup / suspension / drops → ml, sachet → Sachet,
//     inhaler → Inhaler, anything else (or no form: an unlinked product) → Unit.
//   Plurals add "s", except ml. `./units` exports
//     unitWord(form: string | null | undefined): string         e.g. "Tablet", "ml", "Unit"
//     unitWordPlural(form: string | null | undefined): string   e.g. "tablets", "ml", "units"
//   (the plural is lower case, as the line detail shows it).
// - A product card shows its first pack as "<pack name> of N" ("Strip of 10"), "Pack of N" when
//   the pack has no name, and "Each" for a single unit.
// - The Sell by switch: the single unit as the unit word ("Tablet"; "Unit" for an unlinked
//   product), each pack by its name ("Strip", "Box"), or "Pack of N" when it has none.
// - The line detail: "= N <plural unit word>" for a pack of more than one ("= 20 tablets",
//   "= 60 ml", "= 20 units"), and "Rs X each" for a single unit.
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

type Pack = {
  pack_id: number;
  product_id: number;
  name: string;
  gtin: string | null;
  pack_units: number;
  pack_price_paisa: number;
  form: string | null;
  pack_name: string | null;
  pinned_at: string | null;
};

const pack = (pack_id: number, product_id: number, name: string, form: string | null, pack_units: number, pack_price_paisa: number, pack_name: string | null): Pack => ({
  pack_id,
  product_id,
  name,
  gtin: null,
  pack_units,
  pack_price_paisa,
  form,
  pack_name,
  pinned_at: null,
});

const catalog: Pack[] = [
  // Augmentin: tablets in an unnamed pack of 6.
  pack(41, 14, "Augmentin 625mg", "tablet", 6, 9000, null),
  // Brufen syrup: a bottle of 60 ml.
  pack(22, 12, "Brufen syrup", "syrup", 60, 15000, "Bottle"),
  // Disprin: a tablet, a strip of 10 and a box of 100.
  pack(31, 13, "Disprin 300mg", "Tablet", 1, 300, null),
  pack(32, 13, "Disprin 300mg", "Tablet", 10, 2800, "Strip"),
  pack(33, 13, "Disprin 300mg", "Tablet", 100, 26000, "Box"),
  // Panadol: tablets in a strip of 10.
  pack(21, 11, "Panadol 500mg", "tablet", 10, 1000, "Strip"),
  // An unlinked cream sold in a pack of 20, no name, no form.
  pack(51, 15, "Skin cream", null, 20, 4000, null),
  // Ventolin: one inhaler.
  pack(61, 16, "Ventolin inhaler", "inhaler", 1, 65000, null),
];

function api() {
  return {
    catalog: vi.fn(async () => catalog),
    completeSale: vi.fn(async () => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
  };
}

afterEach(cleanup);

async function ready() {
  render(<SaleScreen api={api()} />);
  await screen.findByRole("button", { name: /panadol/i });
}

function card(name: RegExp): HTMLElement {
  return screen.getByRole("button", { name });
}

function line(name: RegExp): HTMLElement {
  return screen.getByRole("group", { name });
}

/** The labels of the line's Sell by buttons, in order. */
function sellBy(name: RegExp): string[] {
  return within(within(line(name)).getByRole("group", { name: /sell by/i }))
    .getAllByRole("button")
    .map((b) => (b.textContent ?? "").trim());
}

function chooseUnit(name: RegExp, label: string) {
  const buttons = within(within(line(name)).getByRole("group", { name: /sell by/i })).getAllByRole("button");
  const button = buttons.find((b) => (b.textContent ?? "").trim() === label);
  if (!button) throw new Error(`no "${label}" in Sell by: ${buttons.map((b) => b.textContent).join(", ")}`);
  fireEvent.click(button);
}

function typeQuantity(name: RegExp, quantity: string) {
  fireEvent.change(within(line(name)).getByLabelText(/quantity/i), { target: { value: quantity } });
}

describe("Pack and unit names (slice 10)", () => {
  it("test_CAT_1_card_shows_pack_name_of_n", async () => {
    await ready();

    expect(card(/panadol/i).textContent).toContain("Strip of 10");
    expect(card(/brufen/i).textContent).toContain("Bottle of 60");
    // A pack with no name keeps "Pack of N".
    expect(card(/augmentin/i).textContent).toContain("Pack of 6");
    expect(card(/skin cream/i).textContent).toContain("Pack of 20");
    // A single unit first: "Each".
    expect(card(/disprin/i).textContent).toContain("Each");
    expect(card(/ventolin/i).textContent).toContain("Each");
    expect(card(/panadol/i).textContent).not.toContain("Pack of");
  });

  it("test_CAT_1_sell_by_switch_uses_unit_word_and_pack_names", async () => {
    await ready();

    fireEvent.click(card(/disprin/i));
    fireEvent.click(card(/panadol/i));
    fireEvent.click(card(/augmentin/i));
    fireEvent.click(card(/brufen/i));
    fireEvent.click(card(/skin cream/i));
    await waitFor(() => expect(line(/skin cream/i)).toBeTruthy());

    expect(sellBy(/disprin/i)).toEqual(["Tablet", "Strip", "Box"]);
    // A product with no single-unit pack can still be sold loose, by its unit word.
    expect(sellBy(/panadol/i)).toEqual(["Tablet", "Strip"]);
    expect(sellBy(/augmentin/i)).toEqual(["Tablet", "Pack of 6"]);
    expect(sellBy(/brufen/i)).toEqual(["ml", "Bottle"]);
    // An unlinked product has no form: "Unit".
    expect(sellBy(/skin cream/i)).toEqual(["Unit", "Pack of 20"]);
  });

  it("test_CAT_1_line_detail_shows_base_units_in_unit_word", async () => {
    await ready();

    // 2 strips of 10 tablets.
    fireEvent.click(card(/panadol/i));
    typeQuantity(/panadol/i, "2");
    expect(line(/panadol/i).textContent).toContain("= 20 tablets");

    // A bottle of 60 ml: no "s" after ml.
    fireEvent.click(card(/brufen/i));
    expect(line(/brufen/i).textContent).toContain("= 60 ml");
    expect(line(/brufen/i).textContent).not.toContain("mls");

    // An unlinked product: units.
    fireEvent.click(card(/skin cream/i));
    expect(line(/skin cream/i).textContent).toContain("= 20 units");

    // A box of 100 Disprin, then a single tablet: "Rs X each".
    fireEvent.click(card(/disprin/i));
    chooseUnit(/disprin/i, "Box");
    expect(line(/disprin/i).textContent).toContain("= 100 tablets");
    chooseUnit(/disprin/i, "Tablet");
    expect(line(/disprin/i).textContent).toContain("Rs 3.00 each");
    expect(line(/disprin/i).textContent).not.toMatch(/=\s*\d/);

    // One inhaler.
    fireEvent.click(card(/ventolin/i));
    expect(line(/ventolin/i).textContent).toContain("Rs 650.00 each");
  });
});
