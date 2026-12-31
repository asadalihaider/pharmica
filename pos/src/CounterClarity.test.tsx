// The sale, shift and registration screens say what happened and what to do, in plain words and in
// the counter's language (LOC-1, LOC-2, STK-5, SYN-6, ACC-1, PRM-1, PRM-2).
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { plainError } from "./errors";
import { dateLabel, timeLabel } from "./format";
import { LanguageContext, translate } from "./i18n";
import { type CustomerSummary, type SaleDraft, SaleScreen } from "./SaleScreen";
import { ShiftPanel } from "./ShiftPanel";
import { StatusBanners } from "./StatusBanners";
import { SubstitutesDialog } from "./substitutes";

afterEach(() => {
  cleanup();
  window.innerHeight = 1000;
});

const catalog = [
  { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 10, pack_price_paisa: 1000, pack_name: "Strip" },
  { pack_id: 22, product_id: 12, name: "Brufen syrup", gtin: null, pack_units: 1, pack_price_paisa: 9000 },
];

const existing: CustomerSummary = { customer: { kind: "existing", customer_id: 1 }, name: "Imran Ali", phone: "03001234567", limit_paisa: 50_000, balance_paisa: 49_900, credit_remaining_paisa: 100 };
const fresh: CustomerSummary = { customer: { kind: "new", client_uuid: "u", name: "Bilal", phone: "03007654321" }, name: "Bilal", phone: "03007654321", limit_paisa: 0, balance_paisa: 0, credit_remaining_paisa: 0 };

function saleApi(result: () => Promise<unknown> = async () => ({ receipt_number: "B1-W1-E1-000001", printed: true })) {
  return {
    catalog: async () => catalog,
    completeSale: vi.fn(async (_d: SaleDraft) => (await result()) as { receipt_number: string; printed: boolean }),
    searchCustomers: vi.fn(async (_q: string): Promise<CustomerSummary[]> => []),
    createCustomer: vi.fn(async (_n: string, _p: string) => fresh),
  };
}

