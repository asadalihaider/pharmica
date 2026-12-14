// Slice 9 (Q-126): the counter's top bar in the approved POS design (docs/design/pos/Main.dc.html),
// tested through `App` with the Tauri commands (src-tauri/src/app.rs) replaced by a fake shell.
//
// - SYN-7: "Log out" locks the counter with the existing PIN lock. A "Your account" button opens a
//   menu with a "Log out" item (role="menuitem"); choosing it calls the shell's `lock` command and
//   shows the lock screen (its "PIN" field) until a cashier unlocks it again.
// - SYN-5: a "Sync status" button shows how many bills are waiting to upload, from the shell's
//   `status` command, which gains `bills_waiting`: the number of documents the shell holds that the
//   server has not acknowledged yet. With 0 it says the counter is synced. The sync status offers a
//   "Sync now" button that calls the shell's `sync` command, after which the count is read again.
//
// The fake shell answers: identity, tick and is_locked (the lock state), touch, status,
// may_change_settings (false), catalog ([]), current_shift (null), cashiers (one cashier), lock,
// unlock (PIN 2468), sync (uploads everything); any other command resolves to null.
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const shell = vi.hoisted(() => ({
  locked: false,
  waiting: 0,
  commands: [] as string[],
}));

vi.mock("@tauri-apps/api/core", () => ({
  invoke: vi.fn(async (command: string, args?: Record<string, unknown>) => {
    shell.commands.push(command);
    switch (command) {
      case "identity":
        return { device_id: 7, branch_code: "B2", device_code: "W3", install_epoch: 2, device_token: "t" };
      case "tick":
      case "is_locked":
        return shell.locked;
      case "status":
        return {
          journal_status: "ok",
          journal_status_since: "2026-12-13T09:00:00+05:00",
          lease_lapsed: false,
          bills_waiting: shell.waiting,
        };
      case "may_change_settings":
        return false;
      case "catalog":
        return [];
      case "cashiers":
        return [{ user_id: 5, name: "Sana Khan", role: "cashier" }];
      case "lock":
        shell.locked = true;
        return null;
      case "unlock":
        if (args?.userId !== 5 || args?.pin !== "2468") throw new Error("wrong cashier or PIN");
        shell.locked = false;
        return null;
      case "sync":
        shell.waiting = 0;
        return null;
      default:
        return null;
    }
  }),
}));

import { App } from "./App";

beforeEach(() => {
  shell.locked = false;
  shell.waiting = 0;
  shell.commands = [];
});

afterEach(cleanup);

describe("App (slice 9)", () => {
  it("test_SYN_7_log_out_locks_the_counter", async () => {
    render(<App />);
    await act(async () => {});

    // Unlocked: no lock screen.
    fireEvent.click(await screen.findByRole("button", { name: /your account/i }));
    expect(screen.queryByLabelText(/^pin/i)).toBeNull();

    fireEvent.click(await screen.findByRole("menuitem", { name: /log out/i }));
    await act(async () => {});

    expect(shell.commands).toContain("lock");
    expect(shell.locked).toBe(true);
    expect(await screen.findByLabelText(/^pin/i)).toBeTruthy();
  });

  it("test_SYN_5_sync_status_shows_bills_waiting", async () => {
    shell.waiting = 2;
    render(<App />);
    await act(async () => {});

    const status = await screen.findByRole("button", { name: /sync status/i });
    await waitFor(() => expect(status.textContent).toMatch(/\b2\b/));
    expect(status.textContent).toMatch(/upload|waiting/i);

    // Syncing uploads them; the status then shows nothing waiting.
    fireEvent.click(status);
    fireEvent.click(await screen.findByRole("button", { name: /sync now/i }));
    await act(async () => {});
    expect(shell.commands).toContain("sync");
    await waitFor(() =>
      expect(screen.getByRole("button", { name: /sync status/i }).textContent).toMatch(/synced/i),
    );
    expect(screen.getByRole("button", { name: /sync status/i }).textContent).not.toMatch(/upload|waiting/i);
  });
});
