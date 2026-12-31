// Registering the counter shows that it is working, drops the old error, and says plainly what is
// wrong with a code (LOC-2, SYN-1).
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";

const shell = vi.hoisted(() => ({ answer: null as null | { fail(e: string): void }, calls: 0 }));

vi.mock("@tauri-apps/api/core", () => ({
  invoke: vi.fn((command: string) => {
    if (command !== "register") return Promise.resolve(null);
    shell.calls += 1;
    return new Promise((_ok, fail) => (shell.answer = { fail }));
  }),
}));

import { App } from "./App";

afterEach(cleanup);

it("test_LOC_2_registering_shows_progress_and_a_plain_error", async () => {
  render(<App />);
  await act(async () => {});
  const button = () => screen.getByRole("button") as HTMLButtonElement;
  fireEvent.change(screen.getByLabelText(/enrolment code/i), { target: { value: "WRONG123" } });
  fireEvent.click(button());
  expect(button().disabled).toBe(true);
  expect(button().textContent).toMatch(/registering/i);
  fireEvent.click(button());
  expect(shell.calls).toBe(1);

  await act(async () => shell.answer?.fail("server error 422: enrolment_code_invalid"));
  expect(screen.getByRole("alert").textContent).toMatch(/code is wrong, used or expired.*Setup > Devices/i);
  expect(button().disabled).toBe(false);

  // The old error goes as soon as the next try starts.
  fireEvent.click(button());
  expect(screen.queryByRole("alert")).toBeNull();
  await act(async () => shell.answer?.fail("server unreachable: x"));
  expect(screen.getByRole("alert").textContent).toMatch(/could not be reached/i);
});

// The server answers a code that is too short with only "bad_request".
it("test_LOC_2_a_code_that_is_too_short_is_called_wrong", async () => {
  render(<App />);
  await act(async () => {});
  fireEvent.change(screen.getByLabelText(/enrolment code/i), { target: { value: "abc" } });
  fireEvent.click(screen.getByRole("button"));
  await act(async () => shell.answer?.fail("server error 400: bad_request"));
  expect(screen.getByRole("alert").textContent).toMatch(/code is wrong, used or expired.*Setup > Devices/i);
});
