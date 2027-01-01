// Slice 10: the counter's language (LOC-1; Q-130, Q-148, Q-150), tested through `App` with the
// Tauri commands replaced by a fake shell, as designed (docs/design/pos/Main.dc.html: the top
// bar's language button and menu).
//
// - The top bar's language button (now enabled) shows "EN" in English and "اردو" in Urdu. It
//   opens a menu (role="menu") with two items (role="menuitem"): "English" and "اردو (Urdu)",
//   the chosen one marked "✓".
// - The choice is this counter's setting, kept by the shell: the new commands `language`
//   (resolves to "en" or "ur"; "en" until one is set) and `set_language` with `{ language }`.
//   The app reads `language` when it starts, so the choice survives a restart.
// - In Urdu the POS screens' own words are Urdu and the layout runs right to left: an element
//   (the document root or the app's root) has dir="rtl" and lang="ur". In English none has
//   dir="rtl".
// - Medicine names, numbers and amounts stay as they are: "Panadol 500mg", "Rs 10.00", Western
//   digits only (no Arabic-Indic or Extended Arabic-Indic digits). Receipts stay English: the
//   sale goes to the shell exactly as in English, with nothing in Urdu and no language field.
//
// The fake shell answers: identity, tick and is_locked (unlocked), touch, status,
// may_change_settings, catalog (Panadol), current_shift (null), cashiers, current_user_id,
// language, set_language, promo_codes ([]), complete_sale; any other command resolves to null.
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const shell = vi.hoisted(() => ({
  language: "en" as string,
  commands: [] as { command: string; args?: Record<string, unknown> }[],
  more: [] as Record<string, unknown>[],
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
          max_discount_percent: 0,
          store_name: "Acme Pharmacy",
        };
      case "may_change_settings":
        return false;
      case "catalog":
        return [
          { pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: "08901234567890", pack_units: 10, pack_price_paisa: 1000, form: "tablet", pack_name: "Strip", pinned_at: null },
          ...shell.more,
        ];
      case "cashiers":
        return [{ user_id: 5, name: "Sana Khan", role: "cashier", photo: null }];
      case "current_user_id":
        return 5;
      case "language":
        return shell.language;
      case "set_language":
        shell.language = String(args?.language);
        return null;
      case "promo_codes":
        return [];
      case "complete_sale":
        return { receipt_number: "B2-W3-E2-000001", printed: true };
      default:
        return null;
    }
  }),
}));

import { App } from "./App";

beforeEach(() => {
  shell.language = "en";
  shell.commands = [];
  shell.more = [];
  document.documentElement.removeAttribute("dir");
  document.documentElement.removeAttribute("lang");
});

afterEach(cleanup);

const ARABIC_SCRIPT = /[؀-ۿ]/;
const NON_WESTERN_DIGITS = /[٠-٩۰-۹]/;

async function start() {
  render(<App />);
  await act(async () => {});
  await screen.findByRole("button", { name: /panadol/i });
}

/** The top bar's language button: it reads "EN" or "اردو". */
function languageButton(): HTMLElement {
  const found = screen.getAllByRole("button").filter((b) => /^(EN|اردو)$/.test((b.textContent ?? "").trim()));
  expect(found.length, "one language button reading EN or اردو").toBe(1);
  return found[0];
}

async function choose(item: RegExp) {
  fireEvent.click(languageButton());
  const menu = await screen.findByRole("menu");
  const option = Array.from(menu.querySelectorAll<HTMLElement>('[role="menuitem"]')).find((el) => item.test(el.textContent ?? ""));
  expect(option, `menu item ${item}`).toBeTruthy();
  fireEvent.click(option!);
  await act(async () => {});
}

function rtlRoot(): Element | null {
  const root = document.documentElement;
  if (root.getAttribute("dir") === "rtl" && root.getAttribute("lang") === "ur") return root;
  return document.querySelector('[dir="rtl"][lang="ur"]');
}

function setCalls() {
  return shell.commands.filter((c) => c.command === "set_language");
}