const fails = (text: string) => async () => {
  throw text;
};
const press = (name: RegExp) => fireEvent.click(screen.getByRole("button", { name }));
const type = (label: RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const add = async (name: RegExp) => {
  fireEvent.click(await screen.findByRole("button", { name }));
  await act(async () => {});
};
const pay = async () => {
  fireEvent.click(screen.getByTestId("sale-total").closest("button")!);
  await act(async () => {});
};
const alertText = () => screen.getAllByRole("alert").map((a) => a.textContent).join(" ");

async function onKhata(api: ReturnType<typeof saleApi>, customer: CustomerSummary) {
  api.searchCustomers.mockResolvedValue([customer]);
  render(<SaleScreen api={api} />);
  await add(/^.*panadol/i);
  fireEvent.keyDown(window, { key: "F4" });
  type(/phone number or name/i, customer.phone ?? "");
  fireEvent.click(await within(await screen.findByRole("dialog")).findByRole("button", { name: new RegExp(customer.name) }));
  press(/use customer/i);
  press(/^credit$/i);
  await pay();
}

describe("The counter speaks plainly", () => {
  it("test_PRM_2_a_discount_above_the_limit_says_what_to_do", async () => {
    render(<SaleScreen api={saleApi()} maxDiscountPercent={10} />);
    await add(/panadol/i);
    type(/^discount/i, "2");
    await pay();
    expect(alertText()).toMatch(/above the store's limit of 10%.*promo code.*ask the owner/i);
    expect(alertText()).not.toMatch(/manager/i);
  });

  it("test_SYN_6_a_payout_above_the_drawer_cash_asks_first", async () => {
    const shift = { shift_id: "s1", opened_at: "2026-12-10T08:00:00+05:00", opening_float_paisa: 10_000 };
    const api = {
      currentShift: async () => shift,
      openShift: async () => shift,
      recordPayout: vi.fn(async () => ({})),
      closeShift: vi.fn(),
      summary: async () => ({ opening_float_paisa: 10_000, sale_count: 0, tender_totals: [], payout_total_paisa: 0, expected_cash_paisa: 10_000 }),
    };
    render(<ShiftPanel api={api} />);
    await screen.findByLabelText(/cash counted/i);

    type(/^amount/i, "150");
    press(/record pay-out/i);
    await act(async () => {});
    expect(api.recordPayout).not.toHaveBeenCalled();
    const warning = screen.getByRole("alertdialog");
    expect(warning.textContent).toMatch(/Rs 100\.00/);
    fireEvent.click(within(warning).getByRole("button", { name: /go back/i }));
    expect(screen.queryByRole("alertdialog")).toBeNull();

    press(/record pay-out/i);
    await act(async () => {});
    fireEvent.click(within(screen.getByRole("alertdialog")).getByRole("button", { name: /record anyway/i }));
    await act(async () => {});
    expect(api.recordPayout).toHaveBeenCalledTimes(1);

    // Up to the drawer's cash there is no question.
    type(/^amount/i, "100");
    press(/record pay-out/i);
    await act(async () => {});
    expect(api.recordPayout).toHaveBeenCalledTimes(2);
  });

  it("test_PRM_1_a_short_window_hides_the_promo_code_behind_a_link", async () => {
    window.innerHeight = 800;
    render(<SaleScreen api={saleApi()} />);
    await screen.findByRole("button", { name: /panadol/i });
    expect(screen.queryByLabelText(/promo code/i)).toBeNull();
    press(/^promo code$/i);
    expect(screen.getByLabelText(/promo code/i)).toBeTruthy();

    // A taller window shows it at once.
    window.innerHeight = 1000;
    fireEvent(window, new Event("resize"));
    expect(screen.getByLabelText(/promo code/i)).toBeTruthy();
    expect(screen.queryByRole("button", { name: /^promo code$/i })).toBeNull();
  });

  it("test_SYN_6_a_sale_that_opened_a_shift_says_so", async () => {
    render(<SaleScreen api={saleApi(async () => ({ receipt_number: "B1-W1-E1-000001", printed: true, shift_opened: true }))} />);
    await add(/panadol/i);
    await pay();
    expect(screen.getByRole("status").textContent).toMatch(/B1-W1-E1-000001 saved.*shift opened.*float of Rs 0/i);
  });

  it("test_CAT_3_the_subtotal_counts_an_item_not_in_the_catalog", async () => {
    render(<SaleScreen api={saleApi()} />);
    await add(/panadol/i);
    press(/item not in the catalog/i);
    type(/^name/i, "Cotton");
    type(/mrp per piece/i, "299");
    press(/add to bill/i);
    expect(screen.getByTestId("subtotal").dataset.paisa).toBe("30900");
  });

  it("test_STK_5_not_enough_stock_names_the_medicine_and_what_is_left", async () => {
    render(<SaleScreen api={saleApi(fails("not_enough_stock: 11 (4 left), 12 (-2 left)"))} />);
    await add(/panadol/i);
    await add(/brufen/i);
    await pay();
    expect(alertText()).toMatch(/Panadol 500mg \(4 left\)/);
    expect(alertText()).toMatch(/Brufen syrup \(0 left\)/);
  });

  it("test_LOC_2_clear_and_a_new_customer_start_a_fresh_payment", async () => {
    render(<SaleScreen api={saleApi()} maxDiscountPercent={10} />);
    await add(/panadol/i);
    press(/^card$/i);
    type(/payment reference/i, "R1");
    type(/^discount/i, "5");
    await pay();
    expect(screen.getByLabelText(/^discount/i).getAttribute("aria-invalid")).toBe("true");
    press(/^clear$/i);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(screen.getByLabelText(/^discount/i).getAttribute("aria-invalid")).toBeNull();
    expect(screen.queryByText(/limit of 10%/i)).toBeNull();
    expect(screen.getByRole("button", { name: /^cash$/i }).getAttribute("aria-pressed")).toBe("true");
    press(/^card$/i);
    expect((screen.getByLabelText(/payment reference/i) as HTMLInputElement).value).toBe("");
  });

  it("test_ACC_1_udhaar_refusals_name_the_customer_and_the_next_step", async () => {
    await onKhata(saleApi(fails("udhaar beyond the credit limit of customer 1")), existing);
    expect(alertText()).toMatch(/Imran Ali.*Rs 1\.00/);
    expect(alertText()).not.toMatch(/customer 1/);
    cleanup();

    await onKhata(saleApi(fails("a new customer has a credit limit of 0")), fresh);
    expect(alertText()).toMatch(/Bilal.*first bill.*limit/i);
  });

  it("test_ACC_1_a_number_with_92_is_the_same_mobile_number", async () => {
    for (const typed of ["+92 300 1234567", "00923001234567", "923001234567"]) {
      const api = saleApi();
      render(<SaleScreen api={api} />);
      await screen.findByRole("button", { name: /panadol/i });
      fireEvent.keyDown(window, { key: "F4" });
      type(/phone number or name/i, typed);
      fireEvent.change(await screen.findByLabelText(/new customer's name/i), { target: { value: "Bilal" } });
      expect(api.searchCustomers).toHaveBeenLastCalledWith("03001234567");
      press(/save and use/i);
      await act(async () => {});
      expect(api.createCustomer).toHaveBeenCalledWith("Bilal", "03001234567");
      cleanup();
    }
  });

  it("test_LOC_2_the_shells_technical_errors_become_plain_words", () => {
    const t = (key: string, vars?: Record<string, string | number>) => translate("en", key, vars);
    const plain: [string, RegExp][] = [
      ["server unreachable: error sending request for url (https://acme.example/api/v1/sync/state)", /could not be reached/i],
      ["server error 422: enrolment_code_invalid", /code is wrong, used or expired/i],
      ["server error 400: bad_request", /server refused/i],
      ["server error 503: down", /server has a problem/i],
      ["server error 429: too_many", /too many tries/i],
      ["the POS is locked: enter a cashier PIN", /counter is locked/i],
      ["local database: disk I/O error", /this computer could not/i],
      ["receipt printer: The printer name is invalid. (0x80070709)", /receipt printer was not found/i],
    ];
    for (const [text, words] of plain) {
      const shown = plainError(text, t);
      expect(shown).toMatch(words);
      expect(shown).not.toMatch(/https?:|server error|_|I\/O/);
      const urdu = plainError(text, (k, v) => translate("ur", k, v));
      expect(urdu).toMatch(/[؀-ۿ]/);
      expect(urdu).not.toMatch(/[A-Za-z]{3}/);
    }
    // What the shell already says plainly stays.
    expect(plainError(new Error("Pick why the medicine came back."), t)).toBe("Pick why the medicine came back.");
  });

  it("test_LOC_1_banner_dates_packs_and_times_are_in_the_counters_language", async () => {
    const status = { journal_status: "missing" as const, journal_status_since: "2026-12-27T23:50:01+05:00", lease_lapsed: false };
    render(<StatusBanners status={status} />);
    expect(screen.getByTestId("journal-banner").textContent).toMatch(/27 Dec 2026, 11:50 pm/);
    cleanup();

    const t = (key: string, vars?: Record<string, string | number>) => translate("ur", key, vars);
    for (const text of [timeLabel("2026-12-13T12:41:05+05:00", t), timeLabel("2026-12-13T02:41:05+05:00", t), dateLabel("2026-12-13", t)]) {
      expect(text).not.toMatch(/[A-Za-z]/);
      expect(text).toMatch(/[؀-ۿ]/);
    }
    render(
      <LanguageContext.Provider value="ur">
        <SaleScreen api={saleApi()} />
      </LanguageContext.Provider>,
    );
    const card = await screen.findByRole("button", { name: /panadol/i });
    expect(card.textContent).not.toMatch(/strip/i);
  });

  it("test_SAF_3_the_substitutes_box_says_it_is_loading", async () => {
    let answer!: (list: []) => void;
    render(
      <SubstitutesDialog
        requested={{ id: 11, name: "Panadol 500mg", salt: null }}
        priceOf={() => ""}
        substitutes={() => new Promise((resolve) => (answer = resolve))}
        cashiers={async () => []}
        confirmSubstitute={vi.fn()}
        onConfirmed={vi.fn()}
        onClose={vi.fn()}
      />,
    );
    expect(screen.getByText(/looking for other brands/i)).toBeTruthy();
    await act(async () => answer([]));
    expect(screen.queryByText(/looking for other brands/i)).toBeNull();
    expect(screen.getByText(/no other brand/i)).toBeTruthy();
  });
});
