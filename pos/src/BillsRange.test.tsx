// Bills screen, custom date range (SYN-5; owner testing slice 12, 2026-12-15): next to Today and
// Yesterday, "Custom range" opens a calendar; there is no This week (owner, 2026-12-15). The first day picked is From, the
// second To (either order), and the list shows the bills of those business dates. The chosen range
// shows as "From – To" with a clear button that goes back to Today. Days after today cannot be
// picked.
//
// Calendar: role "dialog" named "Pick dates"; each day a button named by its date
// ("13 Dec 2026"); "Previous month" and "Next month".
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { BillsScreen } from "./BillsScreen";

const today = "2026-12-15";

function bill(n: number, date: string) {
  return {
    doc_id: `d${n}`,
    receipt_number: `B1-W1-E1-00000${n}`,
    device_sequence: n,
    occurred_at: `${date}T10:00:00+05:00`,
    business_date: date,
    total_paisa: 100 * n,
    synced: true,
  };
}

const bills = [bill(4, "2026-12-15"), bill(3, "2026-12-13"), bill(2, "2026-12-01"), bill(1, "2026-11-28")];

function api() {
  return { bills: vi.fn(async () => bills), detail: vi.fn(() => new Promise(() => undefined)), reprint: vi.fn(async () => undefined) };
}

function listed(): string[] {
  return ["B1-W1-E1-000004", "B1-W1-E1-000003", "B1-W1-E1-000002", "B1-W1-E1-000001"].filter((r) =>
    // The list's rows are the bill buttons that can be selected (aria-pressed).
    screen.queryAllByRole("button", { name: new RegExp(r) }).some((b) => b.hasAttribute("aria-pressed")),
  );
}

afterEach(cleanup);

describe("Bills custom range", () => {
  it("test_SYN_5_bills_custom_date_range", async () => {
    render(<BillsScreen api={api() as never} businessDate={today} />);
    await act(async () => {});
    expect(listed()).toEqual(["B1-W1-E1-000004"]);

    // Only Today, Yesterday and Custom range.
    expect(screen.queryByRole("button", { name: /this week/i })).toBeNull();
    const group = screen.getByRole("group", { name: /when/i });
    expect(within(group).getAllByRole("button").map((b) => b.textContent)).toEqual(["Today", "Yesterday", "Custom range"]);

    fireEvent.click(screen.getByRole("button", { name: /custom range/i }));
    const calendar = screen.getByRole("dialog", { name: /pick dates/i });
    // Later days cannot be picked.
    expect((within(calendar).getByRole("button", { name: "16 Dec 2026" }) as HTMLButtonElement).disabled).toBe(true);
    // Picked in either order: To first, then From.
    fireEvent.click(within(calendar).getByRole("button", { name: "15 Dec 2026" }));
    fireEvent.click(within(calendar).getByRole("button", { name: "13 Dec 2026" }));
    expect(screen.queryByRole("dialog", { name: /pick dates/i })).toBeNull();
    expect(screen.getByText("13 Dec 2026 – 15 Dec 2026")).toBeTruthy();
    expect(listed()).toEqual(["B1-W1-E1-000004", "B1-W1-E1-000003"]);

    // Across months.
    fireEvent.click(screen.getByRole("button", { name: /custom range/i }));
    const again = screen.getByRole("dialog", { name: /pick dates/i });
    fireEvent.click(within(again).getByRole("button", { name: /previous month/i }));
    fireEvent.click(within(again).getByRole("button", { name: "28 Nov 2026" }));
    fireEvent.click(within(again).getByRole("button", { name: /next month/i }));
    fireEvent.click(within(again).getByRole("button", { name: "1 Dec 2026" }));
    expect(listed()).toEqual(["B1-W1-E1-000002", "B1-W1-E1-000001"]);

    // Clear goes back to Today.
    fireEvent.click(screen.getByRole("button", { name: /clear dates/i }));
    expect(screen.queryByText(/– 1 Dec 2026/)).toBeNull();
    expect(listed()).toEqual(["B1-W1-E1-000004"]);
  });
});
