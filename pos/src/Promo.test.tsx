// Slice 10: promo codes on the sale screen (PRM-2; Q-127, Q-129, Q-149, Q-150; sync-api.yaml
// PromoCodeItem; sale.schema.json promo_code), as designed (docs/design/pos/Main.dc.html: the
// promo box under Discount and the "Promo CODE" summary row).
//
// SaleScreen and its api as in SaleScreen.test.tsx. New here:
// - api.promoCodes(): Promise<PromoCode[]>, the promo codes the shell keeps from /sync/state
//   (PromoCodeItem: { id, code, percent_off, cap_paisa, valid_from, valid_to, active }), and the
//   prop `businessDate` ("YYYY-MM-DD", the bill's business date). Codes are applied offline.
// - A "Promo code" field and an "Apply" button. What is typed is trimmed and upper-cased. A code
//   applies when it is known, active and the business date is from valid_from to valid_to
//   inclusive. Otherwise the message "That code is not valid." shows (Q-149: one message for every
//   bad code) and the field is marked invalid (aria-invalid="true"; the red border); no promo.
// - Applied, the summary shows a row "Promo <CODE>" with "− Rs X" (X in rupees and paisa), whose
//   amount element has data-testid="promo-amount" and data-paisa = the promo in paisa:
//   min(cap_paisa, floor((subtotal − bill discount) × percent_off / 100)). The total
//   (data-testid="sale-total") is the subtotal less the bill discount less the promo.
// - The draft carries `promo_code` (the code as stored) and `bill_discount` as typed (the manual
//   discount only); the shell spreads both over the lines like Q-127 (tests/promo.rs).
// - The store's limit (`maxDiscountPercent`) checks the manual discount only: a promo never counts
//   against it (Q-129, Q-150).
// - After a saved bill the promo is cleared for the next one, as is the discount.
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

type Completed = { receipt_number: string; printed: boolean };

type Draft = {
  lines: { pack_id: number; quantity_base_units: number }[];
  tenders?: { method: string; amount_paisa: number; reference?: string }[];
  bill_discount?: unknown;
  promo_code?: string;
};

type PromoCode = {
  id: number;
  code: string;
  percent_off: number;
  cap_paisa: number;
  valid_from: string;
  valid_to: string;
  active: boolean;
};

const catalog = [
  { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000 },
  { pack_id: 22, product_id: 12, name: "Brufen syrup", gtin: null, pack_units: 1, pack_price_paisa: 999 },
];

const BUSINESS_DATE = "2026-12-14";

const codes: PromoCode[] = [
  { id: 1, code: "PILOT10", percent_off: 10, cap_paisa: 10_000, valid_from: "2026-12-01", valid_to: "2026-12-31", active: true },
  { id: 2, code: "HALF", percent_off: 50, cap_paisa: 400, valid_from: "2026-12-01", valid_to: "2026-12-31", active: true },
  { id: 3, code: "OFF5", percent_off: 5, cap_paisa: 1_000, valid_from: "2026-12-01", valid_to: "2026-12-31", active: false },
  { id: 4, code: "NOV10", percent_off: 10, cap_paisa: 1_000, valid_from: "2026-11-01", valid_to: "2026-11-30", active: true },
  { id: 5, code: "SOON", percent_off: 10, cap_paisa: 1_000, valid_from: "2026-12-15", valid_to: "2026-12-31", active: true },
  { id: 6, code: "STARTS", percent_off: 20, cap_paisa: 1_000, valid_from: "2026-12-14", valid_to: "2026-12-20", active: true },
  { id: 7, code: "ENDS", percent_off: 30, cap_paisa: 1_000, valid_from: "2026-12-01", valid_to: "2026-12-14", active: true },
  { id: 8, code: "WAS", percent_off: 10, cap_paisa: 1_000, valid_from: "2026-12-01", valid_to: "2026-12-13", active: true },
];

function api() {
  let next = 1;
  return {
    catalog: vi.fn(async () => catalog),
    completeSale: vi.fn(
      async (_sale: Draft): Promise<Completed> => ({ receipt_number: `B2-W3-E2-${String(next++).padStart(6, "0")}`, printed: true }),
    ),
    promoCodes: vi.fn(async () => codes),
  };
}

afterEach(cleanup);

async function ready(a: ReturnType<typeof api>, maxDiscountPercent = 100) {
  render(<SaleScreen api={a} businessDate={BUSINESS_DATE} maxDiscountPercent={maxDiscountPercent} />);
  await screen.findByRole("button", { name: /panadol/i });
  await act(async () => {});
}

