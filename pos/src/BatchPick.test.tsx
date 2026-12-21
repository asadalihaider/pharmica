// Slice 22a: the batch pick and expiry block on the sale screen (SAF-1, STK-2; Q-190, Q-203, Q-204).
//
// The shell decides when to ask (`CatalogPack.batch_question`) and refuses a sale without an
// answer or with an expired batch (its Rust tests cover that). The screen:
// - adds a product whose pack has `batch_question` only after a pick: a dialog named "Choose the
//   batch" lists `api.batchesForPick(product_id)` as buttons (number, "Exp MM/YYYY", MRP). An
//   expired batch's button is disabled and says "Expired: do not sell"; a batch within the margin
//   says "Expires soon". "Not in this list" adds the line anyway; "Cancel" adds nothing;
// - sends a line's answer as `batch`: { kind: "picked", batch_id }, { kind: "not_listed" } or
//   { kind: "scanned", number, expiry }; a line without a question has no `batch`;
// - shows the batch under the line ("Batch B2 · Exp 12/2026", or "Batch not in list");
// - reads a GS1 scan typed into the search box: the pack by GTIN, with its batch, no dialog; an
//   expired scanned batch is not added and an alert says it has expired;
// - shows the shell's "expired_batch" refusal as an alert, keeping the bill.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

afterEach(cleanup);

const asking = { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 1, pack_price_paisa: 100, batch_question: true };
const plain = { pack_id: 22, product_id: 12, name: "Brufen 400mg", gtin: "08901234567891", pack_units: 1, pack_price_paisa: 100, batch_question: false };

const batches = [
  { batch_id: 1, number: "B1", expiry: "2026-11-30", printed_mrp_paisa: 1000, expired: true, expiring: false },
  { batch_id: 2, number: "B2", expiry: "2026-12-31", printed_mrp_paisa: 1100, expired: false, expiring: true },
  { batch_id: 3, number: "B3", expiry: "2028-06-30", printed_mrp_paisa: 1200, expired: false, expiring: false },
];

function api(completeSale = vi.fn(async (_sale: unknown) => ({ receipt_number: "B2-W3-E2-000001", printed: true }))) {
  return {
    catalog: vi.fn(async () => [asking, plain]),
    batchesForPick: vi.fn(async (_productId: number) => batches),
    completeSale,
  };
}

async function pay() {
  fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
  await act(async () => {});
}

function sentLines(a: ReturnType<typeof api>) {
  return (a.completeSale.mock.calls[0][0] as { lines: unknown[] }).lines;
}

async function openPick() {
  fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
  await act(async () => {});
  return screen.getByRole("dialog", { name: /choose the batch/i });
}

describe("slice 22a: batch pick at the counter", () => {
  it("test_SAF_1_adding_product_opens_batch_pick", async () => {
    const a = api();
    render(<SaleScreen api={a} />);
    const dialog = await openPick();
    expect(a.batchesForPick).toHaveBeenCalledWith(11);
    expect(screen.queryByRole("group", { name: /panadol/i }), "no line before the pick").toBeNull();
    expect(within(dialog).getByRole("button", { name: /B2/ }).textContent).toMatch(/expires soon/i);

    fireEvent.click(within(dialog).getByRole("button", { name: /B2/ }));
    expect(screen.queryByRole("dialog", { name: /choose the batch/i })).toBeNull();
    const line = screen.getByRole("group", { name: /panadol/i });
    expect(line.textContent).toMatch(/Batch B2 · Exp 12\/2026/);

    await pay();
    expect(sentLines(a)).toEqual([{ pack_id: 21, quantity_base_units: 1, batch: { kind: "picked", batch_id: 2 } }]);
  });

  it("test_SAF_1_expired_batch_cannot_be_chosen", async () => {
    const a = api(vi.fn(async () => {
      throw new Error("expired_batch: 11");
    }));
    render(<SaleScreen api={a} />);
    const dialog = await openPick();
    const expired = within(dialog).getByRole("button", { name: /B1/ }) as HTMLButtonElement;
    expect(expired.disabled).toBe(true);
    expect(expired.textContent).toMatch(/expired: do not sell/i);
    fireEvent.click(expired);
    expect(screen.queryByRole("group", { name: /panadol/i })).toBeNull();

    // Cancel adds nothing.
    fireEvent.click(within(dialog).getByRole("button", { name: /^cancel$/i }));
    expect(screen.queryByRole("dialog", { name: /choose the batch/i })).toBeNull();
    expect(screen.queryByRole("group", { name: /panadol/i })).toBeNull();

    // The shell's refusal (its trusted date may be later than the screen's) keeps the bill.
    fireEvent.click(within(await openPick()).getByRole("button", { name: /B3/ }));
    await pay();
    expect(screen.getByRole("alert").textContent).toMatch(/expired/i);
    expect(screen.getByRole("group", { name: /panadol/i }), "the bill is kept").toBeTruthy();
  });

  it("test_SAF_1_not_in_this_list_adds_line", async () => {
    const a = api();
    render(<SaleScreen api={a} />);
    const dialog = await openPick();
    fireEvent.click(within(dialog).getByRole("button", { name: /not in this list/i }));
    expect(screen.getByRole("group", { name: /panadol/i }).textContent).toMatch(/batch not in list/i);

    // A product with no question goes straight on the bill, with no batch.
    fireEvent.click(screen.getByRole("button", { name: /brufen/i }));
    expect(screen.queryByRole("dialog", { name: /choose the batch/i })).toBeNull();

    await pay();
    expect(sentLines(a)).toEqual([
      { pack_id: 21, quantity_base_units: 1, batch: { kind: "not_listed" } },
      { pack_id: 22, quantity_base_units: 1 },
    ]);
  });

  it("test_STK_2_gs1_scan_sets_batch", async () => {
    const a = api();
    render(<SaleScreen api={a} businessDate="2026-12-10" />);
    await screen.findByRole("button", { name: /panadol/i });
    const search = screen.getByLabelText(/search medicines/i);

    fireEvent.change(search, { target: { value: "]d201089012345678901727063010B9" } });
    fireEvent.keyDown(search, { key: "Enter" });
    await act(async () => {});
    expect(screen.queryByRole("dialog", { name: /choose the batch/i }), "the scan answers the question").toBeNull();
    expect(screen.getByRole("group", { name: /panadol/i }).textContent).toMatch(/Batch B9 · Exp 06\/2027/);

    // A scanned batch past its printed expiry is not added.
    fireEvent.change(search, { target: { value: "010890123456789117261130" + "10OLD" } });
    fireEvent.keyDown(search, { key: "Enter" });
    await act(async () => {});
    expect(screen.getByRole("alert").textContent).toMatch(/expired/i);
    expect(screen.queryByRole("group", { name: /brufen/i })).toBeNull();

    await pay();
    expect(sentLines(a)).toEqual([{ pack_id: 21, quantity_base_units: 1, batch: { kind: "scanned", number: "B9", expiry: "2027-06-30" } }]);
  });
});
