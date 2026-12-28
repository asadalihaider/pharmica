// Numbers typed on the counter. A field keeps the decimal point and commas as typed, so that a
// decimal is refused with a message and never read as a bigger number (SAF-2, ACC-4, LOC-2).

/** What a number field keeps of the typed text. */
export function typedNumber(text: string): string {
  return text.replace(/[^0-9.,]/g, "");
}

/** The whole number typed ("1,000" and "1,00,000" count), or null when it is not one. */
export function wholeNumber(text: string, max = 9_999_999_999): number | null {
  const typed = text.trim();
  const t = /^[0-9]{1,3}(,[0-9]{2,3})*,[0-9]{3}$/.test(typed) ? typed.replace(/,/g, "") : typed;
  if (!/^[0-9]{1,12}$/.test(t)) return null;
  const n = Number(t);
  return n <= max ? n : null;
}
