// Q-146 (owner, 2026-12-14; SYN-5): the store's name from /sync/state (`store_name`, kept by the
// shell) shows as designed: "<store name> · <counter>" in the top bar's BRANCH label
// (Main.dc.html: "Demo Pharmacy · W1") and the store name on the lock screen (Lock.dc.html).
// Tested through `App` with a fake shell whose `status` command carries `store_name`.
//
// The fake shell answers: identity (B2 · W3), tick and is_locked (the lock state), touch,
// status (with store_name "Acme Pharmacy"), may_change_settings (false), catalog ([]),
// current_shift (null), cashiers (one cashier), current_user_id; any other command resolves
// to null.
import { act, cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

const shell = vi.hoisted(() => ({ locked: true }));

vi.mock("@tauri-apps/plugin-dialog", () => ({ open: vi.fn(async () => null) }));

vi.mock("@tauri-apps/api/core", () => ({
  invoke: vi.fn(async (command: string) => {
    switch (command) {
      case "identity":
        return { device_id: 7, branch_code: "B2", device_code: "W3", install_epoch: 2, device_token: "t" };
      case "tick":
      case "is_locked":
        return shell.locked;
      case "status":
        return {
          journal_status: "ok",
          journal_status_since: "2026-12-14T09:00:00+05:00",
          journal_folder: "/Volumes/STICK/Journal",
          journal_same_volume: false,
          lease_lapsed: false,
          bills_waiting: 0,
          store_name: "Acme Pharmacy",
        };
      case "may_change_settings":
        return false;
      case "catalog":
        return [];
      case "cashiers":
        return [{ user_id: 5, name: "Sana Khan", role: "cashier" }];
      case "current_user_id":
        return 5;
      default:
        return null;
    }
  }),
}));

import { App } from "./App";

afterEach(cleanup);

/** Elements showing the text that are not inside a hidden part of the window. */
function visible(text: RegExp): HTMLElement[] {
  return screen.queryAllByText(text).filter((el) => el.closest("[hidden]") === null);
}

describe("Store name (Q-146)", () => {
  it("test_SYN_5_store_name_on_top_bar_and_lock_screen", async () => {
    // Locked: the lock screen shows the store's name.
    shell.locked = true;
    render(<App />);
    await act(async () => {});
    await waitFor(() => expect(visible(/acme pharmacy/i).length).toBeGreaterThan(0));
    cleanup();

    // Unlocked: the top bar's BRANCH label reads "Acme Pharmacy · W3".
    shell.locked = false;
    render(<App />);
    await act(async () => {});
    await waitFor(() => expect(visible(/acme pharmacy\s*·\s*w3/i).length).toBeGreaterThan(0));
  });
});
