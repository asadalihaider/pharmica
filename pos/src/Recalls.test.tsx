// Slice 25: recalled batches on the sale screen (SAF-1, RX-5; Q-223, Q-224).
//
// The shell says which numbers are recalled (`CatalogPack.recalls`, each `number` and `to_pull`),
// when to ask for the batch, and refuses a recalled one (its Rust tests cover that). The screen:
// - lists a recalled batch in "Choose the batch" disabled, saying "Recalled: do not sell", with a
//   warning naming the recalled numbers still to pull;
// - adds a product with a number still to pull but no batch question, and shows a warning with the
//   numbers; a number already pulled shows none;
// - does not add a GS1 scan of a recalled number, whatever its capitals, and says it is recalled;
// - shows the shell's "recalled_batch" refusal as an alert, keeping the bill.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

afterEach(cleanup);

const base = { pack_units: 1, pack_price_paisa: 100 };
const asking = { ...base, pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", batch_question: true, recalls: [{ number: "B1", to_pull: true }] };
const warned = {
  ...base,
  pack_id: 22,
  product_id: 12,
  name: "Brufen 400mg",
  gtin: "08901234567891",
  batch_question: false,
  recalls: [
    { number: "Q-7", to_pull: true },
    { number: "OLD-1", to_pull: false },
  ],
};

const batches = [
  { batch_id: 1, number: "B1", expiry: "2028-11-30", printed_mrp_paisa: 1000, expired: false, expiring: false, recalled: true },
  { batch_id: 2, number: "B2", expiry: "2028-12-31", printed_mrp_paisa: 1100, expired: false, expiring: false, recalled: false },
];

function api(completeSale = vi.fn(async (_sale: unknown) => ({ receipt_number: "B2-W3-E2-000001", printed: true }))) {
  return {
    catalog: vi.fn(async () => [asking, warned]),
    batchesForPick: vi.fn(async (_productId: number) => batches),
    completeSale,
  };
}

async function scan(code: string) {
  const search = screen.getByLabelText(/search medicines/i);
  fireEvent.change(search, { target: { value: code } });
  fireEvent.keyDown(search, { key: "Enter" });
  await act(async () => {});
}

describe("slice 25: recalled batches at the counter", () => {
  it("test_SAF_1_recalled_batch_cannot_be_chosen", async () => {
    const a = api(vi.fn(async () => {
      throw new Error("recalled_batch: 11");
    }));
    render(<SaleScreen api={a} />);
    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    await act(async () => {});
    const dialog = screen.getByRole("dialog", { name: /choose the batch/i });
    expect(within(dialog).getByRole("alert").textContent).toMatch(/recalled.*B1/i);
    const recalled = within(dialog).getByRole("button", { name: /B1/ }) as HTMLButtonElement;
    expect(recalled.disabled).toBe(true);
    expect(recalled.textContent).toMatch(/recalled: do not sell/i);
    fireEvent.click(recalled);
    expect(screen.queryByRole("group", { name: /panadol/i })).toBeNull();

    // The shell refuses a batch recalled since it was added; the bill is kept.
    fireEvent.click(within(dialog).getByRole("button", { name: /B2/ }));
    fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
    await act(async () => {});
    expect(screen.getByRole("alert").textContent).toMatch(/recalled/i);
    expect(screen.getByRole("group", { name: /panadol/i })).toBeTruthy();
  });

  it("test_SAF_1_recall_warning_shown_when_product_added", async () => {
    render(<SaleScreen api={api()} />);
    fireEvent.click(await screen.findByRole("button", { name: /brufen/i }));
    await act(async () => {});
    expect(screen.queryByRole("dialog", { name: /choose the batch/i }), "nothing on record to pick").toBeNull();
    expect(screen.getByRole("group", { name: /brufen/i })).toBeTruthy();
    const warning = screen.getByRole("status").textContent ?? "";
    expect(warning).toMatch(/Q-7/);
    expect(warning, "already pulled").not.toMatch(/OLD-1/);
  });

  it("test_SAF_1_recalled_scan_refused", async () => {
    render(<SaleScreen api={api()} businessDate="2026-12-10" />);
    await screen.findByRole("button", { name: /brufen/i });

    await scan("]d201089012345678911729063010old-1");
    expect(screen.getByRole("alert").textContent).toMatch(/recalled/i);
    expect(screen.queryByRole("group", { name: /brufen/i })).toBeNull();

    // Another batch of the same medicine: the scan names the pack, so there is no warning.
    await scan("]d201089012345678911729063010B9");
    expect(screen.getByRole("group", { name: /brufen/i }).textContent).toMatch(/Batch B9/);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(screen.queryByRole("status")).toBeNull();
  });
});
