// Slice 9, added round (SYN-2; Q-135, owner 2026-12-14): choosing the journal folder in the POS
// settings with a folder picker, tested through `App` with the Tauri commands
// (src-tauri/src/app.rs) replaced by a fake shell and the Tauri dialog plugin replaced by a mock.
//
// - The "POS settings" dialog, opened by an owner or manager (Q-088: `may_change_settings` true),
//   has a "Choose folder" button. It calls `open` from `@tauri-apps/plugin-dialog` (the official
//   Tauri dialog plugin, owner-approved in Q-135; added by the implementer) with
//   `directory: true`, and passes the chosen path unchanged to the shell's existing
//   `set_journal_folder` command as `{ folder }`, which keeps its own checks (Q-077, Q-088).
// - Cancelling the picker (it resolves to null) sets nothing.
// - There is no free-text field for the journal folder path.
//
// Q-143 (owner, 2026-12-14): once a folder is set, the settings show the chosen folder (the
// shell's `status` gains `journal_folder`: the folder set, or null when none) with a "Change"
// button that opens the same folder picker; "Choose folder" shows only when none is set.
//
// The fake shell answers: identity, tick and is_locked (unlocked), touch, status,
// may_change_settings (true), catalog ([]), current_shift (null), cashiers (a manager),
// current_user_id (the manager), set_journal_folder (records the folder); any other command
// resolves to null.
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const shell = vi.hoisted(() => ({
  commands: [] as { command: string; args?: Record<string, unknown> }[],
  picked: "E:\\PharmicaJournal" as string | null,
  folder: null as string | null,
}));

const dialog = vi.hoisted(() => ({
  open: vi.fn(async (_options?: Record<string, unknown>) => shell.picked),
}));

vi.mock("@tauri-apps/plugin-dialog", () => ({ open: dialog.open }));

vi.mock("@tauri-apps/api/core", () => ({
  invoke: vi.fn(async (command: string, args?: Record<string, unknown>) => {
    shell.commands.push({ command, args });
    switch (command) {
      case "identity":
        return { device_id: 7, branch_code: "B2", device_code: "W3", install_epoch: 2, device_token: "t" };
      case "tick":
      case "is_locked":
        return false;
      case "status":
        return {
          journal_status: "missing",
          journal_status_since: "2026-12-14T09:00:00+05:00",
          lease_lapsed: false,
          bills_waiting: 0,
          journal_folder: shell.folder,
          journal_same_volume: false,
        };
      case "may_change_settings":
        return true;
      case "catalog":
        return [];
      case "cashiers":
        return [{ user_id: 8, name: "Bilal Manager", role: "manager" }];
      case "current_user_id":
        return 8;
      default:
        return null;
    }
  }),
}));

import { App } from "./App";

beforeEach(() => {
  shell.commands = [];
  shell.picked = "E:\\PharmicaJournal";
  shell.folder = null;
  dialog.open.mockClear();
});

afterEach(cleanup);

function journalCalls() {
  return shell.commands.filter((c) => c.command === "set_journal_folder");
}

async function openSettings(): Promise<HTMLElement> {
  render(<App />);
  await act(async () => {});
  fireEvent.click(await screen.findByRole("button", { name: /pos settings/i }));
  return screen.findByRole("dialog", { name: /pos settings/i });
}

describe("POS settings (slice 9, added round)", () => {
  it("test_SYN_2_journal_folder_chosen_with_folder_picker", async () => {
    let settings = await openSettings();

    // No typed path.
    expect(within(settings).queryByRole("textbox", { name: /journal/i })).toBeNull();

    // Choose folder: the system folder picker, then the shell's set_journal_folder with that path.
    fireEvent.click(within(settings).getByRole("button", { name: /choose folder/i }));
    await act(async () => {});
    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(dialog.open.mock.calls[0][0]).toEqual(expect.objectContaining({ directory: true }));
    await waitFor(() => expect(journalCalls()).toHaveLength(1));
    expect(journalCalls()[0].args).toEqual({ folder: "E:\\PharmicaJournal" });

    // Cancelled: nothing is set.
    cleanup();
    shell.commands = [];
    shell.picked = null;
    settings = await openSettings();
    fireEvent.click(within(settings).getByRole("button", { name: /choose folder/i }));
    await act(async () => {});
    expect(dialog.open).toHaveBeenCalledTimes(2);
    expect(journalCalls()).toHaveLength(0);
  });

  it("test_SYN_2_settings_show_chosen_journal_folder_with_change_button", async () => {
    shell.folder = "D:\\Backups\\Journal";
    shell.picked = "F:\\NewStick";
    const settings = await openSettings();

    // The chosen folder is shown, with "Change"; no "Choose folder".
    await waitFor(() => expect(within(settings).getByText(/D:\\Backups\\Journal/)).toBeTruthy());
    expect(within(settings).queryByRole("button", { name: /choose folder/i })).toBeNull();
    expect(within(settings).queryByRole("textbox", { name: /journal/i })).toBeNull();

    fireEvent.click(within(settings).getByRole("button", { name: /^change/i }));
    await act(async () => {});
    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(dialog.open.mock.calls[0][0]).toEqual(expect.objectContaining({ directory: true }));
    await waitFor(() => expect(journalCalls()).toHaveLength(1));
    expect(journalCalls()[0].args).toEqual({ folder: "F:\\NewStick" });
  });
});
