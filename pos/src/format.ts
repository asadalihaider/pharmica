// Display helpers shared by the POS screens (docs/design/pos). Money stays integer paisa; these
// only turn it, and the shell's dates and times, into the words the design shows.

/** Words in the counter's language; English when none is given. */
type Words = (key: string) => string;
const english: Words = (key) => key;

const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

/** "2026-12-13" as "13 Dec 2026"; anything else unchanged. */
export function dateLabel(ymd: string, t = english): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd);
  if (!m) return ymd;
  return `${Number(m[3])} ${t(MONTHS[Number(m[2]) - 1] ?? m[2])} ${m[1]}`;
}

/** "2026-12-13" as "13 Dec", as the design's Last bill column; anything else unchanged. */
export function dayMonthLabel(ymd: string, t = english): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd);
  if (!m) return ymd;
  return `${Number(m[3])} ${t(MONTHS[Number(m[2]) - 1] ?? m[2])}`;
}

/** Paisa as "Rs 19,200.00", with thousands grouped (the Customers screen); integer arithmetic only. */
export function groupedRupees(paisa: number | bigint): string {
  const p = BigInt(paisa);
  const neg = p < 0n;
  const abs = neg ? -p : p;
  const whole = (abs / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ",");
  return `${neg ? "-" : ""}Rs ${whole}.${String(abs % 100n).padStart(2, "0")}`;
}

/** An instant as this computer's local time, "12:41 pm"; the server sends its times in UTC. */
export function timeLabel(rfc3339: string, t = english): string {
  const at = new Date(rfc3339);
  if (Number.isNaN(at.getTime())) return "";
  const h = at.getHours();
  const hour = h % 12 === 0 ? 12 : h % 12;
  return `${hour}:${String(at.getMinutes()).padStart(2, "0")} ${t(h < 12 ? "am" : "pm")}`;
}

/** An instant as this computer's local "11:42" (24-hour, as the design's sync chip). */
export function clockLabel(rfc3339: string): string {
  const at = new Date(rfc3339);
  if (Number.isNaN(at.getTime())) return "";
  return `${at.getHours()}:${String(at.getMinutes()).padStart(2, "0")}`;
}

/** An instant as this computer's local date, "31 Dec 2027". */
export function instantDateLabel(rfc3339: string, t = english): string {
  const at = new Date(rfc3339);
  if (Number.isNaN(at.getTime())) return "";
  return `${at.getDate()} ${t(MONTHS[at.getMonth()])} ${at.getFullYear()}`;
}

/** An instant as this computer's local date and time, "27 Dec 2026, 11:50 pm". */
export function dateTimeLabel(rfc3339: string, t = english): string {
  return `${instantDateLabel(rfc3339, t)}, ${timeLabel(rfc3339, t)}`;
}

/** This computer's local date as YYYY-MM-DD, `daysAgo` days back. */
export function localYmd(daysAgo = 0): string {
  const d = new Date();
  d.setDate(d.getDate() - daysAgo);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

/** YYYY-MM-DD `days` days after (or before, when negative) another YYYY-MM-DD date. */
export function addDays(ymd: string, days: number): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd);
  if (!m) return ymd;
  const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + days));
  return d.toISOString().slice(0, 10);
}

/** The Monday of the week holding a YYYY-MM-DD date. */
export function weekStartOf(ymd: string): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd);
  if (!m) return ymd;
  const day = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]))).getUTCDay();
  return addDays(ymd, day === 0 ? -6 : 1 - day);
}

/** A short rupee total for the top bar, as the design's "Rs 24.4k"; integer arithmetic only. */
export function shortRupees(paisa: number): string {
  const p = BigInt(Math.trunc(paisa));
  const neg = p < 0n;
  const abs = neg ? -p : p;
  const rupees = abs / 100n;
  if (rupees < 1000n) return `${neg ? "-" : ""}Rs ${rupees}`;
  const tenths = abs / 10_000n;
  return `${neg ? "-" : ""}Rs ${tenths / 10n}.${tenths % 10n}k`;
}

/** Two initials from a name, as the design's avatars. */
export function initialsOf(name: string): string {
  const parts = name.trim().split(/\s+/).filter((w) => w !== "");
  return (parts.map((w) => w[0]).join("").slice(0, 2) || "?").toUpperCase();
}

/** Tender methods as the design names them on the Bills screen and the sale screen. */
export const METHOD_LABELS: Record<string, string> = {
  cash: "Cash",
  card: "Card",
  jazzcash: "JazzCash",
  easypaisa: "Easypaisa",
  raast: "Raast",
  udhaar: "Credit",
};

/** Staff roles (Q-088) as the design shows them. */
export const ROLE_LABELS: Record<string, string> = {
  owner: "Owner",
  manager: "Manager",
  qp: "Qualified person",
  cashier: "Cashier",
};

/** A receipt number's short form for tight places, "B1-W1-E1-000013" as "#000013" (Q-168). */
export function shortNumber(receipt: string): string {
  return `#${receipt.split("-").pop() ?? receipt}`;
}
