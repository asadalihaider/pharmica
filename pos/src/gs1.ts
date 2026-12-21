/**
 * Reads a GS1 DataMatrix as the scanner types it (STK-2, Q-203): the GTIN (AI 01), the expiry
 * (AI 17, YYMMDD; day 00 is the last day of the month) and the batch (AI 10). Variable-length
 * fields end at the group separator (U+001D) or the end. An optional "]d2" prefix is ignored, and
 * the human-readable form "(01)...(17)...(10)..." is read too. Anything that does not start with
 * AI 01 is not GS1: null.
 */
export type Gs1 = { gtin: string; expiry: string | null; batch: string | null };

const GS = "\u001d";

/** Fixed lengths of the AIs that may come before or between the ones read here. */
const FIXED: Record<string, number> = { "01": 14, "11": 6, "13": 6, "15": 6, "17": 6 };
/** Variable-length AIs: batch, serial and a few others a pack may carry. */
const VARIABLE = new Set(["10", "21", "22", "30", "240", "241"]);

export function parseGs1(raw: string): Gs1 | null {
  let text = raw.trim();
  if (text.startsWith("]d2")) text = text.slice(3);
  // "(01)0890...(17)270615(10)X9": the brackets mark each AI, so each value is whole.
  if (text.startsWith("(")) text = text.replace(/\((\d{2,4})\)([^(]*)/g, (_, ai: string, value: string) => (FIXED[ai] ? ai + value : `${ai}${value}${GS}`));
  if (!text.startsWith("01")) return null;

  const found: Record<string, string> = {};
  let i = 0;
  while (i < text.length) {
    if (text[i] === GS) {
      i += 1;
      continue;
    }
    const ai2 = text.slice(i, i + 2);
    const ai3 = text.slice(i, i + 3);
    if (FIXED[ai2] !== undefined) {
      const value = text.slice(i + 2, i + 2 + FIXED[ai2]);
      if (value.length !== FIXED[ai2] || !/^\d+$/.test(value)) return null;
      found[ai2] = value;
      i += 2 + FIXED[ai2];
    } else if (VARIABLE.has(ai2) || VARIABLE.has(ai3)) {
      const ai = VARIABLE.has(ai3) ? ai3 : ai2;
      const end = text.indexOf(GS, i + ai.length);
      const value = text.slice(i + ai.length, end === -1 ? text.length : end);
      found[ai] = value;
      i = end === -1 ? text.length : end + 1;
    } else {
      // An AI this counter does not read: the rest cannot be split safely.
      break;
    }
  }
  const gtin = found["01"];
  if (gtin === undefined) return null;
  const batch = found["10"]?.trim() || null;
  return { gtin, expiry: found["17"] === undefined ? null : expiryDate(found["17"]), batch };
}

/** YYMMDD as YYYY-MM-DD in 2000 to 2099; day 00 is the month's last day. */
function expiryDate(yymmdd: string): string | null {
  const year = 2000 + Number(yymmdd.slice(0, 2));
  const month = Number(yymmdd.slice(2, 4));
  let day = Number(yymmdd.slice(4, 6));
  if (month < 1 || month > 12) return null;
  const last = new Date(Date.UTC(year, month, 0)).getUTCDate();
  if (day === 0) day = last;
  if (day > last) return null;
  return `${year}-${String(month).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
}
