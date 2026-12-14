// Slice 10: My profile, a user's own display name and photo (PRM-1, own name and photo only;
// Q-131, Q-149, Q-150), tested through `App` with the Tauri commands replaced by a fake shell, as
// designed (docs/design/pos/Main.dc.html: the avatar menu and the "My profile" dialog).
//
// - The avatar menu ("Your account" button): the avatar (photo or initials), the user's name,
//   "<Role> · Counter <device code>", "My profile" (enabled now) and "Log out".
// - "My profile" opens a dialog (role="dialog", named "My profile") with a close button (×), the
//   avatar (photo or initials), "Upload photo" ("Remove photo" when there is a photo), the hint
//   "JPG or PNG, shown on every counter" (Q-149), a "Display name" field holding the name,
//   "Your role and PIN are set by the owner or manager in the back office.", Cancel and Save.
// - Save opens the six-dot PIN pad (Q-149): a "PIN" field (type password, at most 6 digits) in
//   the dialog; Enter in it sends. Only then the shell's new command `update_profile` is called
//   with `{ name, photo, pin }` (photo: base64url of the image bytes, or null for none; the shell
//   sends it with the signed-in user's id to POST /users/profile, online only). Nothing is sent
//   before the PIN.
// - The shell's `cashiers` items gain `photo` (base64url or null), from /sync/state.
// - A refusal keeps the dialog open with a role="alert" message: for a wrong PIN (the shell's
//   error "server error 403: wrong_pin") one that speaks of the PIN; offline (the shell's
//   "server unreachable: ...") one that says a connection is needed. Saved: the dialog closes and
//   the new name shows on the avatar.
// - "Remove photo" shows the initials and makes the photo sent null.
//
// The fake shell answers: identity (W3), tick and is_locked (unlocked), touch, status,
// may_change_settings, catalog ([]), current_shift (null), cashiers, current_user_id (5),
// language ("en"), promo_codes ([]), update_profile (as shell.reply says); any other command
// resolves to null.
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

/** A photo as the server sends it in cashiers (base64url). */
const SANA_PHOTO = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ_pLvAAAAAElFTkSuQmCC";

const shell = vi.hoisted(() => ({
  photo: null as string | null,
  name: "Sana Khan",
  reply: "ok" as "ok" | "wrong_pin" | "offline",
  commands: [] as { command: string; args?: Record<string, unknown> }[],
}));

vi.mock("@tauri-apps/plugin-dialog", () => ({ open: vi.fn(async () => null) }));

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
        return [
          { user_id: 5, name: shell.name, role: "cashier", photo: shell.photo },
          { user_id: 8, name: "Bilal Manager", role: "manager", photo: null },
        ];
      case "current_user_id":
        return 5;
      case "language":
        return "en";
      case "promo_codes":
        return [];
      case "update_profile":
        if (shell.reply === "wrong_pin") throw "server error 403: wrong_pin";
        if (shell.reply === "offline") throw "server unreachable: error sending request";
        shell.name = String(args?.name);
        shell.photo = (args?.photo as string | null) ?? null;
        return { user_id: 5, name: shell.name, role: "cashier", photo: shell.photo, pin_hash: "$argon2id$..." };
      default:
        return null;
    }
  }),
}));

import { App } from "./App";

beforeEach(() => {
  shell.photo = null;
  shell.name = "Sana Khan";
  shell.reply = "ok";
  shell.commands = [];
});

afterEach(cleanup);

function profileCalls() {
  return shell.commands.filter((c) => c.command === "update_profile");
}

async function openMenu(): Promise<HTMLElement> {
  render(<App />);
  await act(async () => {});
  await waitFor(() => expect(screen.getByRole("button", { name: /your account/i }).textContent).toContain("Sana Khan"));
  fireEvent.click(screen.getByRole("button", { name: /your account/i }));
  return screen.findByRole("menu");
}

async function openProfile(): Promise<HTMLElement> {
  const menu = await openMenu();
  fireEvent.click(within(menu).getByRole("menuitem", { name: /my profile/i }));
  return screen.findByRole("dialog", { name: /my profile/i });
}

/** Save, then the PIN pad: types the PIN and presses Enter. */
async function saveWithPin(dialog: HTMLElement, pin: string) {
  fireEvent.click(within(dialog).getByRole("button", { name: /^save$/i }));
  await act(async () => {});
  expect(profileCalls(), "nothing is sent before the PIN").toEqual([]);
  const field = (await screen.findByLabelText(/^pin$/i)) as HTMLInputElement;
  expect(field.type).toBe("password");
  expect(field.maxLength).toBe(6);
  fireEvent.change(field, { target: { value: pin } });
  fireEvent.keyDown(field, { key: "Enter" });
  await act(async () => {});
}

