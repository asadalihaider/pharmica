// Q-143 (owner, 2026-12-14): sync by itself, the Bills screen after a sync, and where the
// "journal on this computer's own disk" warning shows. Tested through `App` with the Tauri
// commands (src-tauri/src/app.rs) replaced by a fake shell.
//
// - SYN-5: the app calls the shell's `sync` command right after each saved sale (and pay-out and
//   shift close), and every 60 seconds while the counter is open. A failed or offline attempt is
//   silent (no role="alert", the error text is not on the screen while the sync popover is
//   closed) and is tried again next time. "Sync now" stays.
// - SYN-5: screens that list documents read them again after every sync: the Bills screen calls
//   the shell's `bills` command again.
// - SYN-2 (Q-140, Q-143): the shell's `status` gains `journal_same_volume` (true while the
//   journal folder is on the database's disk) and `journal_folder` (the folder set, or null).
//   With `journal_same_volume` true and the journal "ok", the main screen shows no warning about
//   it; the sync popover (opened by the "Sync status" button) shows it in its Journal backup row,
//   in words that say the journal is on this computer's own (or same) disk.
//
// Q-145: the Bills filters (Today first) go by the business date: the open shift's business
// date, or the last shift's when none is open. The fake shift and the fake bills carry the same
// business date, BUSINESS_DATE, which is not the calendar date the test runs on.
//
// The fake shell answers: identity, tick and is_locked (unlocked), touch, status,
// may_change_settings (true), catalog (Panadol, one pack), current_shift (an open shift whose
// business_date is BUSINESS_DATE), today_sales (the bills made, business_date BUSINESS_DATE),
// cashiers (a manager), current_user_id, complete_sale (a receipt), bills (the bills made, `synced` once a
// sync has run after them), sync (fails with "network down" while `syncFails`); any other
// command resolves to null.
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const { BUSINESS_DATE } = vi.hoisted(() => ({ BUSINESS_DATE: "2026-12-10" }));

const shell = vi.hoisted(() => ({
  commands: [] as string[],
  syncFails: false,
  sameVolume: false,
  bills: [] as { doc_id: string; receipt_number: string; device_sequence: number; occurred_at: string; business_date: string; total_paisa: number; synced: boolean }[],
}));

vi.mock("@tauri-apps/plugin-dialog", () => ({ open: vi.fn(async () => null) }));

vi.mock("@tauri-apps/api/core", () => ({
  invoke: vi.fn(async (command: string) => {
    shell.commands.push(command);
    switch (command) {
      case "identity":
        return { device_id: 7, branch_code: "B2", device_code: "W3", install_epoch: 2, device_token: "t" };
      case "tick":
      case "is_locked":
        return false;
      case "status":
        return {
          journal_status: "ok",
          journal_status_since: "2026-12-14T09:00:00+05:00",
          journal_folder: shell.sameVolume ? "/Users/owner/PharmicaJournal" : "/Volumes/STICK/Journal",
          journal_same_volume: shell.sameVolume,
          lease_lapsed: false,
          bills_waiting: shell.bills.filter((b) => !b.synced).length,
        };
      case "may_change_settings":
        return true;
      case "catalog":
        return [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000, form: "tablet", pinned_at: null }];
      case "current_shift":
        return {
          shift_id: "0193b1f0-0000-7000-8000-000000000009",
          opened_at: `${BUSINESS_DATE}T08:00:00+05:00`,
          opening_float_paisa: 500000,
          business_date: BUSINESS_DATE,
        };
      case "today_sales":
        return {
          business_date: BUSINESS_DATE,
          bill_count: shell.bills.length,
          total_paisa: shell.bills.reduce((sum, b) => sum + b.total_paisa, 0),
          tenders: shell.bills.length === 0 ? [] : [{ method: "cash", amount_paisa: shell.bills.length * 1000 }],
        };
      case "cashiers":
        return [{ user_id: 8, name: "Bilal Manager", role: "manager" }];
      case "current_user_id":
        return 8;
      case "complete_sale": {
        const n = shell.bills.length + 1;
        const receipt_number = `B2-W3-E2-${String(n).padStart(6, "0")}`;
        shell.bills.unshift({
          doc_id: `doc-${n}`,
          receipt_number,
          device_sequence: n,
          occurred_at: `${BUSINESS_DATE}T10:00:00+05:00`,
          business_date: BUSINESS_DATE,
          total_paisa: 1000,
          synced: false,
        });
        return { receipt_number, printed: true };
      }
      case "bills":
        return shell.bills.map((b) => ({ ...b }));
      case "sync":
        if (shell.syncFails) throw new Error("network down");
        for (const b of shell.bills) b.synced = true;
        return null;
      default:
        return null;
    }
  }),
}));