describe("Counter language (slice 10)", () => {
  it("test_LOC_1_language_button_switches_to_urdu_and_back", async () => {
    await start();

    const button = languageButton();
    expect(button.textContent?.trim()).toBe("EN");
    expect((button as HTMLButtonElement).disabled).toBe(false);
    expect(button.getAttribute("title") ?? "").not.toMatch(/coming soon/i);

    // The menu: English (chosen) and Urdu.
    fireEvent.click(button);
    const menu = await screen.findByRole("menu");
    const items = Array.from(menu.querySelectorAll<HTMLElement>('[role="menuitem"]'));
    const english = items.find((el) => /English/.test(el.textContent ?? ""));
    const urdu = items.find((el) => /اردو\s+\(Urdu\)/.test(el.textContent ?? ""));
    expect(english, "English item").toBeTruthy();
    expect(urdu, "اردو (Urdu) item").toBeTruthy();
    expect(english!.textContent).toContain("✓");
    expect(urdu!.textContent).not.toContain("✓");
    fireEvent.click(urdu!);
    await act(async () => {});

    // Urdu: the button reads اردو, the screen's words are Urdu, and the shell keeps the choice.
    await waitFor(() => expect(languageButton().textContent?.trim()).toBe("اردو"));
    expect(setCalls().map((c) => c.args)).toEqual([{ language: "ur" }]);
    expect(document.body.textContent ?? "").toMatch(ARABIC_SCRIPT);
    expect(screen.queryByText(/^Clear$/)).toBeNull();
    fireEvent.click(languageButton());
    const again = await screen.findByRole("menu");
    const checked = Array.from(again.querySelectorAll<HTMLElement>('[role="menuitem"]')).filter((el) => (el.textContent ?? "").includes("✓"));
    expect(checked.length).toBe(1);
    expect(checked[0].textContent).toMatch(/اردو\s+\(Urdu\)/);
    fireEvent.click(checked[0]);
    await act(async () => {});

    // And back to English.
    await choose(/English/);
    await waitFor(() => expect(languageButton().textContent?.trim()).toBe("EN"));
    expect(setCalls().map((c) => c.args).at(-1)).toEqual({ language: "en" });
    expect(screen.getAllByText(/^Clear$/).length).toBeGreaterThan(0);
  });

  // In a right-to-left page an element parked off the left edge makes the page scroll.
  it("test_LOC_1_nothing_is_parked_outside_the_screen", async () => {
    await start();
    await choose(/اردو\s+\(Urdu\)/);
    const outside = Array.from(document.querySelectorAll<HTMLElement>("[style]")).filter((el) => parseFloat(el.style.left) < -100 || parseFloat(el.style.right) < -100);
    expect(outside.map((el) => el.outerHTML)).toEqual([]);
  });

  it("test_LOC_1_rolls_pieces_and_injections_are_in_urdu", async () => {
    shell.more = [
      { form: "roll", pack_name: "Roll", name: "Surgical bandage" },
      { form: "piece", pack_name: "Piece", name: "Face mask" },
      { form: "injection", pack_name: "Ampoule", name: "Diclo 75mg" },
    ].map((p, i) => ({ ...p, pack_id: 31 + i, product_id: 21 + i, gtin: null, pack_units: 1, pack_price_paisa: 1000, pinned_at: null }));
    await start();
    expect(document.body.textContent).toMatch(/Roll[^]*Piece[^]*Injection/);
    await choose(/اردو\s+\(Urdu\)/);
    expect(document.body.textContent).not.toMatch(/Roll|Piece|Injection/);
  });

  it("test_LOC_1_language_kept_in_local_settings_per_counter", async () => {
    await start();
    await choose(/اردو\s+\(Urdu\)/);
    expect(shell.language).toBe("ur");

    // A restart: the app asks the shell and opens in Urdu.
    cleanup();
    shell.commands = [];
    await start();
    await waitFor(() => expect(languageButton().textContent?.trim()).toBe("اردو"));
    expect(shell.commands.some((c) => c.command === "language")).toBe(true);
    expect(rtlRoot()).not.toBeNull();
    expect(setCalls()).toEqual([]);

    // The shell says English: English.
    cleanup();
    shell.language = "en";
    await start();
    await waitFor(() => expect(languageButton().textContent?.trim()).toBe("EN"));
    expect(rtlRoot()).toBeNull();
  });

  it("test_LOC_1_urdu_layout_runs_right_to_left", async () => {
    await start();
    expect(rtlRoot()).toBeNull();
    expect(document.querySelector('[dir="rtl"]')).toBeNull();

    await choose(/اردو\s+\(Urdu\)/);
    await waitFor(() => expect(rtlRoot()).not.toBeNull());

    await choose(/English/);
    await waitFor(() => expect(rtlRoot()).toBeNull());
    expect(document.documentElement.getAttribute("dir") ?? "ltr").toBe("ltr");
    expect(document.querySelector('[dir="rtl"]')).toBeNull();
  });

  it("test_LOC_1_medicine_names_amounts_and_receipts_stay_english", async () => {
    await start();

    // The same bill in English, then in Urdu.
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    fireEvent.keyDown(window, { key: "F12" });
    await act(async () => {});
    const englishSale = shell.commands.filter((c) => c.command === "complete_sale").at(-1);
    expect(englishSale, "the English sale reached the shell").toBeTruthy();

    await choose(/اردو\s+\(Urdu\)/);
    await waitFor(() => expect(rtlRoot()).not.toBeNull());

    // Medicine names and amounts as in English, with Western digits only.
    expect(screen.getAllByText("Panadol 500mg").length).toBeGreaterThan(0);
    fireEvent.click(screen.getByRole("button", { name: /panadol/i }));
    await act(async () => {});
    expect(screen.getAllByText(/Rs 10\.00/).length).toBeGreaterThan(0);
    expect(document.body.textContent ?? "").not.toMatch(NON_WESTERN_DIGITS);

    // The sale goes to the shell exactly as in English: nothing in Urdu, no language.
    fireEvent.keyDown(window, { key: "F12" });
    await act(async () => {});
    const sales = shell.commands.filter((c) => c.command === "complete_sale");
    expect(sales.length).toBe(2);
    const urduSale = sales[1];
    expect(JSON.stringify(urduSale.args)).not.toMatch(ARABIC_SCRIPT);
    expect(JSON.stringify(urduSale.args)).not.toMatch(/"(language|lang|locale)"/);
    const strip = (args: Record<string, unknown> | undefined) => {
      const sale = { ...((args?.sale as Record<string, unknown>) ?? {}) };
      delete sale.cashier_user_id;
      return sale;
    };
    expect(strip(urduSale.args)).toEqual(strip(englishSale!.args));
  });
});