function typeQuantity(name: RegExp, quantity: string) {
  fireEvent.change(within(screen.getByRole("group", { name })).getByLabelText(/quantity/i), { target: { value: quantity } });
}

function total(): string | null {
  return screen.getByTestId("sale-total").getAttribute("data-paisa");
}

function promoShown(): string | null {
  return screen.queryByTestId("promo-amount")?.getAttribute("data-paisa") ?? null;
}

function promoField(): HTMLInputElement {
  return screen.getByLabelText(/^promo code$/i) as HTMLInputElement;
}

async function applyPromo(text: string) {
  fireEvent.change(promoField(), { target: { value: text } });
  fireEvent.click(screen.getByRole("button", { name: /^apply$/i }));
  await act(async () => {});
}

function discount(rupees: string) {
  fireEvent.change(screen.getByLabelText(/^discount/i), { target: { value: rupees } });
}

async function payByCard(reference: string) {
  fireEvent.click(within(screen.getByRole("group", { name: /payment method/i })).getByRole("button", { name: /^card$/i }));
  fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: reference } });
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

function lastDraft(a: { completeSale: { mock: { calls: unknown[][] } } }): Draft {
  const calls = a.completeSale.mock.calls;
  return calls[calls.length - 1][0] as Draft;
}

/** The summary row "Promo <code>" with its amount text. */
function promoRow(code: string): HTMLElement | null {
  const label = screen.queryByText(new RegExp(`^Promo ${code}$`));
  return label?.parentElement ?? null;
}