import { App } from "./App";

beforeEach(() => {
  shell.commands = [];
  shell.syncFails = false;
  shell.sameVolume = false;
  shell.bills = [];
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

function count(command: string): number {
  return shell.commands.filter((c) => c === command).length;
}

/** Lets pending promises and effects run (fake timers or not). */
async function settle() {
  for (let i = 0; i < 5; i++) await act(async () => {});
}

async function advance(ms: number) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms);
  });
  await settle();
}

describe("App sync and journal warning (Q-143)", () => {
  it("test_SYN_5_sync_runs_after_sale_and_on_interval", async () => {
    vi.useFakeTimers();
    render(<App />);
    await settle();

    // A cash sale.
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    await settle();
    const beforeSale = count("sync");
    fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
    await settle();
    expect(count("complete_sale")).toBe(1);
    expect(count("sync")).toBeGreaterThan(beforeSale);

    // Every 60 seconds.
    const afterSale = count("sync");
    await advance(61_000);
    expect(count("sync")).toBeGreaterThan(afterSale);

    // A failing sync is silent and tried again next time.
    shell.syncFails = true;
    const beforeFailure = count("sync");
    await advance(61_000);
    expect(count("sync")).toBeGreaterThan(beforeFailure);
    expect(screen.queryAllByRole("alert")).toHaveLength(0);
    expect(document.body.textContent ?? "").not.toMatch(/network down/i);
    const afterFailure = count("sync");
    await advance(61_000);
    expect(count("sync")).toBeGreaterThan(afterFailure);
    expect(document.body.textContent ?? "").not.toMatch(/network down/i);
  });

  it("test_SYN_5_bills_screen_refreshes_after_sync", async () => {
    render(<App />);
    await settle();
    // A bill made before opening the Bills screen, not yet synced.
    shell.syncFails = true;
    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    await settle();
    fireEvent.click(screen.getByRole("button", { name: /^pay(?!ment)/i }));
    await settle();
    shell.syncFails = false;

    fireEvent.click(screen.getByRole("button", { name: /^bills$/i }));
    await settle();
    await waitFor(() => expect(count("bills")).toBeGreaterThan(0));
    await waitFor(() => expect(screen.getAllByText(/B2-W3-E2-000001/).length).toBeGreaterThan(0));
    const read = count("bills");
    const before = document.querySelector(".content")?.textContent ?? document.body.textContent;

    // Sync now: the server takes the bill, and the Bills screen reads the list again.
    fireEvent.click(screen.getByRole("button", { name: /sync status/i }));
    fireEvent.click(await screen.findByRole("button", { name: /sync now/i }));
    await settle();
    expect(count("sync")).toBeGreaterThan(0);
    await waitFor(() => expect(count("bills")).toBeGreaterThan(read));
    await waitFor(() =>
      expect(document.querySelector(".content")?.textContent ?? document.body.textContent).not.toBe(before),
    );
  });

  it("test_SYN_2_same_disk_journal_warning_in_sync_popover_not_on_main_screen", async () => {
    shell.sameVolume = true;
    render(<App />);
    await settle();
    await waitFor(() => expect(count("status")).toBeGreaterThan(0));
    await settle();

    // Not on the main screen.
    expect(document.body.textContent ?? "").not.toMatch(/(own|same) disk/i);

    // In the sync popover's Journal backup row.
    fireEvent.click(screen.getByRole("button", { name: /sync status/i }));
    await settle();
    expect(screen.getByText(/journal backup/i)).toBeTruthy();
    await waitFor(() => expect(document.body.textContent ?? "").toMatch(/(own|same) disk/i));

    // Closed again: gone from view.
    fireEvent.click(screen.getByRole("button", { name: /sync status/i }));
    await settle();
    expect(document.body.textContent ?? "").not.toMatch(/(own|same) disk/i);
  });
});
