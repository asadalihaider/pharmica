// The POS screens' words in English and Urdu (LOC-1; Q-130, Q-148, Q-150). Each screen string is
// a key: its English text, with {placeholders} for what is filled in. `en` gives the English text
// and `ur` the Urdu text drafted for the owner to check before the pilot. Medicine names,
// numbers, amounts ("Rs 10.00", Western digits), receipts and what is sent to the shell stay
// English; only the words on the screen change. The counter's choice is kept by the shell
// (`language` / `set_language`) and the app gives it to every screen through LanguageContext.
import { createContext, useCallback, useContext } from "react";
import { UR } from "./i18n.ur";

export type Language = "en" | "ur";

/** Urdu text by English key. */
export const ur: Record<string, string> = UR;

/** The few keys whose English text is not the key itself: the same word meaning two things. */
const EN_TEXT: Record<string, string> = {
  "Change folder": "Change",
};

/** English text by key: the key itself, unless EN_TEXT says otherwise. */
export const en: Record<string, string> = Object.fromEntries(Object.keys(UR).map((k) => [k, EN_TEXT[k] ?? k]));

const TABLES: Record<Language, Record<string, string>> = { en, ur };

export type Vars = Record<string, string | number>;

/** Looks a screen string up and fills in its {placeholders}. */
export type Translate = (key: string, vars?: Vars) => string;

/** The text of `key` in `language`, with its {placeholders} filled in; the key when not in the table. */
export function translate(language: Language, key: string, vars?: Vars): string {
  const text = TABLES[language][key] ?? key;
  if (!vars) return text;
  return text.replace(/\{(\w+)\}/g, (whole, name: string) => (name in vars ? String(vars[name]) : whole));
}

/** The counter's language; English until the app says otherwise (screens alone in tests). */
export const LanguageContext = createContext<Language>("en");

export function useLanguage(): Language {
  return useContext(LanguageContext);
}

/** The translate function of the counter's language. */
export function useT(): Translate {
  const language = useContext(LanguageContext);
  return useCallback((key: string, vars?: Vars) => translate(language, key, vars), [language]);
}
