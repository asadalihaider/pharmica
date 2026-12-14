// The counter's unit words (CAT-1; Q-147, Q-149 item 5): what one base unit of a product is
// called, from its linked concept's dosage form. Case-insensitive; anything else is a "Unit".

const WORDS: Record<string, [string, string]> = {
  tablet: ["Tablet", "tablets"],
  capsule: ["Capsule", "capsules"],
  syrup: ["ml", "ml"],
  suspension: ["ml", "ml"],
  drops: ["ml", "ml"],
  sachet: ["Sachet", "sachets"],
  inhaler: ["Inhaler", "inhalers"],
};

const UNIT: [string, string] = ["Unit", "units"];

function words(form: string | null | undefined): [string, string] {
  return WORDS[(form ?? "").trim().toLowerCase()] ?? UNIT;
}

/** One base unit's word: "Tablet", "Capsule", "ml", "Sachet", "Inhaler" or "Unit". */
export function unitWord(form: string | null | undefined): string {
  return words(form)[0];
}

/** The plural, as in "= 20 tablets": "tablets", "capsules", "ml", "sachets", "inhalers", "units". */
export function unitWordPlural(form: string | null | undefined): string {
  return words(form)[1];
}
