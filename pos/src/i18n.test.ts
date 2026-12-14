// Slice 10 (LOC-1; Q-130, Q-150): the POS screens' words in English and Urdu.
//
// `./i18n` exports two string tables with the same keys:
//   en: Record<string, string>   the English text of every POS screen string
//   ur: Record<string, string>   its Urdu text, drafted for the owner to check before the pilot
// The screens take their words from these tables (Language.test.tsx shows them switching). This
// test does not fix the Urdu wording or the keys: it checks that no English string is left without
// an Urdu text, and that the tables carry the screens' words.
import { describe, expect, it } from "vitest";
import { en, ur } from "./i18n";

const ARABIC_SCRIPT = /[؀-ۿ]/;

describe("Screen strings (slice 10)", () => {
  it("test_LOC_1_every_screen_string_has_an_urdu_text", () => {
    const englishKeys = Object.keys(en);
    const urduKeys = Object.keys(ur);

    // No missing keys, and no Urdu text without an English one.
    expect(englishKeys.filter((k) => !(k in ur))).toEqual([]);
    expect(urduKeys.filter((k) => !(k in en))).toEqual([]);

    // Every text is a non-empty string.
    for (const k of englishKeys) {
      expect([k, typeof en[k], en[k].trim() !== ""]).toEqual([k, "string", true]);
      expect([k, typeof ur[k], ur[k].trim() !== ""]).toEqual([k, "string", true]);
    }

    // The tables carry the POS screens' words (Main.dc.html), not a handful of samples.
    const english = new Set(Object.values(en));
    for (const word of [
      "Pay",
      "Clear",
      "Discount",
      "Promo code",
      "Apply",
      "That code is not valid.",
      "Customer",
      "Search by phone number. One phone is one khata account.",
      "Name on this bill",
      "No customer with this phone. Add them as new:",
      "A new customer starts with no udhaar limit until a manager sets one.",
      "Walk-in customer",
      "Use customer",
      "Save and use",
      "Cancel",
      "My profile",
      "Log out",
      "Display name",
      "Upload photo",
      "Remove photo",
      "JPG or PNG, shown on every counter",
      "Your role and PIN are set by the owner or manager in the back office.",
      "Save",
    ]) {
      expect([word, english.has(word)]).toEqual([word, true]);
    }

    // The Urdu table is Urdu: most texts are in Urdu script (a few may stay as they are, such as
    // "Rs" or a brand like JazzCash).
    const inUrdu = urduKeys.filter((k) => ARABIC_SCRIPT.test(ur[k])).length;
    expect(inUrdu / urduKeys.length).toBeGreaterThanOrEqual(0.8);
  });
});
