// Slice 22b: what the counter captures before a sale (RX-1, RX-4, SAF-4, PRM-3; Q-234 to Q-239).
//
// The shell enforces all of it (its Rust tests cover that) and refuses with "medicines_not_checked",
// "prescription_required: ..." or "batch_required: ...". The screen:
// - shows one checkbox "Medicines checked" above Pay while a line has `capture_level`
//   "acknowledgement" or is not in the catalog, and sends `medicines_checked: true`. Adding another
//   medicine unticks it;
// - shows "Add prescription" while a line needs one ("prescription_reference" or "full_record"). The
//   dialog "Prescription" asks only for what the lines need; its fields go out once as `prescription`.
//   "Different prescription" on a line opens the same dialog for that line (`lines[].prescription`);
// - fills the prescriber from `api.searchPrescribers(text)`;
// - for a `controlled` product the pick offers "Batch number" and "Expiry (MM/YYYY)" in place of "Not in
//   this list", sent as { kind: "typed", number, expiry } with the last day of the month;
// - shows who dispensed a controlled line; "Change" asks another user for their own PIN
//   (`api.confirmDispenser(user_id, pin)`) and sends `dispensed_by_user_id`.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";

afterEach(cleanup);

const pack = (id: number, name: string, capture_level: string, controlled = false) => ({
  pack_id: id + 100,
  product_id: id,
  name,
  gtin: null,
  pack_units: 1,
  pack_price_paisa: 100,
  batch_question: controlled,
  capture_level,
  controlled,
});

const catalog = [
  pack(11, "Panadol", "none"),
  pack(12, "Tonic", "acknowledgement"),
  pack(13, "Augmentin", "prescription_reference"),
  pack(14, "Ciplox", "prescription_reference"),
  pack(15, "Xanax", "full_record", true),
];

const saved = { receipt_number: "B2-W3-E2-000001", printed: true };

function api(completeSale = vi.fn(async (_sale: unknown) => saved)) {
  return {
    catalog: vi.fn(async () => catalog),
    completeSale,
    batchesForPick: vi.fn(async (_productId: number) => [{ batch_id: 1, number: "X-1", expiry: "2028-06-30", printed_mrp_paisa: 100, expired: false, expiring: false }]),
    searchPrescribers: vi.fn(async (_query: string) => [{ name: "Dr Saima Akhtar", registration_number: "12345-P" }]),
    cashiers: vi.fn(async () => [
      { user_id: 5, name: "Sana", role: "cashier" },
      { user_id: 9, name: "Imran", role: "qp" },
    ]),
    confirmDispenser: vi.fn(async (_userId: number, _pin: string) => undefined),
  };
}

type Api = ReturnType<typeof api>;

const add = async (name: RegExp) => {
  fireEvent.click(await screen.findByRole("button", { name }));
  await act(async () => {});
};
const click = async (name: RegExp, inside: HTMLElement = document.body) => {
  fireEvent.click(within(inside).getByRole("button", { name }));
  await act(async () => {});
};
const pay = () => click(/^pay(?!ment)/i);
const type = (inside: HTMLElement, label: RegExp, value: string) => fireEvent.change(within(inside).getByLabelText(label), { target: { value } });
const dialog = () => screen.getByRole("dialog", { name: /^prescription$/i });
const tick = () => screen.queryByRole("checkbox", { name: /medicines checked/i }) as HTMLInputElement | null;
const sent = (a: Api) => a.completeSale.mock.calls[0][0] as Record<string, unknown> & { lines: Record<string, unknown>[] };