describe("Promo codes (slice 10)", () => {
  it("test_PRM_2_promo_applied_after_bill_discount_capped", async () => {
    const a = api();
    await ready(a);

    // Rs 30.00 less a Rs 2.00 discount is Rs 28.00; 10% of it is Rs 2.80, under the Rs 100 cap.
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    typeQuantity(/panadol/i, "3");
    discount("2");
    expect(total()).toBe("2800");
    await applyPromo("PILOT10");
    expect(promoShown()).toBe("280");
    // Rs 25.20, exact by card; in cash it rounds down (Q-268).
    expect(total()).toBe("2500");
    fireEvent.click(screen.getByRole("button", { name: /^card$/i }));
    expect(total()).toBe("2520");
    const row = promoRow("PILOT10");
    expect(row).not.toBeNull();
    expect(row?.textContent).toMatch(/−\s?Rs 2\.80/);
    expect(promoField().getAttribute("aria-invalid")).not.toBe("true");

    // The promo follows the bill: a Rs 1.00 discount instead makes it 10% of Rs 29.00.
    discount("1");
    expect(promoShown()).toBe("290");
    expect(total()).toBe("2610");

    await payByCard("CARD-1");
    expect(a.completeSale).toHaveBeenCalledTimes(1);
    let draft = lastDraft(a);
    expect(draft.promo_code).toBe("PILOT10");
    expect(draft.bill_discount).toEqual({ kind: "amount", amount_paisa: 100 });
    expect(draft.tenders).toEqual([{ method: "card", amount_paisa: 2610, reference: "CARD-1" }]);

    // Capped: 50% of Rs 30.00 would be Rs 15.00, but HALF takes at most Rs 4.00.
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    typeQuantity(/panadol/i, "3");
    await applyPromo("HALF");
    expect(promoShown()).toBe("400");
    expect(total()).toBe("2600");
    expect(promoRow("HALF")?.textContent).toMatch(/−\s?Rs 4\.00/);

    // Rounded down: 10% of Rs 9.99 is 99.9 paisa, so 99.
    cleanup();
    const b = api();
    await ready(b);
    fireEvent.click(screen.getByRole("button", { name: /brufen/i }));
    await applyPromo("PILOT10");
    expect(promoShown()).toBe("99");
    expect(total()).toBe("900");
    await payByCard("CARD-2");
    draft = lastDraft(b);
    expect(draft.promo_code).toBe("PILOT10");
    expect(draft.bill_discount ?? null).toBeNull();
    expect(draft.tenders).toEqual([{ method: "card", amount_paisa: 900, reference: "CARD-2" }]);
  });

  it("test_PRM_2_promo_code_typed_lower_case_is_upper_cased_and_trimmed", async () => {
    const a = api();
    await ready(a);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));

    await applyPromo("  pilot10 ");
    expect(screen.queryByText("That code is not valid.")).toBeNull();
    expect(promoShown()).toBe("100");
    expect(promoRow("PILOT10")).not.toBeNull();

    await payByCard("CARD-1");
    expect(lastDraft(a).promo_code).toBe("PILOT10");

    // Mixed case too.
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    await applyPromo("Half");
    expect(promoRow("HALF")).not.toBeNull();
    await payByCard("CARD-2");
    expect(lastDraft(a).promo_code).toBe("HALF");
  });

  it("test_PRM_2_invalid_inactive_or_out_of_date_promo_shows_error", async () => {
    const a = api();
    await ready(a);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));

    // Unknown, inactive, over, not yet, ended the day before: one message, a red field, no promo.
    for (const bad of ["NOSUCH", "OFF5", "NOV10", "SOON", "WAS", "PILOT 10"]) {
      await applyPromo(bad);
      expect(screen.getByText("That code is not valid.")).toBeTruthy();
      expect(promoField().getAttribute("aria-invalid")).toBe("true");
      expect(promoShown()).toBeNull();
      expect(total()).toBe("1000");
    }

    // The business date is inside the dates, both ends included.
    await applyPromo("STARTS");
    expect(screen.queryByText("That code is not valid.")).toBeNull();
    expect(promoField().getAttribute("aria-invalid")).not.toBe("true");
    expect(promoShown()).toBe("200");
    await applyPromo("ENDS");
    expect(promoShown()).toBe("300");

    // A bad code after a good one leaves no promo on the bill.
    await applyPromo("OFF5");
    expect(screen.getByText("That code is not valid.")).toBeTruthy();
    expect(promoShown()).toBeNull();
    await payByCard("CARD-1");
    expect(a.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(a).promo_code ?? null).toBeNull();
    expect(lastDraft(a).tenders).toEqual([{ method: "card", amount_paisa: 1000, reference: "CARD-1" }]);
  });

  it("test_PRM_2_promo_not_counted_against_store_discount_limit", async () => {
    const a = api();
    await ready(a, 10);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));

    // Rs 1.00 off Rs 10.00 is the store's 10%; HALF adds min(Rs 4.00, 50% of Rs 9.00) = Rs 4.00.
    discount("1");
    await applyPromo("HALF");
    expect(promoShown()).toBe("400");
    expect(total()).toBe("500");
    await payByCard("CARD-1");
    expect(screen.queryByRole("alert")).toBeNull();
    expect(a.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(a).bill_discount).toEqual({ kind: "amount", amount_paisa: 100 });
    expect(lastDraft(a).promo_code).toBe("HALF");
    expect(lastDraft(a).tenders).toEqual([{ method: "card", amount_paisa: 500, reference: "CARD-1" }]);

    // With no limit at all, a promo alone still applies.
    cleanup();
    const b = api();
    await ready(b, 0);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    await applyPromo("PILOT10");
    await payByCard("CARD-2");
    expect(b.completeSale).toHaveBeenCalledTimes(1);
    expect(lastDraft(b).promo_code).toBe("PILOT10");

    // The manual discount above the limit is still refused, promo or not.
    cleanup();
    const c = api();
    await ready(c, 10);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    discount("2");
    await applyPromo("PILOT10");
    await payByCard("CARD-3");
    expect(c.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toBeTruthy();
  });

  it("test_PRM_2_promo_code_sent_on_sale_and_cleared_after_sale", async () => {
    const a = api();
    await ready(a);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    await applyPromo("PILOT10");
    await payByCard("CARD-1");
    expect(lastDraft(a).promo_code).toBe("PILOT10");
    await waitFor(() => expect(screen.getAllByText(/B2-W3-E2-000001/).length).toBeGreaterThan(0));

    // The next bill starts with no promo: an empty field, no row, nothing sent.
    expect(promoField().value).toBe("");
    expect(promoRow("PILOT10")).toBeNull();
    expect(promoShown()).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    expect(total()).toBe("1000");
    await payByCard("CARD-2");
    expect(a.completeSale).toHaveBeenCalledTimes(2);
    expect(lastDraft(a).promo_code ?? null).toBeNull();

    // The design's Clear empties it too.
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    await applyPromo("PILOT10");
    expect(promoShown()).toBe("100");
    fireEvent.click(screen.getByRole("button", { name: /^clear$/i }));
    expect(promoField().value).toBe("");
    expect(promoShown()).toBeNull();
  });
});
