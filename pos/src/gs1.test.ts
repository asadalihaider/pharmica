// Slice 22a: reading a GS1 DataMatrix at the counter (STK-2, Q-203).
//
// `./gs1` exports `parseGs1(text): { gtin: string; expiry: string | null; batch: string | null } | null`.
// The scanner types the element strings: AI 01 (GTIN, 14 digits), 17 (expiry YYMMDD, 6 digits),
// 10 (batch, variable, ended by the group separator U+001D or the end), and others it skips
// (11 and 15 dates, 6 digits; 21 serial, variable). An optional symbology prefix "]d2" is
// ignored; the human-readable form with brackets "(01)...(17)...(10)..." is read too. Day 00
// means the last day of the month. Anything that does not start with AI 01 is not GS1: null.
import { describe, expect, it } from "vitest";
import { parseGs1 } from "./gs1";

const GS = "\u001d";

describe("slice 22a: GS1 DataMatrix", () => {
  it("test_STK_2_gs1_parse_month_end_and_separator", () => {
    expect(parseGs1("]d2010890123456789017270600" + "10B1")).toEqual({ gtin: "08901234567890", expiry: "2027-06-30", batch: "B1" });
    expect(parseGs1("010890123456789010ABC12" + GS + "17280229" + "21SER1")).toEqual({
      gtin: "08901234567890",
      expiry: "2028-02-29",
      batch: "ABC12",
    });
    expect(parseGs1("0108901234567890" + "17270200")).toEqual({ gtin: "08901234567890", expiry: "2027-02-28", batch: null });
    expect(parseGs1("(01)08901234567890(17)270615(10)X9")).toEqual({ gtin: "08901234567890", expiry: "2027-06-15", batch: "X9" });
    expect(parseGs1("08901234567890"), "a plain barcode").toBeNull();
    expect(parseGs1("Panadol")).toBeNull();
  });
});
