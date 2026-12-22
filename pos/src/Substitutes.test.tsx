// Slice 24: substitutes by salt at the counter (SAF-3, PRM-3; Q-249 to Q-252).
//
// The shell enforces the confirmation (its Rust tests cover that). The screen:
// - finds medicines by their `salt` as well as their name; one found by its salt is added as usual;
// - shows "Substitutes" on a card when another product has the same `substitute_concept_id`. The dialog
//   lists `api.substitutes(product_id)`; choosing one asks a user with the QP role for their PIN, or for
//   one tap when that QP is signed in (`cashierUserId`), and calls
//   `api.confirmSubstitute(requestedId, productId, userId, pin | null)`;
// - adds the brand on its own line, marked "In place of ...", sent with `substitution`: the confirmation;
// - shows who dispensed while such a line is on the bill.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

afterEach(cleanup);

const pack = (id: number, name: string, salt: string | null, concept: number | null, more = {}) => ({
  pack_id: id + 100,
  product_id: id,
  name,
  gtin: null,
  pack_units: 1,
  pack_price_paisa: 100 * id,
  capture_level: "none",
  salt,
  substitute_concept_id: concept,
  ...more,
});

const catalog = [
  pack(11, "Calpol", "paracetamol 500mg", 501),
  pack(12, "Panadol", "paracetamol 500mg", 501),
  pack(13, "Paracetamol DS syrup", "paracetamol 250mg/5ml", 502),
  pack(14, "Augmentin", "amoxicillin, clavulanic acid 500mg/125mg", 503),
  pack(15, "Tonic", null, null),
  pack(16, "Disprol", "paracetamol 500mg", 501, { batch_question: true }),
];

const saved = { receipt_number: "B2-W3-E2-000001", printed: true };
const CASHIER = { user_id: 5, name: "Sana", role: "cashier" };
const QP = { user_id: 9, name: "Imran", role: "qp" };

function api(users = [CASHIER, { user_id: 8, name: "Bilal", role: "manager" }, QP]) {
  return {
    catalog: vi.fn(async () => catalog),
    completeSale: vi.fn(async (_sale: unknown) => saved),
    batchesForPick: vi.fn(async (_productId: number) => [{ batch_id: 1, number: "D-1", expiry: "2028-06-30", printed_mrp_paisa: 100, expired: false, expiring: false }]),
    cashiers: vi.fn(async () => users),
    confirmDispenser: vi.fn(async (_userId: number, _pin: string) => undefined),
    substitutes: vi.fn(async (_productId: number) => [
      { product_id: 16, name: "Disprol", stock: 40 },
      { product_id: 11, name: "Calpol", stock: null },
    ]),
    confirmSubstitute: vi.fn(async (_requested: number, _product: number, _userId: number, _pin: string | null) => "confirmation-1"),
  };
}

type Api = ReturnType<typeof api>;

const settle = () => act(async () => {});
const click = async (name: RegExp, inside: HTMLElement = document.body) => {
  fireEvent.click(within(inside).getByRole("button", { name }));
  await settle();
};
const search = (text: string) => fireEvent.change(screen.getByLabelText(/scan a barcode or search/i), { target: { value: text } });
const cards = () => Array.from(document.querySelectorAll(".product-card")).map((c) => c.getAttribute("data-name"));
const dialog = () => screen.getByRole("dialog", { name: /substitutes for panadol/i });
const pay = () => click(/^pay(?!ment)/i);
const sent = (a: Api) => a.completeSale.mock.calls[0][0] as Record<string, unknown> & { lines: Record<string, unknown>[] };

async function open(a: Api, cashierUserId = 5, more = {}) {
  render(<SaleScreen api={a} cashierUserId={cashierUserId} {...more} />);
  await settle();
}

/** Opens Panadol's substitutes, chooses one and confirms it as the QP with a PIN. */
async function substitute(name: RegExp) {
  await click(/^substitutes for panadol$/i);
  await click(name, dialog());
  fireEvent.change(within(dialog()).getByLabelText(/^pin$/i), { target: { value: "1357" } });
  await click(/^confirm$/i, dialog());
}

