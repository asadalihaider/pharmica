// The shell's and the server's errors in words a cashier can act on (LOC-1, LOC-2). What the shell
// already says plainly is shown as it is; web addresses, codes and file errors never are.
import type { Translate } from "./i18n";

export function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

const PLAIN: [RegExp, string][] = [
  [/enrolment_code_invalid|enrolment_code of 8/, "This code is wrong, used or expired. Make a new one in the back office, under Setup > Devices."],
  [/^server unreachable/, "The server could not be reached. Check the internet connection and try again."],
  [/^server error 429/, "Too many tries. Wait a few minutes, then try again."],
  [/^server error 5|^unexpected server response/, "The server has a problem. Try again in a few minutes."],
  [/^server error/, "The server refused this counter. Ask the owner to check it in the back office, under Setup > Devices."],
  [/licence lease has lapsed/, "The licence lease has lapsed: new sales and pay-outs are blocked. Sync with the server (a phone hotspot works) to sell again."],
  [/store is unpaid/, "Store unpaid: new sales are blocked. Syncing still works."],
  [/POS is locked/, "The counter is locked. Unlock it and try again."],
  [/^receipt printer: /, "The receipt printer was not found or did not answer. Check that it is on and connected."],
  [/^(local database|secure storage|JSON|file): /, "This computer could not read or save it. Try again, and restart the app if it happens again."],
];

/** The error to show when the counter did not register: the server answers a code that is not 8
 *  characters with a bare "bad_request", so the code is what is wrong. */
export function registerError(e: unknown, t: Translate): string {
  return plainError(/^server error 400/.test(message(e)) ? "enrolment_code_invalid" : e, t);
}

/** The error to show for what the shell answered. */
export function plainError(e: unknown, t: Translate): string {
  const text = message(e);
  const found = PLAIN.find(([pattern]) => pattern.test(text));
  return found ? t(found[1]) : text;
}
