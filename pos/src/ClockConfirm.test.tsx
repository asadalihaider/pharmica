// SYN-8 (slice 7, Q-081): at shift open, when the PC clock looks wrong, the cashier confirms
// today's date before the shift opens; the confirmed date becomes the shift's business date.
//
// The panel under test: `ShiftPanel` from `./ShiftPanel` (slice 6). Its `api` gains, optional on
// ShiftApi so the slice-6 test still type-checks:
//   checkClock(): Promise<{ looks_wrong: boolean; device_time: string; device_date: string }>
//     the shell's check_clock()
// and `openShift` takes an optional second argument:
//   openShift(opening_float_paisa: number, confirmed_date?: string): Promise<Shift>
//     without a date it is the shell's open_shift, with one open_shift_confirmed.
// UI: "Open shift" first calls checkClock. If the clock looks right the shift opens at once with no
// date. If it looks wrong nothing opens yet: the panel shows the device time it was given, a
// "Today's date" field (type date) and a "Confirm date" button, which opens the shift with that
// date as YYYY-MM-DD.
// Q-145 (owner, 2026-12-14): the "Opening float" field takes whole rupees (with an "Rs" prefix);
// the panel passes paisa, rupees x 100.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ShiftPanel } from "./ShiftPanel";

const opened = { shift_id: "0193b1f0-0000-7000-8000-000000000002", opened_at: "2026-12-08T09:00:00+05:00", opening_float_paisa: 5000 };

function makeApi(looksWrong: boolean) {
  return {
    currentShift: vi.fn(async () => null),
    checkClock: vi.fn(async () => ({
      looks_wrong: looksWrong,
      device_time: "2026-12-08T09:00:00+05:00",
      device_date: "2026-12-08",
    })),
    openShift: vi.fn(async (_float: number, _confirmedDate?: string) => opened),
    recordPayout: vi.fn(async (_payout: unknown) => ({})),
    closeShift: vi.fn(async (_close: unknown) => {
      throw new Error("not in this test");
    }),
  };
}

afterEach(cleanup);

describe("ShiftPanel clock check", () => {
  it("SYN_8 shift open asks to confirm the date when the clock looks wrong", async () => {
    const api = makeApi(true);
    render(<ShiftPanel api={api} />);
    await act(async () => {});

    fireEvent.change(await screen.findByLabelText(/opening float/i), { target: { value: "50" } });
    fireEvent.click(screen.getByRole("button", { name: /open shift/i }));
    await act(async () => {});

    // The clock looks wrong: nothing opens until the cashier confirms the date.
    expect(api.checkClock).toHaveBeenCalledTimes(1);
    expect(api.openShift).not.toHaveBeenCalled();
    expect(screen.getAllByText(/2026-12-08/).length).toBeGreaterThan(0);
    const date = screen.getByLabelText(/today's date/i) as HTMLInputElement;
    expect(date.type).toBe("date");

    fireEvent.change(date, { target: { value: "2026-12-10" } });
    fireEvent.click(screen.getByRole("button", { name: /confirm date/i }));
    await act(async () => {});

    expect(api.openShift).toHaveBeenCalledTimes(1);
    expect(api.openShift).toHaveBeenCalledWith(5000, "2026-12-10");

    // When the clock looks right, the shift opens at once with no date to confirm.
    cleanup();
    const right = makeApi(false);
    render(<ShiftPanel api={right} />);
    await act(async () => {});
    fireEvent.change(await screen.findByLabelText(/opening float/i), { target: { value: "70" } });
    fireEvent.click(screen.getByRole("button", { name: /open shift/i }));
    await act(async () => {});

    expect(right.openShift).toHaveBeenCalledTimes(1);
    expect(right.openShift.mock.calls[0][0]).toBe(7000);
    expect(right.openShift.mock.calls[0][1]).toBeUndefined();
    expect(screen.queryByLabelText(/today's date/i)).toBeNull();
  });
});
