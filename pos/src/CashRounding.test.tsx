// The cash part of a bill, and cash paid back, round down to the whole rupee; card, wallet and
// udhaar stay exact (ACC-4, RET-1; Q-268).
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ReturnsScreen } from "./ReturnsScreen";
import { type SaleDraft, SaleScreen } from "./SaleScreen";

afterEach(cleanup);

// One unit of this pack is Rs 10.75.
const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 1, pack_price_paisa: 1075 }];

async function sale(exchange?: { credit_paisa: number; khata_paisa?: number }) {
  const drafts: SaleDraft[] = [];
  const api = {
    catalog: async () => catalog,
    completeSale: async (draft: SaleDraft) => {
      drafts.push(draft);
      return { receipt_number: "B1-W1-E1-000001", printed: true };
    },
  };
  render(<SaleScreen api={api} exchange={exchange ? { receipt_number: "B1-W1-E1-000009", lines: [], ...exchange } : null} />);
  fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
  return drafts;
}

const paisa = (id: string) => screen.getByTestId(id).dataset.paisa;
const press = (name: RegExp) => fireEvent.click(screen.getByRole("button", { name }));
const pay = async () => {
  fireEvent.click(screen.getByTestId("sale-total").closest("button")!);
  await act(async () => {});
};

function split(n: number, method: string, amount: string, reference?: string) {
  press(/split payment/i);
  const group = within(screen.getByRole("group", { name: new RegExp(`^payment ${n}$`, "i") }));
  fireEvent.change(group.getByLabelText(/method/i), { target: { value: method } });
  fireEvent.change(group.getByLabelText(/amount/i), { target: { value: amount } });
  if (reference) fireEvent.change(group.getByLabelText(/payment reference/i), { target: { value: reference } });
}

describe("Cash rounding (Q-268)", () => {
  it("test_ACC_4_a_cash_bill_rounds_down_to_the_whole_rupee", async () => {
    const drafts = await sale();
    expect(paisa("sale-total")).toBe("1000");
    expect(paisa("cash-rounding")).toBe("-75");
    expect(paisa("still-to-pay")).toBe("1000");
    fireEvent.change(screen.getByLabelText(/received/i), { target: { value: "20" } });
    expect(paisa("change")).toBe("1000");
    await pay();
    expect(drafts[0].tenders).toEqual([{ method: "cash", amount_paisa: 1000 }]);
    expect(drafts[0].cash_rounding_paisa).toBe(-75);
  });

  it("test_ACC_4_a_card_bill_stays_exact", async () => {
    const drafts = await sale();
    press(/^card$/i);
    expect(paisa("sale-total")).toBe("1075");
    expect(screen.queryByTestId("cash-rounding")).toBeNull();
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "R1" } });
    await pay();
    expect(drafts[0].tenders).toEqual([{ method: "card", amount_paisa: 1075, reference: "R1" }]);
    expect(drafts[0].cash_rounding_paisa).toBeUndefined();
  });

  it("test_ACC_4_only_the_cash_part_of_a_split_bill_rounds", async () => {
    const drafts = await sale();
    split(2, "card", "4", "R1");
    await pay();
    expect(drafts[0].tenders).toEqual([
      { method: "cash", amount_paisa: 600 },
      { method: "card", amount_paisa: 400, reference: "R1" },
    ]);
    expect(drafts[0].cash_rounding_paisa).toBe(-75);
    cleanup();

    // Change out of the added cash payment is whole rupees too: 9 + 5 - 10.75.
    const more = await sale();
    press(/^card$/i);
    split(2, "easypaisa", "9", "E1");
    split(3, "cash", "5");
    expect(paisa("change")).toBe("400");
    await pay();
    expect(more[0].tenders).toEqual([
      { method: "easypaisa", amount_paisa: 900, reference: "E1" },
      { method: "cash", amount_paisa: 100 },
    ]);
    expect(more[0].cash_rounding_paisa).toBe(-75);
    cleanup();

    // Less than a rupee cannot be paid in cash beside another payment.
    const under = await sale();
    split(2, "card", "10", "R1");
    await pay();
    expect(under).toEqual([]);
    expect(screen.getByRole("alert").textContent).toMatch(/less than one rupee/i);
  });

  it("test_RET_1_an_exchange_pays_back_whole_rupees_after_the_khata", async () => {
    // 20.00 back, 10.75 of new items: 9.25 to give back.
    const drafts = await sale({ credit_paisa: 2000 });
    expect(paisa("sale-total")).toBe("-900");
    expect(screen.getByTestId("sale-total").closest("button")!.textContent).toBe("Give backRs 9.00");
    await pay();
    expect(drafts[0].tenders).toBeUndefined();
    expect(drafts[0].cash_rounding_paisa).toBeUndefined();
    cleanup();

    // Rs 9.25 comes off the khata, exactly.
    await sale({ credit_paisa: 2000, khata_paisa: 1500 });
    expect(paisa("sale-total")).toBe("-925");
  });

  it("test_RET_1_a_cash_refund_shows_whole_rupees", async () => {
    const bill = {
      device_id: 1,
      doc_id: "d1",
      receipt_number: "B1-W1-E1-000005",
      occurred_at: "2026-12-09T15:00:00+05:00",
      customer_id: null,
      total_paisa: 1000,
      udhaar_paisa: 0,
      own: true,
      synced: true,
      voided: false,
      lines: [{ line_id: "l1", product_id: 11, name: "Panadol 500mg", pack_units: 1, quantity_base_units: 2, paid_paisa: 2150, remaining_base_units: 2 }],
    };
    const api = {
      findBill: async () => bill,
      offlineRefundLeft: vi.fn(async () => 1000),
      recordReturn: vi.fn(async () => ({ receipt_number: "B1-W1-E1-000006", refund_paisa: 1000, cash_refund_paisa: 1000, khata_refund_paisa: 0, printed: true })),
      recordReturnWithoutBill: vi.fn(),
      catalog: async () => catalog,
      cashiers: async () => [],
      requestApproval: vi.fn(),
    };
    render(<ReturnsScreen api={api} />);
    fireEvent.change(screen.getByLabelText(/bill number/i), { target: { value: "B1-W1-E1-000005" } });
    press(/find bill/i);
    await act(async () => {});
    press(/more panadol/i);
    expect(screen.getByTestId("refund-total").textContent).toBe("Rs 10.00");
    press(/^refund rs 10\.00$/i);
    await act(async () => {});
    // Rs 10 is within the offline cap, though the line is Rs 10.75.
    expect(api.recordReturn).toHaveBeenCalledTimes(1);
  });
});
