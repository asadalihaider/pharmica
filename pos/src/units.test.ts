// Slice 10 (CAT-1; Q-147, Q-149): the unit word map of the counter, `./units`. See
// PackNames.test.tsx for where the words show. The map, from the linked concept's `form`,
// case-insensitive: tablet → Tablet, capsule → Capsule, syrup / suspension / drops → ml,
// sachet → Sachet, inhaler → Inhaler, anything else (or no form) → Unit; plurals add "s" except ml.
//   unitWord(form: string | null | undefined): string         e.g. "Tablet", "ml", "Unit"
//   unitWordPlural(form: string | null | undefined): string   e.g. "tablets", "ml", "units"
import { describe, expect, it } from "vitest";
import { unitWord, unitWordPlural } from "./units";

describe("Unit words (slice 10)", () => {
  it("test_CAT_1_unit_word_map_from_concept_form", () => {
    const cases: [string | null | undefined, string, string][] = [
      ["tablet", "Tablet", "tablets"],
      ["TABLET", "Tablet", "tablets"],
      ["capsule", "Capsule", "capsules"],
      ["Capsule", "Capsule", "capsules"],
      ["syrup", "ml", "ml"],
      ["suspension", "ml", "ml"],
      ["Drops", "ml", "ml"],
      ["sachet", "Sachet", "sachets"],
      ["inhaler", "Inhaler", "inhalers"],
      ["cream", "Unit", "units"],
      ["injection", "Unit", "units"],
      ["", "Unit", "units"],
      [null, "Unit", "units"],
      [undefined, "Unit", "units"],
    ];
    for (const [form, word, plural] of cases) {
      expect([form, unitWord(form)]).toEqual([form, word]);
      expect([form, unitWordPlural(form)]).toEqual([form, plural]);
    }
  });
});