describe("My profile (slice 10)", () => {
  it("test_PRM_1_my_profile_opens_from_avatar_menu", async () => {
    const menu = await openMenu();

    expect(within(menu).getByText("Sana Khan")).toBeTruthy();
    expect(within(menu).getByText("Cashier · Counter W3")).toBeTruthy();
    expect(within(menu).getAllByText("SK").length).toBeGreaterThan(0);
    const item = within(menu).getByRole("menuitem", { name: /my profile/i });
    expect((item as HTMLButtonElement).disabled).toBe(false);
    expect(item.getAttribute("aria-disabled")).not.toBe("true");
    expect(item.textContent).not.toMatch(/coming soon/i);
    expect(within(menu).getByRole("menuitem", { name: /log out/i })).toBeTruthy();

    fireEvent.click(item);
    const dialog = await screen.findByRole("dialog", { name: /my profile/i });
    expect(within(dialog).getByRole("button", { name: /close/i })).toBeTruthy();
    expect(within(dialog).getAllByText("SK").length).toBeGreaterThan(0);
    expect(within(dialog).getByRole("button", { name: /^upload photo$/i })).toBeTruthy();
    expect(within(dialog).getByText("JPG or PNG, shown on every counter")).toBeTruthy();
    expect((within(dialog).getByLabelText("Display name") as HTMLInputElement).value).toBe("Sana Khan");
    expect(within(dialog).getByText("Your role and PIN are set by the owner or manager in the back office.")).toBeTruthy();
    expect(within(dialog).getByRole("button", { name: /^cancel$/i })).toBeTruthy();
    expect(within(dialog).getByRole("button", { name: /^save$/i })).toBeTruthy();
    // Role and PIN are not changed here.
    expect(within(dialog).queryByLabelText(/role/i)).toBeNull();
    expect(within(dialog).queryByLabelText(/pin/i)).toBeNull();

    // Cancel closes it and sends nothing.
    fireEvent.click(within(dialog).getByRole("button", { name: /^cancel$/i }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: /my profile/i })).toBeNull());
    expect(profileCalls()).toEqual([]);

    // With a photo, the avatar shows it instead of the initials.
    cleanup();
    shell.photo = SANA_PHOTO;
    const withPhoto = await openMenu();
    const img = withPhoto.querySelector("img");
    expect(img, "the photo on the avatar").not.toBeNull();
    expect(img!.getAttribute("src") ?? "").toMatch(/^(data:image\/(png|jpeg);base64,|blob:)/);
  });

  it("test_PRM_1_my_profile_save_asks_for_pin_and_sends_name_and_photo", async () => {
    shell.photo = SANA_PHOTO;
    let dialog = await openProfile();
    fireEvent.change(within(dialog).getByLabelText("Display name"), { target: { value: "Sana K." } });

    // A wrong PIN: refused with a message about the PIN; the dialog stays.
    shell.reply = "wrong_pin";
    await saveWithPin(dialog, "1111");
    expect(profileCalls().length).toBe(1);
    expect(profileCalls()[0].args).toMatchObject({ name: "Sana K.", pin: "1111", photo: SANA_PHOTO });
    const wrong = await screen.findByRole("alert");
    expect(wrong.textContent).toMatch(/pin/i);
    expect(screen.getByRole("dialog", { name: /my profile/i })).toBeTruthy();
    expect(shell.name).toBe("Sana Khan");

    // Offline: it needs a connection.
    cleanup();
    shell.commands = [];
    shell.reply = "offline";
    dialog = await openProfile();
    fireEvent.change(within(dialog).getByLabelText("Display name"), { target: { value: "Sana K." } });
    await saveWithPin(dialog, "2468");
    expect(profileCalls().length).toBe(1);
    const offline = await screen.findByRole("alert");
    expect(offline.textContent).toMatch(/connect|online|internet/i);
    expect(screen.getByRole("dialog", { name: /my profile/i })).toBeTruthy();

    // The right PIN, online: sent with the name and the photo kept as it was; then closed.
    cleanup();
    shell.commands = [];
    shell.reply = "ok";
    dialog = await openProfile();
    fireEvent.change(within(dialog).getByLabelText("Display name"), { target: { value: "Sana K." } });
    await saveWithPin(dialog, "0246");
    expect(profileCalls().length).toBe(1);
    const sent = profileCalls()[0].args ?? {};
    expect(sent).toMatchObject({ name: "Sana K.", pin: "0246", photo: SANA_PHOTO });
    expect(typeof sent.pin).toBe("string");
    await waitFor(() => expect(screen.queryByRole("dialog", { name: /my profile/i })).toBeNull());
    await waitFor(() => expect(screen.getByRole("button", { name: /your account/i }).textContent).toContain("Sana K."));
  });

  it("test_PRM_1_my_profile_remove_photo_sends_null", async () => {
    shell.photo = SANA_PHOTO;
    const dialog = await openProfile();

    expect(dialog.querySelector("img"), "the photo in the dialog").not.toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: /^remove photo$/i }));

    // Initials again, and the button offers an upload.
    expect(dialog.querySelector("img")).toBeNull();
    expect(within(dialog).getAllByText("SK").length).toBeGreaterThan(0);
    expect(within(dialog).getByRole("button", { name: /^upload photo$/i })).toBeTruthy();
    expect(profileCalls()).toEqual([]);

    await saveWithPin(dialog, "2468");
    expect(profileCalls().length).toBe(1);
    expect(profileCalls()[0].args).toMatchObject({ name: "Sana Khan", pin: "2468", photo: null });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: /my profile/i })).toBeNull());
    expect(shell.photo).toBeNull();
  });
});
