// SYN-7 (slice 7, Q-079): the lock screen. After 5 minutes without input the shell locks the POS
// (the sale in progress stays on the sale screen underneath); a cashier unlocks it with their PIN,
// checked offline by the shell.
//
// The screen under test: `LockScreen` from `./LockScreen`, with props
//   api: {
//     cashiers(): Promise<{ user_id: number; name: string }[]>   the shell's cashiers()
//     unlock(user_id: number, pin: string): Promise<void>          the shell's unlock(); rejects on
//       a wrong PIN or while it makes the cashier wait after repeated wrong PINs
//   }
//   onUnlocked(): void   called once the shell has unlocked
// UI: a "Cashier" select with one option per cashier (value = user_id, text = name), a "PIN"
// field of type password, and an "Unlock" button. The PIN is sent exactly as typed, as a string
// (a leading 0 matters). A refusal shows a role="alert" message and keeps the screen locked.
// Q-161: the 6th digit (the longest PIN) tries to unlock without pressing Unlock, typed or from
// the keypad; while the shell checks, the Unlock button is disabled, aria-busy, and shows a
// spinner (data-testid="unlock-spinner") with "Unlocking…".
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { LockScreen } from "./LockScreen";

afterEach(cleanup);

describe("LockScreen", () => {
  it("SYN_7 lock screen unlocks with the cashier's PIN", async () => {
    const api = {
      cashiers: vi.fn(async () => [
        { user_id: 5, name: "cashier@acme.example" },
        { user_id: 6, name: "sana@acme.example" },
      ]),
      unlock: vi.fn(async (userId: number, pin: string) => {
        if (userId !== 6 || pin !== "0421") throw new Error("Wrong PIN");
      }),
    };
    const onUnlocked = vi.fn();
    render(<LockScreen api={api} onUnlocked={onUnlocked} />);
    await act(async () => {});

    const cashier = (await screen.findByLabelText(/cashier/i)) as HTMLSelectElement;
    expect(Array.from(cashier.options).map((o) => o.text)).toEqual(["cashier@acme.example", "sana@acme.example"]);
    const pin = screen.getByLabelText(/pin/i) as HTMLInputElement;
    expect(pin.type).toBe("password");

    // A wrong PIN: refused, still locked.
    fireEvent.change(cashier, { target: { value: "6" } });
    fireEvent.change(pin, { target: { value: "1234" } });
    fireEvent.click(screen.getByRole("button", { name: /unlock/i }));
    await act(async () => {});
    expect(api.unlock).toHaveBeenLastCalledWith(6, "1234");
    expect(await screen.findByRole("alert")).toBeTruthy();
    expect(onUnlocked).not.toHaveBeenCalled();

    // The right PIN, with its leading zero, unlocks.
    fireEvent.change(screen.getByLabelText(/pin/i), { target: { value: "0421" } });
    fireEvent.click(screen.getByRole("button", { name: /unlock/i }));
    await act(async () => {});
    expect(api.unlock).toHaveBeenLastCalledWith(6, "0421");
    const [userId, sent] = api.unlock.mock.calls[api.unlock.mock.calls.length - 1];
    expect(typeof userId).toBe("number");
    expect(typeof sent).toBe("string");
    expect(onUnlocked).toHaveBeenCalledTimes(1);
  });

  it("test_SYN_7_sixth_pin_digit_unlocks_and_button_shows_working", async () => {
    let finish: () => void = () => {};
    const api = {
      cashiers: vi.fn(async () => [{ user_id: 6, name: "sana@acme.example" }]),
      unlock: vi.fn(
        (_userId: number, _pin: string) =>
          new Promise<void>((resolve) => {
            finish = resolve;
          }),
      ),
    };
    const onUnlocked = vi.fn();
    render(<LockScreen api={api} onUnlocked={onUnlocked} />);
    await act(async () => {});

    // Five digits wait; the sixth tries at once.
    const pin = screen.getByLabelText(/pin/i);
    fireEvent.change(pin, { target: { value: "04215" } });
    expect(api.unlock).not.toHaveBeenCalled();
    fireEvent.change(pin, { target: { value: "042159" } });
    expect(api.unlock).toHaveBeenCalledWith(6, "042159");

    // Working: disabled, busy, a spinner.
    const button = screen.getByRole("button", { name: /unlock/i }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    expect(button.getAttribute("aria-busy")).toBe("true");
    expect(screen.getByTestId("unlock-spinner")).toBeTruthy();
    expect(button.textContent).toContain("Unlocking…");

    await act(async () => finish());
    expect(onUnlocked).toHaveBeenCalledTimes(1);
    expect(screen.queryByTestId("unlock-spinner")).toBeNull();
    cleanup();

    // From the keypad too.
    render(<LockScreen api={api} onUnlocked={onUnlocked} />);
    await act(async () => {});
    for (const d of ["1", "2", "3", "4", "5", "6"]) fireEvent.click(screen.getByRole("button", { name: d }));
    expect(api.unlock).toHaveBeenLastCalledWith(6, "123456");
    await act(async () => finish());
  });
});
