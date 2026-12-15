// SYN-8 (Q-159): a shift left open over several days. When the open shift's business date is
// earlier than the PC's date, the counter warns the cashier to close it and open today's shift,
// with a button to the Shift screen. Selling is not blocked.
//
// The component under test: `OldShiftBanner` from `./StatusBanners`, with props
//   businessDate: the open shift's business date (YYYY-MM-DD), or null when no shift is open
//   today: the PC's date (YYYY-MM-DD)
//   onOpenShift(): goes to the Shift screen
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { OldShiftBanner } from "./StatusBanners";

afterEach(cleanup);

describe("OldShiftBanner", () => {
  it("test_SYN_8_counter_warns_when_open_shift_is_from_an_earlier_day", () => {
    const onOpenShift = vi.fn();
    const { rerender } = render(<OldShiftBanner businessDate="2026-12-13" today="2026-12-15" onOpenShift={onOpenShift} />);
    const banner = screen.getByTestId("old-shift-banner");
    expect(banner.textContent).toContain("This shift opened on 13 Dec 2026. Close it and open today's shift.");
    fireEvent.click(screen.getByRole("button", { name: /go to shift/i }));
    expect(onOpenShift).toHaveBeenCalledTimes(1);

    // Today's shift, no shift open, or a confirmed date ahead of a wrong PC clock: no warning.
    rerender(<OldShiftBanner businessDate="2026-12-15" today="2026-12-15" onOpenShift={onOpenShift} />);
    expect(screen.queryByTestId("old-shift-banner")).toBeNull();
    rerender(<OldShiftBanner businessDate={null} today="2026-12-15" onOpenShift={onOpenShift} />);
    expect(screen.queryByTestId("old-shift-banner")).toBeNull();
    rerender(<OldShiftBanner businessDate="2026-12-16" today="2026-12-15" onOpenShift={onOpenShift} />);
    expect(screen.queryByTestId("old-shift-banner")).toBeNull();
  });
});