describe("slice 24: substitutes by salt", () => {
  it("test_SAF_3_search_by_salt_adds_without_a_confirmation", async () => {
    const a = api();
    await open(a);
    search("clavulanic amox");
    expect(cards(), "the words in any order").toEqual(["Augmentin"]);
    fireEvent.keyDown(screen.getByLabelText(/scan a barcode or search/i), { key: "Enter" });
    await settle();
    await pay();
    expect(a.confirmSubstitute).not.toHaveBeenCalled();
    expect(sent(a).lines).toEqual([{ pack_id: 114, quantity_base_units: 1 }]);
    expect(sent(a)).not.toHaveProperty("dispensed_by_user_id");
  });

  it("test_SAF_3_name_matches_come_before_salt_matches", async () => {
    await open(api());
    search("paracetamol");
    expect(cards()).toEqual(["Paracetamol DS syrup", "Calpol", "Panadol", "Disprol"]);
    search("paracetamol 500");
    expect(cards()).toEqual(["Calpol", "Panadol", "Disprol"]);
  });

  it("test_SAF_3_substitutes_button_only_where_there_are_any", async () => {
    await open(api());
    const names = screen.getAllByRole("button", { name: /^substitutes for/i }).map((b) => b.getAttribute("aria-label"));
    expect(names).toEqual(["Substitutes for Calpol", "Substitutes for Panadol", "Substitutes for Disprol"]);
  });

  it("test_SAF_3_substitute_added_only_after_the_qp_confirms", async () => {
    const a = api();
    await open(a);
    await click(/^substitutes for panadol$/i);
    expect(a.substitutes).toHaveBeenCalledWith(12);
    expect(dialog().textContent).toMatch(/paracetamol 500mg/);
    expect(within(dialog()).getByRole("button", { name: /disprol/i }).textContent).toMatch(/40 in stock/i);
    expect(within(dialog()).getByRole("button", { name: /calpol/i }).textContent).toMatch(/stock not known/i);
    expect(within(dialog()).queryByRole("button", { name: /^confirm$/i }), "nothing chosen yet").toBeNull();

    await click(/calpol/i, dialog());
    // Only a QP can be picked (Q-251).
    expect(within(dialog()).getAllByRole("option").map((o) => o.textContent)).toEqual(["Imran"]);
    const pin = within(dialog()).getByLabelText(/^pin$/i) as HTMLInputElement;
    fireEvent.change(pin, { target: { value: "0000" } });
    a.confirmSubstitute.mockRejectedValueOnce(new Error("wrong cashier or PIN"));
    await click(/^confirm$/i, dialog());
    expect(within(dialog()).getByRole("alert").textContent).toMatch(/pin/i);
    expect(pin.value).toBe("");
    expect(screen.queryByRole("group", { name: "Calpol" }), "not on the bill").toBeNull();

    fireEvent.change(pin, { target: { value: "1357" } });
    await click(/^confirm$/i, dialog());
    expect(a.confirmSubstitute).toHaveBeenLastCalledWith(12, 11, 9, "1357");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(screen.getByRole("group", { name: "Calpol" }).textContent).toMatch(/in place of panadol/i);
    await pay();
    expect(sent(a).lines).toEqual([{ pack_id: 111, quantity_base_units: 1, substitution: "confirmation-1" }]);
  });

  it("test_SAF_3_signed_in_qp_confirms_with_one_tap", async () => {
    const a = api();
    await open(a, 9);
    await click(/^substitutes for panadol$/i);
    await click(/calpol/i, dialog());
    expect(within(dialog()).queryByLabelText(/^pin$/i)).toBeNull();
    await click(/^confirm$/i, dialog());
    expect(a.confirmSubstitute).toHaveBeenCalledWith(12, 11, 9, null);
    expect(screen.getByRole("group", { name: "Calpol" })).toBeTruthy();
  });

  it("test_SAF_3_no_qp_no_substitute", async () => {
    const a = api([CASHIER]);
    await open(a);
    await click(/^substitutes for panadol$/i);
    await click(/calpol/i, dialog());
    expect(dialog().textContent).toMatch(/no qualified person/i);
    expect(within(dialog()).queryByRole("button", { name: /^confirm$/i })).toBeNull();
  });

  it("test_SAF_3_substitute_is_its_own_line", async () => {
    const a = api();
    await open(a);
    await click(/^[^s].*calpol/i);
    await substitute(/calpol/i);
    expect(screen.getAllByRole("group", { name: "Calpol" })).toHaveLength(2);
    await pay();
    expect(sent(a).lines).toEqual([
      { pack_id: 111, quantity_base_units: 1 },
      { pack_id: 111, quantity_base_units: 1, substitution: "confirmation-1" },
    ]);
  });

  it("test_SAF_3_substitute_with_a_batch_question_keeps_its_confirmation", async () => {
    const a = api();
    await open(a);
    await substitute(/disprol/i);
    await click(/D-1/, screen.getByRole("dialog"));
    await pay();
    expect(sent(a).lines).toEqual([{ pack_id: 116, quantity_base_units: 1, batch: { kind: "picked", batch_id: 1 }, substitution: "confirmation-1" }]);
  });

  it("test_SAF_3_no_substitutes_during_an_exchange", async () => {
    const exchange = { receipt_number: "B2-W3-E2-000009", credit_paisa: 0, lines: [{ original_line_id: "x", quantity_base_units: 1 }] };
    const a = api();
    await open(a, 5, { exchange });
    expect(screen.queryByRole("button", { name: /^substitutes for/i })).toBeNull();
  });

  it("test_PRM_3_substitute_shows_who_dispensed", async () => {
    const a = api();
    await open(a);
    expect(screen.queryByText(/dispensed by/i)).toBeNull();
    await substitute(/calpol/i);
    expect(screen.getByText(/dispensed by you/i)).toBeTruthy();
    await click(/change who dispensed/i);
    const who = screen.getByRole("dialog", { name: /who dispensed/i });
    fireEvent.change(within(who).getByRole("combobox"), { target: { value: "9" } });
    fireEvent.change(within(who).getByLabelText(/^pin$/i), { target: { value: "1357" } });
    await click(/^confirm$/i, who);
    await pay();
    expect(sent(a).dispensed_by_user_id).toBe(9);
  });
});