describe("slice 22b: prescriptions at the counter", () => {
  it("test_RX_1_one_tap_covers_every_line", async () => {
    const a = api();
    render(<SaleScreen api={a} cashierUserId={5} />);
    await add(/panadol/i);
    expect(tick(), "nothing to check").toBeNull();

    await add(/tonic/i);
    expect(tick()!.checked).toBe(false);
    await pay();
    expect(a.completeSale, "refused without the tap").not.toHaveBeenCalled();
    expect(screen.getByRole("alert").textContent).toMatch(/medicines checked/i);
    expect(tick()!.getAttribute("aria-invalid")).toBe("true");

    fireEvent.click(tick()!);
    // Another medicine after the tap has not been checked.
    await click(/one more/i, screen.getByRole("group", { name: "Tonic" }));
    await add(/tonic/i);
    expect(tick()!.checked).toBe(false);
    fireEvent.click(tick()!);
    await pay();
    expect(sent(a).medicines_checked).toBe(true);
    expect(tick(), "the next bill starts unticked").toBeNull();
  });

  it("test_RX_1_prescription_entered_once_for_the_bill", async () => {
    const a = api();
    render(<SaleScreen api={a} cashierUserId={5} />);
    await add(/augmentin/i);
    await add(/ciplox/i);
    await pay();
    expect(a.completeSale).not.toHaveBeenCalled();
    expect(screen.getByRole("alert").textContent).toMatch(/prescription/i);

    await click(/add prescription/i);
    expect(within(dialog()).queryByLabelText(/patient/i), "only a controlled line needs a patient").toBeNull();
    type(dialog(), /prescriber/i, "saima");
    await act(async () => {
      await new Promise((r) => setTimeout(r, 200));
    });
    expect(a.searchPrescribers).toHaveBeenLastCalledWith("saima");
    await click(/dr saima akhtar/i, dialog());
    type(dialog(), /prescription number/i, "OPD-4411");
    await click(/^save$/i, dialog());
    expect(screen.queryByRole("dialog")).toBeNull();

    await pay();
    expect(sent(a).prescription).toMatchObject({ prescriber_name: "Dr Saima Akhtar", prescription_number: "OPD-4411" });
    expect(sent(a).lines.every((l) => !("prescription" in l))).toBe(true);
    expect(sent(a)).not.toHaveProperty("medicines_checked");
    expect(sent(a)).not.toHaveProperty("dispensed_by_user_id");
  });

  it("test_RX_1_line_with_its_own_prescription", async () => {
    const a = api();
    render(<SaleScreen api={a} cashierUserId={5} />);
    await add(/augmentin/i);
    await add(/ciplox/i);
    await click(/add prescription/i);
    type(dialog(), /prescriber/i, "Dr Saima");
    type(dialog(), /prescription number/i, "1");
    await click(/^save$/i, dialog());

    await click(/different prescription/i, screen.getByRole("group", { name: "Ciplox" }));
    type(dialog(), /prescriber/i, "Dr Imran");
    type(dialog(), /prescription number/i, "2026-12-09");
    await click(/^save$/i, dialog());
    expect(screen.getByRole("group", { name: "Ciplox" }).textContent).toMatch(/Dr Imran/);

    await pay();
    expect(sent(a).prescription).toMatchObject({ prescriber_name: "Dr Saima" });
    expect(sent(a).lines[0]).not.toHaveProperty("prescription");
    expect(sent(a).lines[1].prescription).toMatchObject({ prescriber_name: "Dr Imran", prescription_number: "2026-12-09" });
  });

  it("test_RX_1_missing_fields_marked", async () => {
    const a = api();
    render(<SaleScreen api={a} cashierUserId={5} />);
    await add(/xanax/i);
    await click(/X-1/, screen.getByRole("dialog"));
    await click(/add prescription/i);
    expect(within(dialog()).queryByLabelText(/prescription number/i), "no reference line on the bill").toBeNull();
    const fields: [RegExp, string][] = [
      [/prescriber/i, "Dr Saima Akhtar"],
      [/registration number/i, "12345-P"],
      [/patient's name/i, "Zubaida Khatoon"],
      [/patient's address/i, "14 Canal Road"],
      [/directions/i, "One at night"],
      [/original prescription/i, "REG-88"],
    ];
    for (const [label, value] of fields) {
      await click(/^save$/i, dialog());
      const input = within(dialog()).getByLabelText(label);
      expect(input.getAttribute("aria-invalid"), String(label)).toBe("true");
      expect(document.activeElement).toBe(input);
      fireEvent.change(input, { target: { value } });
    }
    await click(/^save$/i, dialog());
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.body.textContent, "the patient is not shown on the bill").not.toMatch(/Zubaida|Canal Road/);

    // An antibiotic added later needs the number too: refused until it is entered.
    await add(/augmentin/i);
    await pay();
    expect(a.completeSale).not.toHaveBeenCalled();
    await click(/dr saima akhtar/i);
    expect((within(dialog()).getByLabelText(/patient's name/i) as HTMLInputElement).value, "what was typed is kept").toBe("Zubaida Khatoon");
    type(dialog(), /prescription number/i, "OPD-1");
    await click(/^save$/i, dialog());
    await pay();
    expect(sent(a).prescription).toEqual({
      prescriber_name: "Dr Saima Akhtar",
      registration_number: "12345-P",
      prescription_number: "OPD-1",
      patient_name: "Zubaida Khatoon",
      patient_address: "14 Canal Road",
      directions: "One at night",
      original_reference: "REG-88",
    });
  });

  it("test_SAF_4_batch_typed_from_the_pack", async () => {
    const a = api();
    render(<SaleScreen api={a} cashierUserId={5} businessDate="2026-12-22" />);
    await add(/xanax/i);
    const pick = screen.getByRole("dialog", { name: /choose the batch/i });
    expect(within(pick).queryByRole("button", { name: /not in this list/i })).toBeNull();

    const use = () => click(/use this batch/i, pick);
    await use();
    expect(within(pick).getByLabelText(/batch number/i).getAttribute("aria-invalid")).toBe("true");
    type(pick, /batch number/i, "N-9");
    for (const bad of ["", "13/2027", "2027", "11/2026"]) {
      type(pick, /expiry/i, bad);
      await use();
      expect(within(pick).getByLabelText(/expiry/i).getAttribute("aria-invalid"), bad).toBe("true");
    }
    type(pick, /expiry/i, "02/2028");
    await use();
    expect(screen.getByRole("group", { name: "Xanax" }).textContent).toMatch(/Batch N-9 · Exp 02\/2028/);

    await click(/add prescription/i);
    for (const input of within(dialog()).getAllByRole("textbox")) fireEvent.change(input, { target: { value: "x" } });
    await click(/^save$/i, dialog());
    await pay();
    expect(sent(a).lines[0].batch).toEqual({ kind: "typed", number: "N-9", expiry: "2028-02-29" });
  });

  it("test_PRM_3_another_dispenser_needs_their_pin", async () => {
    const a = api();
    a.confirmDispenser.mockRejectedValueOnce(new Error("wrong cashier or PIN"));
    render(<SaleScreen api={a} cashierUserId={5} />);
    await add(/xanax/i);
    await click(/X-1/, screen.getByRole("dialog"));
    await click(/add prescription/i);
    for (const input of within(dialog()).getAllByRole("textbox")) fireEvent.change(input, { target: { value: "x" } });
    await click(/^save$/i, dialog());

    await click(/change who dispensed/i);
    const who = screen.getByRole("dialog", { name: /who dispensed/i });
    await act(async () => {});
    fireEvent.change(within(who).getByLabelText(/^name$/i), { target: { value: "9" } });
    type(who, /pin/i, "0000");
    await click(/confirm/i, who);
    expect(within(who).getByRole("alert").textContent).toMatch(/wrong pin/i);
    type(who, /pin/i, "1357");
    await click(/confirm/i, who);
    expect(a.confirmDispenser).toHaveBeenLastCalledWith(9, "1357");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.body.textContent).toMatch(/dispensed by Imran/i);

    // The counter was locked since: the shell has forgotten them, so the PIN is asked again.
    a.completeSale.mockRejectedValueOnce(new Error("not allowed: the person who dispensed must enter their own PIN"));
    await pay();
    expect(screen.getByRole("alert").textContent).toMatch(/PIN/);
    expect(document.body.textContent).not.toMatch(/dispensed by Imran/i);
    expect((a.completeSale.mock.calls[0][0] as { dispensed_by_user_id?: number }).dispensed_by_user_id).toBe(9);
  });
});
