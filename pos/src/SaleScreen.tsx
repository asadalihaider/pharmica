// The sale screen in the approved POS design (docs/design/pos/Main.dc.html; slices 4, 6, 6b, 9;
// SYN-1, SYN-2, SAF-2, ACC-1, ACC-4, PRM-2; Q-126, Q-127, Q-133, Q-134). Money is integer paisa and
// quantities integer base units (sale.schema.json). A receipt shows only after the shell confirms
// the bill is saved (SYN-2). The shell prices and spreads the bill discount; this screen only
// shows the same numbers and refuses a discount above the store's limit before anything is sent.
//
// Slice 9 (Q-143, Q-144): laid out element by element as Main.dc.html. After a save the counter
// goes straight to a new bill and the receipt number shows in a toast at the top of the bill
// panel; refusals stay until closed. F2 search, F4 customer and F12 pay work while the screen is
// active. In the app the customer chip and the "Add customer" button sit in the top bar (portals
// into `slots`); on their own (tests) they render above the search box.
//
// Slice 10 (ACC-1, PRM-2, LOC-1, CAT-1; Q-128 to Q-131, Q-147, Q-149, Q-150): the customer picker
// searches by phone from 4 digits or by name from 2 letters, offers a new customer only for a
// 10-digit phone nobody has, and asks for the name on this bill; the promo box applies the store's
// codes offline; packs show their catalogue names and lines their unit words; every word on the
// screen comes from the i18n table (medicine names and amounts stay as they are).
import { type CSSProperties, type ReactNode, useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { ApprovalDialog, type ApprovalAction, type ApprovalUser } from "./ApprovalDialog";
import { message, plainError } from "./errors";
import { backdropClose, useEscape } from "./dismiss";
import { parseGs1 } from "./gs1";
import { ERROR_TOAST_MS, useFieldFault } from "./fieldError";
import { localYmd } from "./format";
import { type Translate, useT } from "./i18n";
import { typedNumber, wholeNumber } from "./numbers";
import { DispenserDialog, isComplete, NO_PRESCRIPTION, type Prescriber, type Prescription, PrescriptionDialog, type PrescriptionNeeds, TypedBatch } from "./prescription";
import { type Substitute, SubstitutesDialog } from "./substitutes";
import type { ExchangeCredit } from "./ReturnsScreen";
import { unitWord, unitWordPlural } from "./units";

export type CatalogPack = {
  pack_id: number;
  product_id: number;
  name: string;
  gtin: string | null;
  pack_units: number;
  pack_price_paisa: number;
  /** The product's form (Tablet, Syrup, ...) when the catalog carries it. */
  form?: string | null;
  /** The catalogue pack name ("Strip", "Box", "Bottle"); none shows "Pack of N" (CAT-1, Q-147). */
  pack_name?: string | null;
  /** The shell asks for a batch scan or pick: a batch recalled, expired or within the store's margin (SAF-1, Q-190, Q-224). */
  batch_question?: boolean;
  /** Batch numbers under a recall, never sold; `to_pull` while the shelf is still to be checked (SAF-1, RX-5, Q-223). */
  recalls?: { number: string; to_pull: boolean }[];
  /** What must be captured to sell it: "none", "acknowledgement", "prescription_reference" or "full_record" (RX-1). */
  capture_level?: string;
  /** Always sold with its batch and a full record (SAF-4). */
  controlled?: boolean;
  /** The ingredients and strength, for the search: "paracetamol 500mg" (SAF-3, Q-250). */
  salt?: string | null;
  /** Products with the same value may stand in for one another once a QP confirms (SAF-3, Q-249). */
  substitute_concept_id?: number | null;
};

/** A batch on the pick list, soonest expiry first (SAF-1, Q-204). */
export type PickBatch = {
  batch_id: number;
  number: string;
  expiry: string;
  printed_mrp_paisa: number;
  expired: boolean;
  expiring: boolean;
  recalled?: boolean;
};

/** How a line's batch was settled (sale line `batch`; SAF-1, STK-2, Q-190, Q-203). */
export type LineBatch =
  | { kind: "picked"; batch_id: number }
  | { kind: "scanned"; number: string; expiry: string }
  /** Typed from the pack of a controlled medicine (SAF-4, Q-239). */
  | { kind: "typed"; number: string; expiry: string }
  | { kind: "not_listed" };

/** A promo code of the store from /sync/state (sync-api.yaml PromoCodeItem; PRM-2, Q-129). */
export type PromoCode = {
  id: number;
  code: string;
  percent_off: number;
  cap_paisa: number;
  valid_from: string;
  valid_to: string;
  active: boolean;
};

export type TenderMethod = "cash" | "card" | "jazzcash" | "easypaisa" | "raast" | "udhaar";

export type Tender = { method: TenderMethod; amount_paisa: number; reference?: string };

/** The sale's customer (sale.schema.json customer): synced, or created on this device (Q-008). */
export type CustomerRef =
  | { kind: "existing"; customer_id: number }
  | { kind: "new"; client_uuid: string; name: string; phone: string };

/** A customer as the shell's search_customers and create_customer return it (Q-073). */
export type CustomerSummary = {
  customer: CustomerRef;
  name: string;
  phone: string | null;
  limit_paisa: number;
  balance_paisa: number;
  credit_remaining_paisa: number;
};

/** A discount for the whole bill; the shell spreads it over the lines (Q-127). */
export type BillDiscount = { kind: "amount"; amount_paisa: number } | { kind: "percent"; percent: number };

/** An item not in the catalog, sold at the MRP entered per piece (CAT-3, Q-214). */
export type ProvisionalDraftLine = { scan_code?: string; name?: string; mrp_paisa: number; quantity_base_units: number };

export type SaleDraft = {
  cashier_user_id?: number;
  lines: { pack_id: number; quantity_base_units: number; batch?: LineBatch; prescription?: Prescription; substitution?: string }[];
  /** Items not in the catalog, sent after the catalog lines (CAT-3, Q-214). */
  provisional_lines?: ProvisionalDraftLine[];
  tenders?: Tender[];
  customer?: CustomerRef;
  bill_discount?: BillDiscount;
  /** What the cash part was rounded down by, 0 to -99 paisa; absent when nothing was (ACC-4, Q-268). */
  cash_rounding_paisa?: number;
  /** The name printed on the bill, 1 to 80 characters (ACC-1, Q-128). */
  bill_name?: string;
  /** The promo code applied, as stored (PRM-2, Q-129). */
  promo_code?: string;
  /** Items given back in an exchange (RET-1, Q-162): the bill is then saved as one return. */
  exchange?: { receipt_number: string; lines: { original_line_id: string; quantity_base_units: number }[] };
  /** A manager's approval to sell beyond counted stock (STK-5, Q-194). */
  stock_override_approval_id?: string;
  /** The one tap for every line that needs an acknowledgement (RX-1, Q-234). */
  medicines_checked?: boolean;
  /** For every line that needs a prescription and has none of its own (RX-1, Q-235). */
  prescription?: Prescription;
  /** Who dispensed, when not the signed-in user; they entered their PIN (PRM-3, Q-238). */
  dispensed_by_user_id?: number;
};

export type Completed = {
  receipt_number: string;
  printed: boolean;
  /** No shift was open, so the sale opened one with a float of 0 (SYN-6, Q-064). */
  shift_opened?: boolean;
};

/** Why the bill cannot be paid yet, and the field it is about (LOC-2). */
type Refusal = { refused: string; field?: string };

export type SaleApi = {
  catalog(): Promise<CatalogPack[]>;
  completeSale(sale: SaleDraft): Promise<Completed>;
  searchCustomers?(query: string): Promise<CustomerSummary[]>;
  createCustomer?(name: string, phone: string): Promise<CustomerSummary>;
  /** The store's promo codes the shell keeps, active or not (PRM-2). */
  promoCodes?(): Promise<PromoCode[]>;
  /** The counter's users, for a manager's stock override (STK-5, Q-194). */
  cashiers?(): Promise<ApprovalUser[]>;
  requestApproval?(action: ApprovalAction, approverUserId: number, pin: string): Promise<string>;
  /** The product's batches for the pick (SAF-1, Q-204). */
  batchesForPick?(productId: number): Promise<PickBatch[]>;
  /** The store's prescribers by name or registration number, offline (RX-4, Q-237). */
  searchPrescribers?(query: string): Promise<Prescriber[]>;
  /** Checks another user's PIN so the next bill can name them as dispenser (PRM-3, Q-238). */
  confirmDispenser?(userId: number, pin: string): Promise<void>;
  /** The other brands of the same verified medicine, those in stock first (SAF-3, Q-249). */
  substitutes?(productId: number): Promise<Substitute[]>;
  /** A QP confirms one brand in place of another; `pin` null when that QP is signed in (SAF-3, Q-251). */
  confirmSubstitute?(requestedProductId: number, productId: number, userId: number, pin: string | null): Promise<string>;
};

/** A phone search lists nothing before this many digits; a name search before this many letters (Q-150). */
const PHONE_SEARCH_DIGITS = 4;
const NAME_SEARCH_LETTERS = 2;
/** A new customer is offered only for a full phone number nobody has (Q-128, Q-150). */
const NEW_CUSTOMER_DIGITS = 10;
/** A new customer's phone is a Pakistani mobile number: 11 digits starting 03 (Q-152). */
export const MOBILE_PHONE = /^03\d{9}$/;
/** The digits of a phone number; +92, 0092 or 92 before a mobile number is its 0 (Q-269). */
export function phoneDigits(text: string): string {
  const digits = text.replace(/\D/g, "");
  if (/^\s*\+92|^\s*0092/.test(text)) return digits.replace(/^(00)?92(?=3|$)/, "0");
  return digits.length >= NEW_CUSTOMER_DIGITS ? digits.replace(/^92(?=3)/, "0") : digits;
}

/** The longest name on a bill (sale.schema.json bill_name). */
const MAX_BILL_NAME = 80;

/** A Pakistani mobile number as the design writes it, "0300 1234567"; anything else as it is. */
export function phoneLabel(phone: string): string {
  const digits = phone.replace(/\D/g, "");
  return digits.length === 11 && digits.startsWith("0") ? `${digits.slice(0, 4)} ${digits.slice(4)}` : phone;
}

/** The promo on a bill: min(cap, floor((subtotal - bill discount) x percent / 100)) (Q-150). */
export function promoPaisa(code: PromoCode, afterDiscount: bigint): bigint {
  if (afterDiscount <= 0n) return 0n;
  const share = (afterDiscount * BigInt(code.percent_off)) / 100n;
  const cap = BigInt(code.cap_paisa);
  return share < cap ? share : cap;
}

/** Medicines shown before a search until the counter's setting says otherwise (Q-136). */
export const DEFAULT_MEDICINES_ON_SCREEN = 24;

/** Wait after the last keystroke before searching. */
const SEARCH_DEBOUNCE_MS = 150;

type Method = "cash" | "card" | "transfer" | "credit";
type Wallet = "jazzcash" | "easypaisa" | "raast";
type SplitMethod = "cash" | "card" | "jazzcash" | "easypaisa" | "raast";

// The labels below are English keys of the i18n table, translated where they show.
const METHODS: { value: Method; label: string }[] = [
  { value: "cash", label: "Cash" },
  { value: "card", label: "Card" },
  { value: "transfer", label: "Transfer" },
  { value: "credit", label: "Credit" },
];

const WALLETS: { value: Wallet; label: string }[] = [
  { value: "jazzcash", label: "JazzCash" },
  { value: "easypaisa", label: "Easypaisa" },
  { value: "raast", label: "Raast" },
];

const SPLIT_METHODS: { value: SplitMethod; label: string }[] = [
  { value: "cash", label: "Cash" },
  { value: "card", label: "Card" },
  { value: "jazzcash", label: "JazzCash" },
  { value: "easypaisa", label: "Easypaisa" },
  { value: "raast", label: "Raast" },
];

/** An integer from the shell as a BigInt; never a fraction or an unsafe number. */
function exact(n: number): bigint {
  if (!Number.isSafeInteger(n)) throw new Error(`not an integer amount: ${n}`);
  return BigInt(n);
}

/**
 * intdiv(quantity_base_units x pack_price_paisa, pack_units): rounded down once for the line,
 * in integers, the same as the shell (SAF-2, Q-059).
 */
export function lineAmountPaisa(quantity: number, packPricePaisa: number, packUnits: number): bigint {
  const units = exact(packUnits);
  if (units < 1n) throw new Error("pack_units must be at least 1");
  return (exact(quantity) * exact(packPricePaisa)) / units;
}

export function rupees(paisa: bigint): string {
  const sign = paisa < 0n ? "-" : "";
  const abs = paisa < 0n ? -paisa : paisa;
  return `${sign}Rs ${abs / 100n}.${String(abs % 100n).padStart(2, "0")}`;
}

/** How a line is sold: whole packs of `pack`, or (loose) single base units priced through it. */
type Unit = { key: string; pack: CatalogPack; loose: boolean };

/** The design's FORMS table (docs/design/pos/Main.dc.html): label, colour and icon per dosage form. */
type Form = { label: string; fg: string; icon: string };
const FORMS: Record<string, Form> = {
  tablet: { label: "Tablet", fg: "#6D4AFF", icon: "M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18M5.6 5.6l12.8 12.8" },
  capsule: { label: "Capsule", fg: "#0B8DA6", icon: "M10.5 20.5a5 5 0 0 1-7-7l7-7a5 5 0 0 1 7 7zM7 10l7 7" },
  syrup: { label: "Syrup", fg: "#B4580C", icon: "M9 2h6M10 2v4L7 9v11a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2V9l-3-3V2M7 13h10" },
  inhaler: { label: "Inhaler", fg: "#D0407A", icon: "M8 2h6v8h3a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2v-6l1-4zM11 6h0" },
  sachet: { label: "Sachet", fg: "#0E8A5F", icon: "M5 3h14v18H5zM5 7h14M9 3v4M15 3v4" },
};

/**
 * The design's formOf: the product's form from the catalog (else its name) picks capsule, syrup,
 * inhaler or sachet, and anything else is drawn as a tablet. A synced form the table does not
 * name keeps its own word.
 */
function formOf(form: string | null, name: string): Form {
  const text = (form ?? name).toLowerCase();
  if (text.includes("capsule")) return FORMS.capsule;
  if (text.includes("syrup") || text.includes("suspension")) return FORMS.syrup;
  if (text.includes("inhaler")) return FORMS.inhaler;
  if (text.includes("sachet")) return FORMS.sachet;
  if (form && !text.includes("tablet")) return { ...FORMS.tablet, label: form.charAt(0).toUpperCase() + form.slice(1) };
  return FORMS.tablet;
}

type Product = { id: number; name: string; form: string | null; salt: string | null; packs: CatalogPack[]; units: Unit[] };

/** The product's recalled batch numbers; every pack of it carries the same list (RX-5). */
const recallsOf = (product: Product) => product.packs[0]?.recalls ?? [];

/** What selling the product needs (RX-1): the tap, a prescription's reference, or a full record. */
const levelOf = (product: Product) => (isControlled(product) ? "full_record" : (product.packs[0]?.capture_level ?? "none"));
const isControlled = (product: Product) => product.packs.some((p) => p.controlled || p.capture_level === "full_record");
const needsPrescription = (product: Product) => ["prescription_reference", "full_record"].includes(levelOf(product));
const needsTap = (product: Product) => levelOf(product) !== "none" && !needsPrescription(product);

/** What one prescription for these products must hold. */
const needsOf = (products: Product[]): PrescriptionNeeds => ({
  reference: products.some((p) => levelOf(p) === "prescription_reference"),
  fullRecord: products.some((p) => levelOf(p) === "full_record"),
});

/** The recalled numbers the shelf is still to be checked for, as text (Q-224). */
const toPull = (product: Product) =>
  recallsOf(product)
    .filter((r) => r.to_pull)
    .map((r) => r.number)
    .join(", ");

const conceptOf = (product: Product) => product.packs[0]?.substitute_concept_id ?? null;

/** A brand a QP confirmed in place of the one asked for: the shell's confirmation (SAF-3, Q-251). */
type Substitution = { confirmation: string; requestedName: string };

/** A bill line: one product, its batch when the counter asked (SAF-1), its own prescription if any (Q-235), and the brand it stands in for. */
type Line = { productId: number; unitKey: string; quantity: string; batch?: LineBatch; batchLabel?: string; prescription?: Prescription; substitution?: Substitution };

/** An item not in the catalog on the bill (CAT-3, Q-214). */
type ItemLine = { id: number; scanCode: string | null; name: string; mrpPaisa: number; quantity: number };

/** The "New item" dialog: a barcode no pack has, or a name typed (CAT-3, Q-214). */
type NewItem = { scanCode: string | null; name: string; mrp: string; quantity: string; error: string | null };

/** A barcode typed or scanned into the search box: 8 to 14 digits (EAN-8 to GTIN-14). */
const BARCODE = /^[0-9]{8,14}$/;

/** Rupees with at most two decimals, as paisa; null when not a price. */
function rupeesToPaisa(text: string): number | null {
  const m = /^([0-9]{1,9})(?:\.([0-9]{1,2}))?$/.exec(text.trim());
  if (m === null) return null;
  return Number(m[1]) * 100 + Number((m[2] ?? "").padEnd(2, "0"));
}

/** "12/2026" from "2026-12-31". */
function expiryMonth(expiry: string): string {
  return `${expiry.slice(5, 7)}/${expiry.slice(0, 4)}`;
}

function sameBatch(a?: LineBatch, b?: LineBatch): boolean {
  return JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
}

/** A pack of more than one unit: "Strip of 10", or "Pack of 10" when it has no name (CAT-1, Q-147). */
function namedPack(p: CatalogPack, t: Translate): string {
  const name = p.pack_name?.trim();
  return name ? t("{pack} of {n}", { pack: t(name), n: p.pack_units }) : t("Pack of {n}", { n: p.pack_units });
}

/** The design's pack label on a card: "Each" for a single unit, else the named pack size. */
function packLabel(p: CatalogPack, t: Translate): string {
  return p.pack_units === 1 ? t("Each") : namedPack(p, t);
}

/**
 * The "Sell by" switch's word: the unit word for a single unit or a loose sale ("Tablet"; "Unit"
 * for an unlinked product), else the pack's name ("Strip"), or "Pack of N" when it has none.
 */
function unitLabel(u: Unit, form: string | null, t: Translate): string {
  if (u.loose || u.pack.pack_units === 1) return t(unitWord(form));
  const name = u.pack.pack_name?.trim();
  return name ? t(name) : t("Pack of {n}", { n: u.pack.pack_units });
}

/** The units a product is sold in: the single unit first (loose when no pack is one), then its packs. */
function unitsOf(packs: CatalogPack[]): Unit[] {
  const units: Unit[] = packs.map((pack) => ({ key: `p${pack.pack_id}`, pack, loose: false }));
  if (packs.every((p) => p.pack_units > 1)) {
    const smallest = packs.reduce((a, b) => (b.pack_units < a.pack_units ? b : a));
    units.unshift({ key: `l${smallest.pack_id}`, pack: smallest, loose: true });
  }
  return units;
}

function groupProducts(packs: CatalogPack[]): Product[] {
  const byId = new Map<number, CatalogPack[]>();
  for (const p of packs) byId.set(p.product_id, [...(byId.get(p.product_id) ?? []), p]);
  return [...byId.entries()].map(([id, group]) => ({
    id,
    name: group[0].name,
    form: group.find((p) => p.form)?.form ?? null,
    salt: group[0].salt ?? null,
    packs: group,
    units: unitsOf(group),
  }));
}

type Split = { id: number; method: SplitMethod; amount: string; reference: string };

/** A message at the top of the bill panel (Q-143): a saved bill hides by itself, errors stay.
 * `override`: the bill went beyond counted stock and a manager may let it through (STK-5). */
type Toast = { kind: "ok" | "warn" | "error"; text: string; override?: boolean };

/** Below this window height the bill panel is tight (Q-270). */
const SHORT_WINDOW_PX = 900;

function useShortWindow(): boolean {
  const [short, setShort] = useState(() => window.innerHeight < SHORT_WINDOW_PX);
  useEffect(() => {
    const measure = () => setShort(window.innerHeight < SHORT_WINDOW_PX);
    window.addEventListener("resize", measure);
    return () => window.removeEventListener("resize", measure);
  }, []);
  return short;
}

/** How long a "bill saved" toast stays. */
const TOAST_MS = 4_000;

/** Where the top bar holds the customer chip and the "Add customer" button (Main.dc.html). */
export type SaleSlots = { customer: HTMLElement | null; addCustomer: HTMLElement | null };

// Styles from Main.dc.html, kept as the design writes them.
const box: CSSProperties = {
  minWidth: 0,
  height: 40,
  boxSizing: "border-box",
  display: "flex",
  alignItems: "center",
  gap: 6,
  padding: "0 4px 0 10px",
  border: "1px solid #E3E6EF",
  borderRadius: 10,
  background: "#FFFFFF",
  fontSize: 13,
  color: "#6B7187",
};
const boxInput: CSSProperties = {
  width: "100%",
  minWidth: 0,
  border: 0,
  padding: 0,
  background: "transparent",
  fontSize: 14,
  fontWeight: 500,
  color: "#1E2235",
};
const kbd: CSSProperties = {
  fontSize: 12,
  fontWeight: 500,
  background: "#FFFFFF",
  border: "1px solid #E3E6EF",
  borderRadius: 6,
  padding: "3px 7px",
};
const modalCard: CSSProperties = {
  width: 460,
  background: "#FFFFFF",
  borderRadius: 18,
  padding: 22,
  display: "flex",
  flexDirection: "column",
  gap: 14,
  boxShadow: "0 30px 70px rgba(0,0,0,.22)",
};
const closeX: CSSProperties = {
  width: 34,
  height: 34,
  border: 0,
  borderRadius: 9,
  background: "#F3F4F8",
  color: "#6B7187",
  fontSize: 18,
};
const textField: CSSProperties = {
  height: 44,
  boxSizing: "border-box",
  border: "1px solid #E3E6EF",
  borderRadius: 10,
  padding: "0 12px",
  fontSize: 15,
  background: "#FFFFFF",
};

function seg(on: boolean): CSSProperties {
  return {
    height: 26,
    padding: "0 8px",
    border: 0,
    borderRadius: 5,
    fontSize: 12,
    ...(on
      ? { background: "#FFFFFF", color: "#5536E0", fontWeight: 600, boxShadow: "0 1px 2px rgba(30,34,53,.12)" }
      : { background: "transparent", color: "#6B7187" }),
  };
}

function unitStyle(on: boolean): CSSProperties {
  return {
    height: 22,
    padding: "0 8px",
    border: 0,
    borderRadius: 5,
    fontSize: 11,
    ...(on
      ? { background: "#FFFFFF", color: "#5536E0", fontWeight: 600, boxShadow: "0 1px 2px rgba(30,34,53,.14)" }
      : { background: "transparent", color: "#6B7187", fontWeight: 500 }),
  };
}

function methodStyle(on: boolean, disabled: boolean): CSSProperties {
  return {
    height: 34,
    padding: 0,
    border: 0,
    borderRadius: 9,
    fontSize: 12,
    ...(on
      ? { background: "#FFFFFF", color: "#5536E0", fontWeight: 600, boxShadow: "0 1px 3px rgba(30,34,53,.12)" }
      : { background: "transparent", color: disabled ? "#A3A8BA" : "#4A5068", fontWeight: 500 }),
  };
}

function walletStyle(on: boolean): CSSProperties {
  return {
    flex: 1,
    height: 30,
    borderRadius: 8,
    fontSize: 12,
    ...(on
      ? { border: "1.5px solid #6D4AFF", background: "#F1EDFF", color: "#5536E0", fontWeight: 600 }
      : { border: "1px solid #E3E6EF", background: "#FFFFFF", color: "#4A5068", fontWeight: 500 }),
  };
}

function FormIcon({ form, size }: { form: Form; size: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d={form.icon} />
    </svg>
  );
}

/** Renders into the top bar's slot the app gives (nothing until the slot exists). */
function InSlot({ slots, slot, children }: { slots: SaleSlots; slot: keyof SaleSlots; children: ReactNode }) {
  const target = slots[slot];
  return target ? createPortal(children, target) : null;
}

export function SaleScreen({
  api,
  cashierUserId,
  signedInUserId = cashierUserId,
  leaseLapsed = false,
  storeUnpaid = false,
  maxDiscountPercent = 0,
  medicinesOnScreen = DEFAULT_MEDICINES_ON_SCREEN,
  active = true,
  slots,
  onSaved,
  businessDate,
  exchange = null,
  onClearExchange,
}: {
  api: SaleApi;
  cashierUserId?: number;
  /** Who unlocked the counter: a QP confirms a substitute without a PIN (Q-251). Never sent with the sale. */
  signedInUserId?: number;
  /** The licence lease lapsed (SYN-4): no new sale until a sync renews it. */
  leaseLapsed?: boolean;
  /** The last sync said the store is unpaid (PRM-6, Q-219): no new sale until a sync says it is paid. */
  storeUnpaid?: boolean;
  /** The store's bill discount limit, a whole percent from /sync/state (PRM-2, Q-127). */
  maxDiscountPercent?: number;
  /** How many medicines the panel shows before a search: the counter's POS setting (Q-136). */
  medicinesOnScreen?: number;
  /** The screen is on show and unlocked: its keyboard shortcuts work (F2, F4, F12). */
  active?: boolean;
  /** The top bar's places for the customer chip and "Add customer" (Main.dc.html). */
  slots?: SaleSlots;
  /** Called after the shell has saved a bill (the app then syncs, Q-143). */
  onSaved?: (done: Completed) => void;
  /** The bill's business date, YYYY-MM-DD: promo codes apply from their first to their last day. */
  businessDate?: string;
  /** Items given back on the Returns screen, credited against this bill (RET-1, Q-162). */
  exchange?: ExchangeCredit | null;
  /** The exchange is dropped, or saved with the bill. */
  onClearExchange?: () => void;
}) {
  const t = useT();
  const today = businessDate ?? localYmd();
  const [packs, setPacks] = useState<CatalogPack[]>([]);
  const [query, setQuery] = useState("");
  const [lines, setLines] = useState<Line[]>([]);
  const [items, setItems] = useState<ItemLine[]>([]);
  const [newItem, setNewItem] = useState<NewItem | null>(null);
  const [saving, setSaving] = useState(false);
  const [toast, setToast] = useState<Toast | null>(null);
  const [overrideOpen, setOverrideOpen] = useState(false);
  // The product whose batch is being picked, and its list (SAF-1, Q-204).
  const [pickFor, setPickFor] = useState<{ product: Product; batches: PickBatch[]; substitution?: Substitution } | null>(null);
  // The medicine whose substitutes are on show (SAF-3).
  const [substitutesFor, setSubstitutesFor] = useState<Product | null>(null);
  // What the bill captures (RX-1): the tap, the prescription, who dispensed. `prescribing` is the
  // dialog open, for the bill or for one line.
  const [checked, setChecked] = useState(false);
  const [prescription, setPrescription] = useState<Prescription | null>(null);
  const [prescribing, setPrescribing] = useState<{ line: Line | null } | null>(null);
  const [dispenser, setDispenser] = useState<ApprovalUser | null>(null);
  const [dispenserOpen, setDispenserOpen] = useState(false);
  const canOverride = api.cashiers !== undefined && api.requestApproval !== undefined;
  const [method, setMethod] = useState<Method>("cash");
  const [wallet, setWallet] = useState<Wallet>("jazzcash");
  const [reference, setReference] = useState("");
  const [received, setReceived] = useState("");
  const [discount, setDiscount] = useState("");
  const [discountInPercent, setDiscountInPercent] = useState(false);
  const [splits, setSplits] = useState<Split[]>([]);
  const [customer, setCustomer] = useState<CustomerSummary | null>(null);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [customerQuery, setCustomerQuery] = useState("");
  const [customerResults, setCustomerResults] = useState<CustomerSummary[]>([]);
  const [searchedFor, setSearchedFor] = useState("");
  const [picked, setPicked] = useState<CustomerSummary | null>(null);
  const [billNameInput, setBillNameInput] = useState("");
  // The name printed on this bill, when it is not the customer's own (ACC-1, Q-128).
  const [billName, setBillName] = useState<string | null>(null);
  const [newName, setNewName] = useState("");
  const [promoCodes, setPromoCodes] = useState<PromoCode[]>([]);
  const [promoInput, setPromoInput] = useState("");
  const [promo, setPromo] = useState<PromoCode | null>(null);
  // On a short window the promo code hides behind a link, for more room for the medicines (Q-270).
  const tight = useShortWindow();
  const [promoOpen, setPromoOpen] = useState(false);
  const promoHidden = tight && !promoOpen && promo === null;
  const [pickerError, setPickerError] = useState<string | null>(null);
  // The field a refusal is about (LOC-2): discount, reference, received, promo, newName,
  // amount-<split id>, reference-<split id>, checked or prescription.
  const fields = useFieldFault<string>();
  const searchRef = useRef<HTMLInputElement>(null);
  const focusAfterSaving = useRef<Element | null>(null);

  useEffect(() => {
    let live = true;
    api
      .catalog()
      .then((list) => live && setPacks(list))
      .catch((e: unknown) => live && setToast({ kind: "error", text: plainError(e, t) }));
    return () => {
      live = false;
    };
  }, [api]);

  // The store's promo codes, read again with the catalog after every sync (PRM-2).
  useEffect(() => {
    let live = true;
    api.promoCodes?.().then(
      (list) => live && setPromoCodes(list ?? []),
      () => undefined,
    );
    return () => {
      live = false;
    };
  }, [api]);

  // A saved bill's toast hides by itself after a few seconds (Q-143), an error after 6 seconds
  // (LOC-2); a warning stays until closed.
  useEffect(() => {
    if (toast === null || toast.kind === "warn" || toast.override) return;
    const timer = setTimeout(() => setToast((current) => (current === toast ? null : current)), toast.kind === "ok" ? TOAST_MS : ERROR_TOAST_MS);
    return () => clearTimeout(timer);
  }, [toast]);

  /** Editing the field at fault clears its mark and the error toast (LOC-2). */
  function edited(field: string) {
    if (fields.fault !== field) return;
    fields.clear(field);
    setToast((current) => (current?.kind === "error" ? null : current));
  }

  // Search as the cashier types (Q-150): with digits it is a phone search from 4 digits, else a
  // name search from 2 letters; nothing is searched below that.
  const queryDigits = phoneDigits(customerQuery);
  const queryText = queryDigits === customerQuery.replace(/\D/g, "") ? customerQuery.trim() : queryDigits;
  const phoneSearch = queryDigits !== "";
  const searchable = phoneSearch ? queryDigits.length >= PHONE_SEARCH_DIGITS : queryText.length >= NAME_SEARCH_LETTERS;
  useEffect(() => {
    const text = queryText;
    if (!searchable || !api.searchCustomers) {
      setCustomerResults([]);
      setSearchedFor("");
      return;
    }
    let live = true;
    const timer = setTimeout(() => {
      api.searchCustomers?.(text).then(
        (found) => {
          if (!live) return;
          setCustomerResults(found);
          setSearchedFor(text);
        },
        (e: unknown) => live && setPickerError(plainError(e, t)),
      );
    }, SEARCH_DEBOUNCE_MS);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [api, customerQuery, searchable]);

  const products = useMemo(() => groupProducts(packs), [packs]);
  const shown = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (q === "") return products.slice(0, Math.max(1, medicinesOnScreen));
    // By name or barcode first, then by salt, its words in any order (SAF-3, Q-250).
    const words = q.split(/[\s,/+]+/).filter((w) => w !== "");
    const named = products.filter((p) => p.name.toLowerCase().includes(q) || p.packs.some((k) => (k.gtin ?? "").includes(q)));
    const byName = new Set(named);
    const salted = products.filter((p) => {
      const salt = p.salt?.toLowerCase();
      return salt !== undefined && words.length > 0 && !byName.has(p) && words.every((w) => salt.includes(w));
    });
    return [...named, ...salted];
  }, [products, query, medicinesOnScreen]);

  // The verified medicines with more than one brand; an exchange offers no substitutes (Q-252).
  const canSubstitute = api.substitutes !== undefined && api.confirmSubstitute !== undefined && api.cashiers !== undefined && exchange === null;
  const conceptsWithBrands = useMemo(() => {
    const seen = new Set<number>();
    const several = new Set<number>();
    for (const p of products) {
      const concept = conceptOf(p);
      if (concept === null) continue;
      if (seen.has(concept)) several.add(concept);
      seen.add(concept);
    }
    return several;
  }, [products]);
  const hasSubstitutes = (p: Product) => canSubstitute && conceptsWithBrands.has(conceptOf(p) ?? -1);

  const priced = lines.map((line) => {
    const product = products.find((p) => p.id === line.productId);
    const unit = product?.units.find((u) => u.key === line.unitKey);
    const typed = wholeNumber(line.quantity, 1_000_000);
    const quantity = typed !== null && typed >= 1 ? typed : null;
    // Whole packs of the chosen pack, or loose base units (SAF-2).
    const base = quantity === null || !unit ? null : unit.loose ? quantity : quantity * unit.pack.pack_units;
    const amount = base === null || !unit ? 0n : lineAmountPaisa(base, unit.pack.pack_price_paisa, unit.pack.pack_units);
    return { line, product, unit, quantity, base, amount };
  });
  const tapNeeded = items.length > 0 || priced.some((l) => l.product && needsTap(l.product));
  const prescribed = priced.flatMap((l) => (l.product && needsPrescription(l.product) ? [{ line: l.line, product: l.product }] : []));
  const onBillPrescription = prescribed.filter((l) => l.line.prescription === undefined).map((l) => l.product);
  const controlledOnBill = prescribed.some((l) => isControlled(l.product));
  // Who dispensed is recorded for a controlled medicine and for a substitute (PRM-3).
  const dispenserOnBill = controlledOnBill || lines.some((l) => l.substitution !== undefined);
  const subtotal = priced.reduce((sum, l) => sum + l.amount, 0n);
  // Items not in the catalog sell at their MRP: no share of the discount or promo (CAT-3, Q-214).
  const itemsTotal = items.reduce((sum, i) => sum + BigInt(i.mrpPaisa) * BigInt(i.quantity), 0n);
  const empty = lines.length === 0 && items.length === 0;
  // Cards are taller once any of them shows a salt.
  const anySalt = shown.some((p) => p.salt !== null);
  const lineCount = lines.length + items.length;

  // The bill discount, typed once in whole rupees or whole percent (Q-127).
  const typedDiscount = discount.trim() === "" ? 0 : wholeNumber(discount);
  const discountValid = typedDiscount !== null;
  const discountPaisa: bigint = !discountValid
    ? 0n
    : discountInPercent
      ? (subtotal * BigInt(typedDiscount)) / 100n
      : BigInt(typedDiscount) * 100n;
  const discountShown = discountPaisa > subtotal ? subtotal : discountPaisa;
  // The promo comes after the typed discount and never counts against the store's limit (Q-150).
  const promoShown = promo === null ? 0n : promoPaisa(promo, subtotal - discountShown);
  // An exchange's credit comes off the bill; a negative total is paid back in cash (Q-162).
  const credit = exchange === null ? 0n : BigInt(exchange.credit_paisa);
  const exactTotal = subtotal - discountShown - promoShown + itemsTotal - credit;

  const splitTotal = splits.reduce((sum, s) => sum + BigInt(wholeNumber(s.amount) ?? 0) * 100n, 0n);
  // The cash part of the bill: what the first method takes if it is cash, plus every added
  // payment that is cash. Change is Received less that part only (ACC-4, Q-138).
  const cashSplits = splits.filter((s) => s.method === "cash").reduce((sum, s) => sum + BigInt(wholeNumber(s.amount) ?? 0) * 100n, 0n);
  // The cash part rounds down to the whole rupee, card, wallet and khata stay exact (ACC-4,
  // Q-268). Cash paid back in an exchange is what is left after the khata, as the shell splits it.
  const exactFirst = exactTotal - splitTotal;
  const exactCash = exactFirst < 0n || method === "cash" ? exactFirst + cashSplits : cashSplits;
  const khataBack = BigInt(exchange?.khata_paisa ?? 0);
  const cashBack = exactTotal < 0n && -exactTotal > khataBack ? -exactTotal - khataBack : 0n;
  const rounding = exactTotal < 0n ? cashBack % 100n : exactCash > 0n ? exactCash % 100n : 0n;
  const total = exactTotal < 0n ? exactTotal + rounding : exactTotal - rounding;
  const firstAmount = total - splitTotal;
  const cashPart = (method === "cash" && firstAmount > 0n ? firstAmount : 0n) + cashSplits;
  // With split payments, Received is not used: the payments themselves are what the customer
  // handed over, and anything above the bill is change, given back out of the cash payment (Q-151).
  const hasSplits = splits.length > 0;
  const splitChange = hasSplits && firstAmount < 0n ? -firstAmount : 0n;
  const takesCash = !hasSplits && method === "cash";
  const receivedPaisa = takesCash && received.trim() !== "" ? BigInt(wholeNumber(received) ?? 0) * 100n : null;
  const change = hasSplits ? splitChange : receivedPaisa === null ? 0n : receivedPaisa - cashPart;

  /** Empties the bill for the next customer: lines, payments, discount and customer. */
  function resetBill() {
    setLines([]);
    setItems([]);
    clearPayment();
    setDiscount("");
    setDiscountInPercent(false);
    setCustomer(null);
    setBillName(null);
    clearPromo();
    clearCapture();
  }

  function clearCapture() {
    setChecked(false);
    setPrescription(null);
    setPrescribing(null);
    setDispenser(null);
  }

  function clearPromo() {
    setPromoInput("");
    setPromoOpen(false);
    setPromo(null);
    fields.clear("promo");
  }

  /** Applies the typed code when the store has it, active, on the bill's business date (Q-129, Q-149). */
  function applyPromo() {
    const code = promoInput.trim().toUpperCase();
    const found = promoCodes.find((c) => c.code === code);
    if (found && found.active && found.valid_from <= today && today <= found.valid_to) {
      setPromo(found);
      setPromoInput(found.code);
      fields.clear("promo");
    } else {
      setPromo(null);
      fields.refuse("promo", t("That code is not valid."));
    }
  }

  /** Clear: the bill and its payment start afresh; only the customer stays. */
  function clearBill() {
    setLines([]);
    setItems([]);
    setDiscount("");
    clearPromo();
    clearPayment();
    clearCapture();
    if (toast?.kind === "error") setToast(null);
  }

  /** Back to cash, with no reference, split payment or marked field. */
  function clearPayment() {
    setMethod("cash");
    setWallet("jazzcash");
    setReference("");
    setReceived("");
    setSplits([]);
    fields.clear();
  }

  /** A product whose shell asks for its batch opens the pick first (SAF-1, Q-190). */
  async function chooseProduct(product: Product, substitution?: Substitution) {
    if (toast?.kind === "error") setToast(null);
    if (!product.packs.some((p) => p.batch_question)) {
      addProduct(product, undefined, undefined, substitution);
      // Recalled, but nothing on record to pick: the cashier checks the pack (Q-224).
      const numbers = toPull(product);
      if (numbers !== "") setToast({ kind: "warn", text: t("{name}: batch {numbers} is recalled. Check the pack before you sell it.", { name: product.name, numbers }) });
      return;
    }
    const batches = api.batchesForPick ? await api.batchesForPick(product.id) : [];
    setPickFor({ product, batches, substitution });
  }

  function addProduct(product: Product, batch?: LineBatch, batchLabel?: string, substitution?: Substitution) {
    if (toast?.kind === "error") setToast(null);
    // A medicine added after the tap has not been checked (Q-234).
    if (needsTap(product)) setChecked(false);
    setLines((current) => {
      const existing = current.find((l) => l.productId === product.id && sameBatch(l.batch, batch) && l.substitution?.confirmation === substitution?.confirmation);
      if (existing) {
        const next = (wholeNumber(existing.quantity, 999_999) ?? 0) + 1;
        return current.map((l) => (l === existing ? { ...l, quantity: String(next) } : l));
      }
      const line: Line = { productId: product.id, unitKey: product.units.find((u) => !u.loose)?.key ?? product.units[0].key, quantity: "1" };
      if (batch !== undefined) {
        line.batch = batch;
        line.batchLabel = batchLabel;
      }
      if (substitution !== undefined) line.substitution = substitution;
      return [...current, line];
    });
  }

  function pickBatch(b: PickBatch | null) {
    if (pickFor === null || (b !== null && (b.expired || b.recalled))) return;
    if (b === null) addProduct(pickFor.product, { kind: "not_listed" }, t("Batch not in list"), pickFor.substitution);
    else addProduct(pickFor.product, { kind: "picked", batch_id: b.batch_id }, t("Batch {number} · Exp {month}", { number: b.number, month: expiryMonth(b.expiry) }), pickFor.substitution);
    setPickFor(null);
  }

  /** The batch typed from a controlled medicine's pack (SAF-4, Q-239). */
  function useTypedBatch(number: string, expiry: string) {
    if (pickFor === null) return;
    addProduct(pickFor.product, { kind: "typed", number, expiry }, t("Batch {number} · Exp {month}", { number, month: expiryMonth(expiry) }), pickFor.substitution);
    setPickFor(null);
  }

  const closePick = () => setPickFor(null);
  useEscape(pickFor !== null, closePick);

  function updateLine(line: Line, change: Partial<Line>) {
    setLines((current) => current.map((l) => (l === line ? { ...l, ...change } : l)));
  }

  function step(line: Line, delta: number) {
    const next = (wholeNumber(line.quantity, 999_999) ?? 0) + delta;
    if (next < 1) {
      setLines((current) => current.filter((l) => l !== line));
      return;
    }
    updateLine(line, { quantity: String(next) });
  }

  function onSearchKey(key: string) {
    if (key !== "Enter") return;
    const q = query.trim();
    // A GS1 DataMatrix answers the batch question itself (STK-2, Q-203).
    const scan = parseGs1(q);
    if (scan !== null) {
      const product = products.find((p) => p.packs.some((k) => k.gtin === scan.gtin));
      setQuery("");
      if (!product) {
        openNewItem(scan.gtin);
        return;
      }
      if (scan.batch === null || scan.expiry === null) {
        void chooseProduct(product);
        return;
      }
      const scanned = scan.batch.trim().toUpperCase();
      if (recallsOf(product).some((r) => r.number.trim().toUpperCase() === scanned)) {
        setToast({ kind: "error", text: t("This batch is recalled. Do not sell it; set the pack aside.") });
        return;
      }
      if (scan.expiry < today) {
        setToast({ kind: "error", text: t("This batch has expired. Do not sell it.") });
        return;
      }
      addProduct(product, { kind: "scanned", number: scan.batch, expiry: scan.expiry }, t("Batch {number} · Exp {month}", { number: scan.batch, month: expiryMonth(scan.expiry) }));
      return;
    }
    const exact = products.find((p) => p.packs.some((k) => k.gtin === q));
    // A barcode no pack has is an item not in the catalog; a known one is always its product (CAT-3).
    if (exact === undefined && BARCODE.test(q)) {
      setQuery("");
      openNewItem(q);
      return;
    }
    const hit = exact ?? (shown.length === 1 ? shown[0] : undefined);
    if (hit) {
      void chooseProduct(hit);
      setQuery("");
    }
  }

  /** Opens "New item" for a barcode no pack has, or with none for an item typed by name (CAT-3). */
  function openNewItem(scanCode: string | null) {
    if (toast?.kind === "error") setToast(null);
    setNewItem({ scanCode, name: "", mrp: "", quantity: "1", error: null });
  }

  function addNewItem() {
    if (newItem === null) return;
    const name = newItem.name.trim();
    const mrp = rupeesToPaisa(newItem.mrp);
    const quantity = wholeNumber(newItem.quantity, 1_000_000);
    const refuse = (error: string) => setNewItem({ ...newItem, error });
    if (newItem.scanCode === null && name === "") return refuse(t("Type the item's name, or scan its barcode."));
    if (mrp === null) return refuse(t("Enter the MRP printed on the item, in rupees."));
    if (quantity === null || quantity < 1) return refuse(t("Enter a whole quantity of 1 or more."));
    setItems((current) => [...current, { id: (current[current.length - 1]?.id ?? 0) + 1, scanCode: newItem.scanCode, name, mrpPaisa: mrp, quantity }]);
    setChecked(false);
    setNewItem(null);
  }

  const closeNewItem = () => setNewItem(null);
  useEscape(newItem !== null, closeNewItem);

  function chooseCustomer(chosen: CustomerSummary, name: string | null = null) {
    setCustomer(chosen);
    setBillName(name);
    closePicker();
  }

  function pick(c: CustomerSummary) {
    setPicked(c);
    setBillNameInput(c.name);
  }

  function closePicker() {
    setPickerOpen(false);
    setCustomerQuery("");
    setCustomerResults([]);
    setSearchedFor("");
    setPicked(null);
    setBillNameInput("");
    setNewName("");
    setPickerError(null);
    fields.clear("newName");
  }

  useEscape(pickerOpen, closePicker);

  // A new customer only for a full phone number that nobody has (Q-128, Q-150).
  const shownResults = searchable && searchedFor === queryText ? customerResults : [];
  const noOneFound = phoneSearch && queryDigits.length >= NEW_CUSTOMER_DIGITS && searchedFor === queryText && customerResults.length === 0;
  const creating = noOneFound && MOBILE_PHONE.test(queryDigits);
  // A full number that is not a mobile number is marked at once, before the search returns (LOC-2).
  const phoneWrong = phoneSearch && queryDigits.length >= NEW_CUSTOMER_DIGITS && (!queryDigits.startsWith("03") || queryDigits.length > 11);
  const badPhone = (noOneFound && !creating) || phoneWrong;

  async function useCustomer() {
    setPickerError(null);
    if (creating) {
      if (!api.createCustomer) return;
      if (newName.trim() === "") {
        setPickerError(t("Enter the new customer's name."));
        fields.refuse("newName", t("Enter the new customer's name."));
        return;
      }
      try {
        chooseCustomer(await api.createCustomer(newName.trim(), queryDigits));
      } catch (e) {
        setPickerError(t("The customer was not created: {error}", { error: plainError(e, t) }));
      }
      return;
    }
    if (picked) {
      const name = billNameInput.trim();
      if (name.length > MAX_BILL_NAME) {
        setPickerError(t("The name on the bill can be at most {n} characters.", { n: MAX_BILL_NAME }));
        return;
      }
      chooseCustomer(picked, name === "" || name === picked.name ? null : name);
    }
  }

  /** The method the first payment uses, as an added payment's method names it (credit has none). */
  const firstUsed: SplitMethod | null = method === "cash" ? "cash" : method === "card" ? "card" : method === "transfer" ? wallet : null;

  /** Each method once per bill: used by the first payment or by another added payment. Cash can
   *  always be added, even when the first payment is cash: the two go out as one cash payment (Q-153). */
  function usedElsewhere(id: number): Set<SplitMethod> {
    const used = new Set<SplitMethod>();
    if (firstUsed !== null && firstUsed !== "cash") used.add(firstUsed);
    for (const s of splits) if (s.id !== id) used.add(s.method);
    return used;
  }

  /** The methods no payment on the bill uses yet. */
  const freeMethods = SPLIT_METHODS.filter((m) => (m.value === "cash" || m.value !== firstUsed) && !splits.some((s) => s.method === m.value));

  /** A first-payment method an added payment already uses (a transfer needs a free provider). */
  function firstMethodTaken(m: Method): boolean {
    if (m === "transfer") return WALLETS.every((w) => splits.some((s) => s.method === w.value));
    return m !== "credit" && m !== "cash" && splits.some((s) => s.method === m);
  }

  function addSplit() {
    const free = freeMethods[0];
    if (!free) return;
    setSplits((current) => [...current, { id: (current[current.length - 1]?.id ?? 1) + 1, method: free.value, amount: "", reference: "" }]);
  }

  function removeSplit(id: number) {
    setSplits((current) => current.filter((s) => s.id !== id));
  }

  function updateSplit(id: number, change: Partial<Split>) {
    setSplits((current) => current.map((s) => (s.id === id ? { ...s, ...change } : s)));
  }

  /** The draft, or why the bill cannot be paid yet. Nothing is sent when it is refused. */
  function buildDraft(): SaleDraft | Refusal {
    const no = (text: string, field?: string): Refusal => ({ refused: text, field });
    if (priced.some((l) => l.base === null)) return no(t("Enter a whole quantity of 1 or more for every medicine."));
    // The prescription and the tap (RX-1, Q-234, Q-235); the shell refuses the same.
    if (prescribed.some(({ line, product }) => !isComplete(line.prescription ?? prescription, needsOf([product])))) {
      return no(t("Enter the prescription for the medicines that need one."), "prescription");
    }
    if (tapNeeded && !checked) return no(t("Tick “Medicines checked” once you have checked the medicines."), "checked");
    if (!discountValid) return no(t("Enter the discount as a whole number."), "discount");
    let billDiscount: BillDiscount | undefined;
    if (typedDiscount !== null && typedDiscount > 0) {
      if (discountInPercent && typedDiscount > 100) return no(t("A discount above 100% is not possible."), "discount");
      // discount x 100 > subtotal x limit (PRM-2): refused on the counter, as the shell does.
      if (discountPaisa > subtotal || discountPaisa * 100n > subtotal * BigInt(maxDiscountPercent)) {
        return no(t("Above the store's limit of {n}%. Use a promo code, or ask the owner to change the limit.", { n: maxDiscountPercent }), "discount");
      }
      billDiscount = discountInPercent
        ? { kind: "percent", percent: typedDiscount }
        : { kind: "amount", amount_paisa: typedDiscount * 100 };
    }

    const tenders: Tender[] = [];
    if (splitChange > cashSplits) return no(t("The payments add up to more than the bill. Change can only be given from a cash payment."));
    if (firstAmount > 0n) {
      const amount_paisa = Number(firstAmount);
      if (method === "credit") {
        if (customer === null) return no(t("Credit needs a customer. Pick one at the top."));
        tenders.push({ method: "udhaar", amount_paisa });
      } else if (method === "cash") {
        tenders.push({ method: "cash", amount_paisa });
      } else {
        const ref = reference.trim();
        if (ref === "") return no(t("A card or transfer needs its payment reference."), "reference");
        tenders.push({ method: method === "card" ? "card" : wallet, amount_paisa, reference: ref });
      }
    }
    if (takesCash && received.trim() !== "" && wholeNumber(received) === null) return no(t("Enter the cash received in whole rupees."), "received");
    if (receivedPaisa !== null && receivedPaisa < cashPart) return no(t("The cash received is less than the cash due."), "received");
    for (const [i, s] of splits.entries()) {
      const rupeesTyped = wholeNumber(s.amount);
      if (rupeesTyped === null || rupeesTyped < 1) return no(t("Enter the amount of payment {n} in whole rupees.", { n: i + 2 }), `amount-${s.id}`);
      // The change comes out of the cash payment, so the cash tender is what the shop keeps (Q-151).
      const kept = s.method === "cash" ? rupeesTyped * 100 - Number(splitChange) : rupeesTyped * 100;
      if (kept === 0) continue;
      const tender: Tender = { method: s.method, amount_paisa: kept };
      if (s.method !== "cash") {
        if (s.reference.trim() === "") return no(t("Payment {n} needs its payment reference.", { n: i + 2 }), `reference-${s.id}`);
        tender.reference = s.reference.trim();
      }
      tenders.push(tender);
    }

    // Cash first and cash added are one cash payment (Q-153).
    const cashTenders = tenders.filter((t) => t.method === "cash");
    if (cashTenders.length > 1) {
      const cashTotal = cashTenders.reduce((sum, t) => sum + t.amount_paisa, 0);
      tenders.splice(0, tenders.length, ...tenders.filter((t) => t.method !== "cash"));
      tenders.unshift({ method: "cash", amount_paisa: cashTotal });
    }
    // Under a rupee in cash cannot be taken beside another payment (Q-268).
    if (exactTotal >= 0n && rounding > 0n && tenders.length > 0 && !tenders.some((t) => t.method === "cash")) {
      return no(t("The cash part is less than one rupee. Put the whole bill on the other payment."));
    }
    const methodsUsed = tenders.map((t) => t.method);
    if (new Set(methodsUsed).size !== methodsUsed.length) return no(t("Each payment method can be used only once on a bill. Remove the repeated payment."));

    // Added before the exchange began (Q-252).
    if (exchange !== null && lines.some((l) => l.substitution !== undefined)) {
      return no(t("An exchange cannot include a substitute. Remove it, or sell it on its own bill."));
    }

    const draft: SaleDraft = {
      lines: priced.map((l) => ({
        pack_id: l.unit!.pack.pack_id,
        quantity_base_units: l.base!,
        ...(l.line.batch ? { batch: l.line.batch } : {}),
        ...(l.line.prescription ? { prescription: l.line.prescription } : {}),
        ...(l.line.substitution ? { substitution: l.line.substitution.confirmation } : {}),
      })),
    };
    if (tapNeeded) draft.medicines_checked = true;
    if (prescription !== null && onBillPrescription.length > 0) draft.prescription = prescription;
    if (dispenser !== null && dispenserOnBill) draft.dispensed_by_user_id = dispenser.user_id;
    if (items.length > 0) {
      draft.provisional_lines = items.map((i) => ({
        ...(i.scanCode !== null ? { scan_code: i.scanCode } : {}),
        ...(i.name !== "" ? { name: i.name } : {}),
        mrp_paisa: i.mrpPaisa,
        quantity_base_units: i.quantity,
      }));
    }
    if (tenders.length > 0) draft.tenders = tenders;
    if (billDiscount) draft.bill_discount = billDiscount;
    // The shell rounds what it pays back itself.
    if (exactTotal >= 0n && rounding > 0n) draft.cash_rounding_paisa = -Number(rounding);
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;
    if (customer !== null) {
      draft.customer = customer.customer;
      // The name on the bill, or the customer's own (ACC-1, Q-128); a walk-in bill has none.
      draft.bill_name = (billName ?? customer.name).trim().slice(0, MAX_BILL_NAME);
      if (draft.bill_name === "") delete draft.bill_name;
    }
    if (promo !== null) draft.promo_code = promo.code;
    if (exchange !== null) {
      // One return document: no name on the bill and no promo code (return.schema.json).
      draft.exchange = { receipt_number: exchange.receipt_number, lines: exchange.lines };
      delete draft.bill_name;
      delete draft.promo_code;
    }
    return draft;
  }

  /** The medicines of the shell's "not_enough_stock: 11 (4 left)", as "Panadol 500mg (4 left)". */
  function namesLeft(refusal: string): string {
    return [...refusal.matchAll(/(\d+)(?: \((-?\d+) left\))?/g)]
      .map(([, id, left]) => {
        const name = products.find((p) => p.id === Number(id))?.name ?? "";
        return left === undefined ? name : t("{name} ({n} left)", { name, n: Math.max(Number(left), 0) });
      })
      .join(", ");
  }

  async function complete(stockOverrideApprovalId?: string) {
    if (empty || saving || leaseLapsed || storeUnpaid) return;
    setToast(null);
    const draft = buildDraft();
    if ("refused" in draft) {
      setToast({ kind: "error", text: draft.refused });
      if (draft.field !== undefined) fields.refuse(draft.field, draft.refused);
      else fields.clear();
      return;
    }
    if (stockOverrideApprovalId !== undefined) draft.stock_override_approval_id = stockOverrideApprovalId;
    focusAfterSaving.current = document.activeElement;
    setSaving(true);
    try {
      const done = await api.completeSale(draft);
      // Straight to a new bill (Q-143); the receipt number shows in the toast.
      resetBill();
      if (exchange !== null) onClearExchange?.();
      const saved = done.printed ? t("Bill {number} saved", { number: done.receipt_number }) : t("Bill {number} saved. The receipt did not print.", { number: done.receipt_number });
      setToast(
        done.shift_opened
          ? { kind: "warn", text: `${saved}${done.printed ? ". " : " "}${t("No shift was open, so a shift opened with a float of Rs 0.")}` }
          : { kind: done.printed ? "ok" : "warn", text: saved },
      );
      onSaved?.(done);
    } catch (e) {
      // Online, beyond counted stock with sell-through off: the bill is kept (STK-5, Q-194).
      if (message(e).includes("not_enough_stock")) {
        const names = namesLeft(message(e));
        setToast({
          kind: "error",
          text: canOverride ? t("Not enough stock: {names}. A manager can let it through.", { names }) : t("Not enough stock: {names}.", { names }),
          override: canOverride,
        });
      } else if (customer !== null && /beyond the credit limit/.test(message(e)) && customer.limit_paisa > 0) {
        setToast({
          kind: "error",
          text: t("{name} has only {amount} of udhaar left. Take the rest another way, or ask the owner to raise the limit.", { name: customer.name, amount: rupees(exact(Math.max(customer.credit_remaining_paisa, 0))) }),
        });
      } else if (customer !== null && /credit limit/.test(message(e))) {
        // Udhaar needs a customer the server knows, with a limit set there (ACC-1, Q-269).
        setToast({ kind: "error", text: t("{name} cannot take udhaar yet. It needs a first bill paid another way, then a limit set by the owner.", { name: customer.name }) });
      } else if (message(e).includes("recalled_batch")) {
        // Recalled since it was added to the bill: never sold (SAF-1, RX-5).
        setToast({ kind: "error", text: t("A batch on this bill is recalled. Remove it and set the pack aside.") });
      } else if (message(e).includes("expired_batch")) {
        // The shell's trusted date says the batch has expired: never sold (SAF-1).
        setToast({ kind: "error", text: t("A batch on this bill has expired. Remove it and pick another.") });
      } else if (message(e).includes("name_only_cap")) {
        // At most 5 items by name a shift (CAT-3, Q-214).
        setToast({ kind: "error", text: t("No more items by name this shift. Scan the item's barcode, or remove it.") });
      } else if (message(e).includes("medicines_not_checked")) {
        // The catalog changed since the last sync the screen read (RX-1).
        setToast({ kind: "error", text: t("Tick “Medicines checked” once you have checked the medicines.") });
      } else if (message(e).includes("prescription_required")) {
        setToast({ kind: "error", text: t("Enter the prescription for the medicines that need one.") });
      } else if (message(e).includes("must enter their own PIN")) {
        // The counter locked since they entered it (PRM-3, Q-238).
        setDispenser(null);
        setToast({ kind: "error", text: t("The person who dispensed must enter their PIN again.") });
      } else if (message(e).includes("must confirm the substitute")) {
        // The shell no longer holds the confirmation, for example after the app restarted (SAF-3).
        setToast({ kind: "error", text: t("The substitute must be confirmed again. Remove it and choose it once more.") });
      } else if (message(e).includes("batch_required")) {
        setToast({ kind: "error", text: t("Choose the batch for every medicine the counter asks about.") });
      } else {
        setToast({ kind: "error", text: t("The bill was not saved: {error}", { error: plainError(e, t) }) });
      }
    } finally {
      setSaving(false);
    }
  }

  // The screen takes no focus while it saves; afterwards the next scan goes where it would have.
  useEffect(() => {
    if (saving) return;
    const target = focusAfterSaving.current;
    focusAfterSaving.current = null;
    if (target instanceof HTMLElement && target.isConnected && target !== document.body) target.focus();
  }, [saving]);

  // F2 search, F4 customer, F12 pay (Main.dc.html shortcut chips; Q-143).
  const openPicker = () => {
    if (!saving) setPickerOpen(true);
  };
  const keys = useRef({ complete, openPicker });
  keys.current = { complete, openPicker };
  useEffect(() => {
    if (!active) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "F2") {
        e.preventDefault();
        searchRef.current?.focus();
      } else if (e.key === "F4") {
        e.preventDefault();
        keys.current.openPicker();
      } else if (e.key === "F12") {
        e.preventDefault();
        void keys.current.complete();
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [active]);

  // The medicines the open prescription dialog is for.
  const dialogProducts = prescribing === null ? [] : prescribing.line === null ? onBillPrescription : prescribed.filter((l) => l.line === prescribing.line).map((l) => l.product);

  const short = receivedPaisa !== null && change < 0n;
  // Still to pay: the cash still to collect. Change: what goes back to the customer (Q-154).
  const stillToPay =
    empty
      ? 0n
      : hasSplits
        ? method === "cash" && firstAmount > 0n
          ? firstAmount
          : 0n
        : takesCash
          ? receivedPaisa === null
            ? cashPart
            : change < 0n
              ? -change
              : 0n
          : 0n;
  const changeDue = change > 0n ? change : 0n;
  const blocked = method === "credit" && customer === null;
  const ready = !empty && !short && !blocked && !leaseLapsed && !storeUnpaid;
  const methodName = method === "transfer" ? (WALLETS.find((w) => w.value === wallet)?.label ?? "") : method === "credit" ? t("khata") : t(METHODS.find((m) => m.value === method)?.label ?? "");
  const customerTag = customer?.phone ? `${t("CUSTOMER")} · ${phoneLabel(customer.phone)}` : t("CUSTOMER");
  const customerShown = customer ? (billName ?? customer.name) : t("Walk-in");

  const customerChip = (
    <button
      type="button"
      onClick={openPicker}
      style={{ display: "flex", alignItems: "center", gap: 10, height: 44, padding: "0 14px 0 6px", border: 0, borderRadius: 12, background: customer ? "#F1EDFF" : "#E6F8F0", textAlign: "start", flex: "none" }}
    >
      <span style={{ width: 32, height: 32, borderRadius: "50%", background: customer ? "#6D4AFF" : "#10B981", color: "#FFFFFF", fontSize: 13, fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center" }}>
        {customer ? customerShown.trim().charAt(0).toUpperCase() : "W"}
      </span>
      <span style={{ display: "flex", flexDirection: "column", lineHeight: 1.2 }}>
        <span style={{ fontSize: 10, fontWeight: 500, letterSpacing: ".6px", color: customer ? "#6D4AFF" : "#0E8A5F" }}>{customerTag}</span>
        <span title={customerShown} style={{ maxWidth: 140, fontSize: 14, fontWeight: 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{customerShown}</span>
      </span>
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" aria-hidden="true">
        <path d="M6 9l6 6 6-6" />
      </svg>
    </button>
  );

  const addCustomerButton = (
    <button
      type="button"
      onClick={openPicker}
      aria-label={t("Add customer")}
      title={t("Add customer")}
      style={{ height: 40, minWidth: 40, padding: "0 9px", display: "flex", alignItems: "center", justifyContent: "center", gap: 6, border: "1px solid #ECEEF4", borderRadius: 11, background: "#FFFFFF", color: "#4A5068", fontSize: 13, fontWeight: 500 }}
    >
      <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <circle cx="9" cy="8" r="4" />
        <path d="M2 21c1-4 4-6 7-6s6 2 7 6M19 8v6M16 11h6" />
      </svg>
    </button>
  );

  const toastColours: Record<Toast["kind"], CSSProperties> = {
    ok: { background: "#E6F8F0", color: "#0E8A5F", borderColor: "#CFEFE0" },
    warn: { background: "#FFF6EA", color: "#B4580C", borderColor: "#FFD9B0" },
    error: { background: "#FFF0F3", color: "#D6334F", borderColor: "#F3A3B3" },
  };

  return (
    // The bill cannot change while it saves: what is on the screen is what is saved (SYN-2).
    <div inert={saving} style={{ flex: 1, minHeight: 0, display: "flex" }}>
      <section style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 14, padding: "16px 18px" }}>
        {slots === undefined && (
          <div style={{ display: "flex", gap: 10, alignItems: "center" }}>
            {customerChip}
            {addCustomerButton}
          </div>
        )}
        <div style={{ display: "flex", gap: 10 }}>
          <label htmlFor="find" style={{ position: "absolute", left: -9999 }}>
            {t("Scan a barcode or search medicines")}
          </label>
          <div style={{ flex: 1, height: 50, display: "flex", alignItems: "center", gap: 12, padding: "0 16px", background: "#FFFFFF", borderRadius: 12, border: "1px solid #E3E6EF", boxSizing: "border-box" }}>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#8A90A6" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
              <path d="M3 7V4h3M21 7V4h-3M3 17v3h3M21 17v3h-3M7 8v8M10 8v8M13 8v8M16 8v8" />
            </svg>
            <input
              id="find"
              ref={searchRef}
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={(e) => onSearchKey(e.key)}
              placeholder={t("Scan barcode or search medicine by name")}
              style={{ flex: 1, border: 0, background: "transparent", fontSize: 16 }}
            />
            <span style={{ fontSize: 12, fontWeight: 500, color: "#6B7187", background: "#F3F4F8", borderRadius: 6, padding: "4px 8px" }}>F2</span>
          </div>
          <button type="button" onClick={() => openNewItem(null)} style={{ height: 50, padding: "0 14px", borderRadius: 12, border: "1px solid #E3E6EF", background: "#FFFFFF", fontSize: 13, fontWeight: 500, color: "#1E2235", whiteSpace: "nowrap" }}>
            {t("Item not in the catalog")}
          </button>
        </div>
        <div style={{ flex: 1, minHeight: 0, overflow: "auto", display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(190px, 1fr))", gridAutoRows: anySalt ? 150 : 132, gap: 12, alignContent: "start" }}>
          {shown.map((p) => {
            const first = p.packs[0];
            const form = formOf(p.form, p.name);
            const inBill = lines.some((l) => l.productId === p.id);
            return (
              <div key={p.id} style={{ position: "relative", display: "flex", minWidth: 0 }}>
              <button
                type="button"
                className="product-card"
                data-name={p.name}
                onClick={() => void chooseProduct(p)}
                style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 6, padding: 14, borderRadius: 14, border: `1.5px solid ${inBill ? "#B9A8FF" : "#ECEEF4"}`, background: inBill ? "#FAF8FF" : "#FFFFFF", textAlign: "start", boxShadow: "0 1px 2px rgba(30,34,53,.04)" }}
              >
                <span style={{ display: "flex", alignItems: "center", gap: 6, padding: "2px 0", color: form.fg, fontSize: 12, fontWeight: 500 }}>
                  <FormIcon form={form} size={16} />
                  {t(form.label)}
                </span>
                <span style={{ flex: "none", minHeight: 36, fontSize: 14, fontWeight: 600, lineHeight: 1.3, color: "#1E2235", overflow: "hidden", display: "-webkit-box", WebkitLineClamp: 2, WebkitBoxOrient: "vertical" }}>{p.name}</span>
                {p.salt !== null && <span style={{ flex: "none", width: "100%", fontSize: 11, color: "#6B7187", whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{p.salt}</span>}
                <div style={{ flex: 1 }} />
                <div style={{ display: "flex", alignItems: "baseline", justifyContent: "space-between", width: "100%" }}>
                  <span style={{ fontSize: 16, fontWeight: 600, color: "#6D4AFF" }}>{rupees(exact(first.pack_price_paisa))}</span>
                  <span style={{ fontSize: 12, color: "#8A90A6" }}>{packLabel(first, t)}</span>
                </div>
              </button>
              {hasSubstitutes(p) && (
                <button
                  type="button"
                  aria-label={t("Substitutes for {name}", { name: p.name })}
                  onClick={() => setSubstitutesFor(p)}
                  style={{ position: "absolute", top: 8, insetInlineEnd: 8, height: 28, padding: "0 8px", border: "1px solid #D9D0FF", borderRadius: 8, background: "#F6F3FF", color: "#5536E0", fontSize: 12, fontWeight: 500 }}
                >
                  {t("Substitutes")}
                </button>
              )}
              </div>
            );
          })}
        </div>
        <div style={{ display: "flex", alignItems: "center", gap: 10, fontSize: 13, color: "#6B7187" }}>
          <span>{t("{shown} of {total} medicines", { shown: shown.length, total: products.length })}</span>
          <div style={{ flex: 1 }} />
          <span style={kbd}>F4</span>
          {t("customer")}
          <span style={kbd}>F9</span>
          {t("lock")}
          <span style={kbd}>F12</span>
          {t("pay")}
        </div>
      </section>

      <aside style={{ position: "relative", width: 430, flex: "none", background: "#FFFFFF", borderLeft: "1px solid #ECEEF4", display: "flex", flexDirection: "column" }}>
        {toast && (
          <div
            role={toast.kind === "error" ? "alert" : "status"}
            style={{ position: "absolute", top: 10, left: 18, right: 18, zIndex: 5, display: "flex", alignItems: "center", gap: 10, padding: "10px 12px", borderRadius: 12, border: "1px solid", fontSize: 13, fontWeight: 500, boxShadow: "0 10px 24px rgba(30,34,53,.12)", ...toastColours[toast.kind] }}
          >
            <span style={{ flex: 1 }}>{toast.text}</span>
            {toast.override && (
              <button type="button" onClick={() => setOverrideOpen(true)} style={{ border: "1px solid currentColor", borderRadius: 8, background: "transparent", color: "inherit", fontSize: 13, fontWeight: 600, padding: "4px 10px" }}>
                {t("Manager override")}
              </button>
            )}
            {toast.kind !== "ok" && (
              <button type="button" aria-label={t("Close message")} onClick={() => setToast(null)} style={{ border: 0, background: "transparent", color: "inherit", fontSize: 16, padding: "0 2px" }}>
                ×
              </button>
            )}
          </div>
        )}
        <div style={{ display: "flex", alignItems: "baseline", gap: 8, padding: tight ? "10px 18px 4px" : "18px 18px 10px" }}>
          <span style={{ fontSize: 16, fontWeight: 600 }}>{t("Current bill")}</span>
          <span style={{ fontSize: 13, color: "#8A90A6" }}>{lineCount === 1 ? t("1 item") : t("{n} items", { n: lineCount })}</span>
          <div style={{ flex: 1 }} />
          <button type="button" onClick={clearBill} style={{ border: 0, background: "transparent", padding: "4px 0", fontSize: 13, fontWeight: 500, color: "#D6334F" }}>
            {t("Clear")}
          </button>
        </div>
        <div style={{ flex: 1, minHeight: 0, overflow: "auto", padding: "4px 18px" }}>
          {priced.map(({ line, product, unit, amount, base }) => {
            if (!product || !unit) return null;
            const form = formOf(product.form, product.name);
            // "= 20 tablets" for packs, "Rs 3.00 each" for single units (CAT-1, Q-147).
            const detail =
              !unit.loose && unit.pack.pack_units > 1
                ? `= ${base ?? 0} ${t(unitWordPlural(product.form))}`
                : t("{amount} each", { amount: rupees(exact(unit.loose ? Math.floor(unit.pack.pack_price_paisa / unit.pack.pack_units) : unit.pack.pack_price_paisa)) });
            return (
              <div key={`${product.id}:${JSON.stringify(line.batch ?? null)}:${line.substitution?.confirmation ?? ""}`} role="group" aria-label={product.name} style={{ borderBottom: "1px solid #F0F1F6" }}>
                <div style={{ display: "flex", alignItems: "center", gap: 10, padding: tight ? "6px 0" : "10px 0" }}>
                  <span style={{ width: 22, height: 22, flex: "none", alignSelf: "flex-start", marginTop: 1, color: form.fg, display: "flex", alignItems: "center", justifyContent: "center" }}>
                    <FormIcon form={form} size={18} />
                  </span>
                  <div style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 5 }}>
                    <div style={{ display: "flex", alignItems: "baseline", gap: 8 }}>
                      <span style={{ flex: 1, minWidth: 0, fontSize: 14, fontWeight: 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{product.name}</span>
                      <span style={{ fontSize: 14, fontWeight: 600 }} data-testid="line-amount" data-paisa={String(amount)}>
                        {rupees(amount)}
                      </span>
                    </div>
                    {needsPrescription(product) && (prescribed.length > 1 || line.prescription) && (
                      <button type="button" onClick={() => setPrescribing({ line })} style={{ alignSelf: "flex-start", border: 0, background: "transparent", padding: 0, fontSize: 11, fontWeight: 500, color: "#6D4AFF" }}>
                        {line.prescription ? t("Prescription: {name}", { name: line.prescription.prescriber_name }) : t("Different prescription")}
                      </button>
                    )}
                    {line.substitution && <span style={{ fontSize: 11, color: "#6B7187" }}>{t("In place of {name}", { name: line.substitution.requestedName })}</span>}
                    {line.batchLabel && <span style={{ fontSize: 11, color: "#6B7187" }}>{line.batchLabel}</span>}
                    <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
                      {product.units.length > 1 && (
                        <div role="group" aria-label={t("Sell by")} style={{ display: "flex", padding: 2, borderRadius: 7, background: "#F1F2F7" }}>
                          {product.units.map((u) => (
                            <button key={u.key} type="button" aria-pressed={u.key === unit.key} onClick={() => updateLine(line, { unitKey: u.key })} style={unitStyle(u.key === unit.key)}>
                              {unitLabel(u, product.form, t)}
                            </button>
                          ))}
                        </div>
                      )}
                      <span style={{ flex: 1, minWidth: 0, fontSize: 11, color: "#8A90A6", whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{detail}</span>
                      <div style={{ display: "flex", alignItems: "center", gap: 2, borderRadius: 8, padding: 2, boxShadow: "0 0 0 1px #ECEEF4" }}>
                        <button type="button" aria-label={t("One less")} onClick={() => step(line, -1)} style={{ width: 24, height: 24, border: 0, borderRadius: 6, background: "#F3F4F8", fontSize: 14 }}>
                          −
                        </button>
                        <input
                          aria-label={t("Quantity")}
                          aria-invalid={base === null ? true : undefined}
                          inputMode="numeric"
                          value={line.quantity}
                          onChange={(e) => updateLine(line, { quantity: typedNumber(e.target.value) })}
                          style={{ width: 34, height: 24, border: 0, padding: 0, textAlign: "center", fontSize: 14, fontWeight: 600, color: base === null ? "#D6334F" : "#1E2235", background: base === null ? "#FFF0F3" : "transparent", borderRadius: 6 }}
                        />
                        <button type="button" aria-label={t("One more")} onClick={() => step(line, 1)} style={{ width: 24, height: 24, border: 0, borderRadius: 6, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14 }}>
                          +
                        </button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            );
          })}
          {items.map((item) => {
            const label = item.name !== "" ? item.name : (item.scanCode ?? "");
            return (
              <div key={`item:${item.id}`} role="group" aria-label={label} style={{ borderBottom: "1px solid #F0F1F6", padding: "10px 0", display: "flex", flexDirection: "column", gap: 5 }}>
                <div style={{ display: "flex", alignItems: "baseline", gap: 8 }}>
                  <span style={{ flex: 1, minWidth: 0, fontSize: 14, fontWeight: 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{label}</span>
                  <span style={{ fontSize: 14, fontWeight: 600 }} data-testid="line-amount" data-paisa={String(item.mrpPaisa * item.quantity)}>
                    {rupees(BigInt(item.mrpPaisa) * BigInt(item.quantity))}
                  </span>
                </div>
                <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
                  <span style={{ fontSize: 11, fontWeight: 600, color: "#B4541A", background: "#FFF1E6", borderRadius: 6, padding: "2px 6px" }}>{t("Not in catalog")}</span>
                  <span style={{ flex: 1, minWidth: 0, fontSize: 11, color: "#8A90A6" }}>
                    {item.quantity} × {rupees(BigInt(item.mrpPaisa))}
                  </span>
                  <button type="button" aria-label={t("Remove")} onClick={() => setItems((current) => current.filter((i) => i !== item))} style={{ border: 0, background: "transparent", fontSize: 12, color: "#D6334F" }}>
                    {t("Remove")}
                  </button>
                </div>
              </div>
            );
          })}
          {empty && (
            <div style={{ padding: "50px 10px", textAlign: "center", display: "flex", flexDirection: "column", alignItems: "center", gap: 6 }}>
              <span style={{ fontSize: 15, fontWeight: 500 }}>{t("No medicines yet")}</span>
              <span style={{ fontSize: 13, color: "#8A90A6" }}>{t("Scan a barcode or tap a medicine on the left.")}</span>
            </div>
          )}
        </div>

        <div style={{ padding: tight ? "8px 18px" : "12px 18px", borderTop: "1px solid #ECEEF4", display: "flex", flexDirection: "column", gap: tight ? 6 : 8 }}>
          <div role="group" aria-label={t("Payment method")} style={{ display: "grid", gridTemplateColumns: "repeat(4, minmax(0, 1fr))", gap: 2, padding: 3, borderRadius: 12, background: "#F1F2F7" }}>
            {METHODS.map((m) => {
              const disabled = firstMethodTaken(m.value);
              return (
                <button key={m.value} type="button" aria-pressed={method === m.value} disabled={disabled} onClick={() => setMethod(m.value)} style={methodStyle(method === m.value, disabled)}>
                  {t(m.label)}
                </button>
              );
            })}
          </div>
          {method === "transfer" && (
            <div role="group" aria-label={t("Transfer by")} style={{ display: "flex", gap: 6 }}>
              {WALLETS.map((w) => (
                <button key={w.value} type="button" aria-pressed={wallet === w.value} disabled={splits.some((s) => s.method === w.value)} onClick={() => setWallet(w.value)} style={walletStyle(wallet === w.value)}>
                  {w.label}
                </button>
              ))}
            </div>
          )}
          <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 1fr) minmax(0, 1fr)", gap: 8 }}>
            {(takesCash || (hasSplits && (method === "cash" || splits.some((s) => s.method === "cash")))) && (
              // Greyed out while split payments are on: Received is not used then (Q-153, Q-154).
              <div style={hasSplits ? { ...box, background: "#F0F1F6", color: "#A3A8BA", opacity: 0.7 } : box} aria-disabled={hasSplits}>
                <label htmlFor="received" style={{ whiteSpace: "nowrap" }}>
                  {t("Received Rs")}
                </label>
                <input
                  {...fields.marks("received")}
                  size={4}
                  id="received"
                  inputMode="numeric"
                  disabled={hasSplits}
                  value={hasSplits ? "0" : received}
                  onChange={(e) => {
                    setReceived(typedNumber(e.target.value));
                    edited("received");
                  }} style={{ ...boxInput, textAlign: "right", paddingRight: 6, color: hasSplits ? "#A3A8BA" : undefined, cursor: hasSplits ? "not-allowed" : undefined }} />
              </div>
            )}
            {(method === "card" || method === "transfer") && (
              <div style={box}>
                <input
                  {...fields.marks("reference")}
                  size={4}
                  aria-label={t("Payment reference")}
                  placeholder={t("Transaction ID")}
                  value={reference}
                  onChange={(e) => {
                    setReference(e.target.value);
                    edited("reference");
                  }}
                  style={boxInput}
                />
              </div>
            )}
            {method === "credit" && <div style={{ ...box, background: "#F8F8FC" }}>{t("On khata")}</div>}
            <div style={box}>
              <label htmlFor="disc">{t("Discount")}</label>
              <input
                {...fields.marks("discount")}
                size={4}
                id="disc"
                inputMode="numeric"
                placeholder="0"
                value={discount}
                onChange={(e) => {
                  setDiscount(typedNumber(e.target.value));
                  edited("discount");
                }} style={{ ...boxInput, textAlign: "right" }} />
              <div style={{ display: "flex", background: "#F1F2F7", borderRadius: 7, padding: 2 }}>
                <button type="button" aria-pressed={!discountInPercent} onClick={() => setDiscountInPercent(false)} style={seg(!discountInPercent)}>
                  Rs
                </button>
                <button type="button" aria-pressed={discountInPercent} onClick={() => setDiscountInPercent(true)} style={seg(discountInPercent)}>
                  %
                </button>
              </div>
            </div>
          </div>
          {fields.message("received")}
          {fields.message("reference")}
          {fields.message("discount")}
          {!promoHidden && (
          <div style={{ ...box, borderColor: promo !== null ? "#9FE0C4" : "#E3E6EF" }}>
            <input
              {...fields.marks("promo")}
              size={4}
              aria-label={t("Promo code")}
              placeholder={t("Promo code")}
              value={promoInput}
              onChange={(e) => {
                setPromoInput(e.target.value);
                fields.clear("promo");
              }}
              onKeyDown={(e) => {
                if (e.key === "Enter") applyPromo();
              }}
              style={{ ...boxInput, textTransform: "uppercase" }}
            />
            <button type="button" onClick={applyPromo} style={{ height: 30, padding: "0 12px", border: 0, borderRadius: 7, background: "#F1EDFF", color: "#5536E0", fontSize: 12, fontWeight: 600 }}>
              {t("Apply")}
            </button>
          </div>
          )}
          {fields.message("promo")}
          {splits.map((s, i) => (
            <div key={s.id} role="group" aria-label={t("Payment {n}", { n: i + 2 })} style={{ display: "flex", flexDirection: "column", gap: 8 }}>
              <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 1fr) minmax(0, 1fr)", gap: 8 }}>
                <div style={box}>
                  <label htmlFor={`method-${s.id}`}>{t("Method")}</label>
                  <select id={`method-${s.id}`} value={s.method} onChange={(e) => updateSplit(s.id, { method: e.target.value as SplitMethod })} style={boxInput}>
                    {SPLIT_METHODS.map((m) => (
                      <option key={m.value} value={m.value} disabled={usedElsewhere(s.id).has(m.value)}>
                        {t(m.label)}
                      </option>
                    ))}
                  </select>
                </div>
                <div style={box}>
                  <label htmlFor={`amount-${s.id}`} style={{ whiteSpace: "nowrap" }}>
                    {t("Amount Rs")}
                  </label>
                  <input
                    {...fields.marks(`amount-${s.id}`)}
                    size={4}
                    id={`amount-${s.id}`}
                    inputMode="numeric"
                    value={s.amount}
                    onChange={(e) => {
                      updateSplit(s.id, { amount: typedNumber(e.target.value) });
                      edited(`amount-${s.id}`);
                    }} style={{ ...boxInput, textAlign: "right" }} />
                  <button
                    type="button"
                    aria-label={t("Remove payment")}
                    title={t("Remove payment")}
                    onClick={() => removeSplit(s.id)}
                    style={{ width: 30, height: 30, flex: "none", border: 0, borderRadius: 7, background: "#FFF0F3", color: "#D6334F", display: "flex", alignItems: "center", justifyContent: "center", padding: 0 }}
                  >
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                      <path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3" />
                    </svg>
                  </button>
                </div>
              </div>
              {s.method !== "cash" && (
                <div style={box}>
                  <input
                    {...fields.marks(`reference-${s.id}`)}
                    size={4}
                    aria-label={t("Payment reference")}
                    placeholder={t("Transaction ID")}
                    value={s.reference}
                    onChange={(e) => {
                      updateSplit(s.id, { reference: e.target.value });
                      edited(`reference-${s.id}`);
                    }}
                    style={boxInput}
                  />
                </div>
              )}
              {fields.message(`amount-${s.id}`)}
              {fields.message(`reference-${s.id}`)}
            </div>
          ))}
          <div style={{ display: "flex", gap: 18 }}>
            <button type="button" onClick={addSplit} disabled={freeMethods.length === 0} style={{ border: 0, background: "transparent", padding: 0, fontSize: 13, fontWeight: 500, color: freeMethods.length === 0 ? "#A3A8BA" : "#6D4AFF" }}>
              {t("Split payment")}
            </button>
            {promoHidden && (
              <button type="button" onClick={() => setPromoOpen(true)} style={{ border: 0, background: "transparent", padding: 0, fontSize: 13, fontWeight: 500, color: "#6D4AFF" }}>
                {t("Promo code")}
              </button>
            )}
          </div>
          {blocked && <span style={{ fontSize: 12, color: "#9A4A0A" }}>{t("Pick a customer at the top to put this bill on their khata.")}</span>}
        </div>

        <div style={{ margin: "0 18px", padding: tight ? "6px 14px" : "10px 14px", borderRadius: 12, background: "#F8F8FC", display: "flex", flexDirection: "column", gap: tight ? 2 : 5, fontSize: 13, color: "#6B7187" }}>
          <div style={{ display: "flex", justifyContent: "space-between" }}>
            <span>{t("Subtotal")}</span>
            <span style={{ color: "#1E2235" }} data-testid="subtotal" data-paisa={String(subtotal + itemsTotal)}>
              {rupees(subtotal + itemsTotal)}
            </span>
          </div>
          {discountShown > 0n && (
            <div style={{ display: "flex", justifyContent: "space-between" }}>
              <span>{discountInPercent ? t("Discount ({n}%)", { n: Math.min(typedDiscount ?? 0, 100) }) : t("Discount")}</span>
              <span style={{ color: "#0E8A5F" }}>− {rupees(discountShown)}</span>
            </div>
          )}
          {promo !== null && (
            <div style={{ display: "flex", justifyContent: "space-between" }}>
              <span>{t("Promo {code}", { code: promo.code })}</span>
              <span style={{ color: "#0E8A5F" }} data-testid="promo-amount" data-paisa={String(promoShown)}>
                − {rupees(promoShown)}
              </span>
            </div>
          )}
          {exchange !== null && (
            <div style={{ display: "flex", alignItems: "center", gap: 8, whiteSpace: "nowrap" }} data-testid="exchange-credit" data-paisa={String(credit)}>
              <span title={exchange.receipt_number} style={{ flex: 1, minWidth: 0, overflow: "hidden", textOverflow: "ellipsis" }}>
                {t("Exchange #{number}", { number: exchange.receipt_number.split("-").pop() ?? exchange.receipt_number })}
              </span>
              <button
                type="button"
                aria-label={t("Remove exchange")}
                onClick={() => onClearExchange?.()}
                style={{ width: 20, height: 20, flex: "none", border: 0, borderRadius: 6, background: "#F1EDFF", color: "#5536E0", fontSize: 13, lineHeight: 1, padding: 0 }}
              >
                ×
              </button>
              <span style={{ flex: "none", color: "#0E8A5F" }}>− {rupees(credit)}</span>
            </div>
          )}
          {!empty && rounding > 0n && (
            <div style={{ display: "flex", justifyContent: "space-between" }}>
              <span>{t("Cash rounding")}</span>
              <span style={{ color: "#0E8A5F" }} data-testid="cash-rounding" data-paisa={String(-rounding)}>
                − {rupees(rounding)}
              </span>
            </div>
          )}
          {/* Still to pay and Change always show (Q-154). */}
          <div style={{ display: "flex", justifyContent: "space-between" }}>
            <span>{t("Still to pay")}</span>
            <span style={{ fontWeight: 600, color: stillToPay > 0n ? "#D6334F" : "#1E2235" }} data-testid="still-to-pay" data-paisa={String(stillToPay)}>
              {rupees(stillToPay)}
            </span>
          </div>
          <div style={{ display: "flex", justifyContent: "space-between" }}>
            <span>{t("Change")}</span>
            <span style={{ fontWeight: 600, color: "#0E8A5F" }} data-testid="change" data-paisa={String(changeDue)}>
              {rupees(changeDue)}
            </span>
          </div>
          {method === "credit" && customer !== null ? (

            <div style={{ display: "flex", justifyContent: "space-between" }}>
              <span>{t("Khata after this bill")}</span>
              <span style={{ fontWeight: 600, color: "#0E8A5F" }}>
                {t("{amount} of {limit}", { amount: rupees(exact(customer.balance_paisa) + (firstAmount > 0n ? firstAmount : 0n)), limit: rupees(exact(customer.limit_paisa)) })}
              </span>
            </div>
          ) : method === "card" || method === "transfer" ? (
            <div style={{ display: "flex", justifyContent: "space-between" }}>
              <span>{t("Paid by {method}", { method: methodName })}</span>
              <span style={{ fontWeight: 600, color: "#0E8A5F" }}>{rupees(firstAmount > 0n ? firstAmount : 0n)}</span>
            </div>
          ) : null}
        </div>
        {(tapNeeded || prescribed.length > 0 || dispenserOnBill) && (
          // What the medicines on the bill need before it can be saved (RX-1, PRM-3).
          <div style={{ margin: "10px 18px 0", display: "flex", flexDirection: "column", gap: 6, fontSize: 13 }}>
            {onBillPrescription.length > 0 && (
              <button
                {...fields.marks("prescription")}
                type="button"
                onClick={() => setPrescribing({ line: null })}
                style={{ height: 38, padding: "0 12px", display: "flex", alignItems: "center", gap: 8, border: "1px solid #D9D0FF", borderRadius: 10, background: "#F6F3FF", color: "#5536E0", fontSize: 13, fontWeight: 600, textAlign: "start" }}
              >
                {prescription === null ? t("Add prescription") : t("Prescription: {name}", { name: prescription.prescriber_name })}
              </button>
            )}
            {fields.message("prescription")}
            {dispenserOnBill && (
              <div style={{ display: "flex", alignItems: "center", gap: 8, color: "#4A5068" }}>
                <span style={{ flex: 1 }}>{dispenser === null ? t("Dispensed by you") : t("Dispensed by {name}", { name: dispenser.name })}</span>
                {api.cashiers && api.confirmDispenser && (
                  <button type="button" aria-label={t("Change who dispensed")} onClick={() => setDispenserOpen(true)} style={{ border: 0, background: "transparent", padding: 0, fontSize: 13, fontWeight: 500, color: "#6D4AFF" }}>
                    {t("Someone else")}
                  </button>
                )}
              </div>
            )}
            {tapNeeded && (
              <label style={{ display: "flex", alignItems: "center", gap: 10, minHeight: 32, fontWeight: 500, color: "#1E2235" }}>
                <input
                  {...fields.marks("checked")}
                  type="checkbox"
                  checked={checked}
                  onChange={(e) => {
                    setChecked(e.target.checked);
                    edited("checked");
                  }}
                  style={{ width: 20, height: 20 }}
                />
                {t("Medicines checked")}
              </label>
            )}
            {fields.message("checked")}
          </div>
        )}
        <div style={{ padding: tight ? "8px 18px 10px" : "12px 18px 16px" }}>
          <button
            type="button"
            onClick={() => void complete()}
            disabled={saving || empty || leaseLapsed || storeUnpaid}
            style={{ width: "100%", height: tight ? 46 : 54, padding: "0 20px", display: "flex", alignItems: "center", justifyContent: "space-between", borderRadius: 14, border: 0, background: ready && !saving ? "#6D4AFF" : "#C2B6F5", color: "#FFFFFF", fontSize: 17, fontWeight: 600, boxShadow: ready && !saving ? "0 8px 18px rgba(109,74,255,.35)" : "none" }}
          >
            <span>{saving ? t("Saving…") : !empty && total < 0n ? t("Give back") : t("Pay")}</span>
            <span data-testid="sale-total" data-paisa={String(total)}>
              {!empty ? rupees(total < 0n ? -total : total) : ""}
            </span>
          </button>
        </div>
      </aside>

      {slots !== undefined && (
        <>
          <InSlot slots={slots} slot="customer">
            {customerChip}
          </InSlot>
          <InSlot slots={slots} slot="addCustomer">
            {addCustomerButton}
          </InSlot>
        </>
      )}

      {pickFor !== null && (
        <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(closePick)}>
          <div role="dialog" aria-label={t("Choose the batch")} style={modalCard}>
            <div style={{ display: "flex", flexDirection: "column", gap: 3 }}>
              <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Choose the batch")}</span>
              <span style={{ fontSize: 13, color: "#6B7187" }}>{isControlled(pickFor.product)
                  ? t("{name} is a controlled medicine. Pick the batch printed on the pack.", { name: pickFor.product.name })
                  : t("{name} has stock that has expired, expires soon or is recalled. Pick the batch printed on the pack.", { name: pickFor.product.name })}</span>
              {toPull(pickFor.product) !== "" && (
                <span role="alert" style={{ fontSize: 13, fontWeight: 600, color: "#D6334F" }}>
                  {t("Recalled: batch {numbers}. Check the pack; do not sell it.", { numbers: toPull(pickFor.product) })}
                </span>
              )}
            </div>
            <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
              {pickFor.batches.map((b) => (
                <button
                  key={b.batch_id}
                  type="button"
                  disabled={b.expired || b.recalled}
                  onClick={() => pickBatch(b)}
                  style={{ display: "flex", alignItems: "center", gap: 10, padding: "10px 12px", borderRadius: 10, border: "1px solid #ECEEF4", background: b.expired || b.recalled ? "#F6F7FA" : "#FFFFFF", color: b.expired || b.recalled ? "#8A90A6" : "#1E2235", textAlign: "left", fontSize: 14 }}
                >
                  <span style={{ flex: 1, fontWeight: 600 }}>{b.number}</span>
                  <span>{t("Exp {month}", { month: expiryMonth(b.expiry) })}</span>
                  <span>{rupees(exact(b.printed_mrp_paisa))}</span>
                  {b.recalled && <span style={{ color: "#D6334F", fontWeight: 600 }}>{t("Recalled: do not sell")}</span>}
                  {b.expired && !b.recalled && <span style={{ color: "#D6334F", fontWeight: 600 }}>{t("Expired: do not sell")}</span>}
                  {b.expiring && !b.recalled && <span style={{ color: "#B26A00", fontWeight: 600 }}>{t("Expires soon")}</span>}
                </button>
              ))}
            </div>
            {isControlled(pickFor.product) && (
              <TypedBatch
                today={today}
                isRecalled={(number) => recallsOf(pickFor.product).some((r) => r.number.trim().toUpperCase() === number.toUpperCase())}
                onUse={useTypedBatch}
              />
            )}
            <div style={{ display: "flex", gap: 8, justifyContent: "flex-end" }}>
              <button type="button" onClick={closePick} style={{ border: 0, background: "transparent", padding: "8px 12px", fontSize: 14, color: "#6B7187" }}>
                {t("Cancel")}
              </button>
              {!isControlled(pickFor.product) && (
                <button type="button" onClick={() => pickBatch(null)} style={{ border: "1px solid #ECEEF4", borderRadius: 10, background: "#FFFFFF", padding: "8px 12px", fontSize: 14, fontWeight: 500 }}>
                  {t("Not in this list")}
                </button>
              )}
            </div>
          </div>
        </div>
      )}

      {newItem !== null && (
        // An item not in the catalog (CAT-3, Q-214): sold at the MRP entered, linked later by the back office.
        <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(closeNewItem)}>
          <div role="dialog" aria-label={t("New item")} style={modalCard}>
            <div style={{ display: "flex", flexDirection: "column", gap: 3 }}>
              <span style={{ fontSize: 18, fontWeight: 600 }}>{t("New item")}</span>
              <span style={{ fontSize: 13, color: "#6B7187" }}>{t("This item is not in the catalog. It is sold at the MRP you enter, with no discount, and cannot be returned on this bill.")}</span>
            </div>
            {newItem.scanCode !== null && (
              <div style={{ display: "flex", gap: 8, fontSize: 14 }}>
                <span style={{ color: "#6B7187" }}>{t("Barcode")}</span>
                <span style={{ fontWeight: 600 }}>{newItem.scanCode}</span>
              </div>
            )}
            <label style={{ display: "flex", flexDirection: "column", gap: 4, fontSize: 13, color: "#6B7187" }}>
              {newItem.scanCode === null ? t("Name") : t("Name (optional)")}
              <input value={newItem.name} maxLength={120} onChange={(e) => setNewItem({ ...newItem, name: e.target.value, error: null })} style={{ ...box, color: "#1E2235", fontSize: 14 }} />
            </label>
            <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 1fr) minmax(0, 1fr)", gap: 8 }}>
              <label style={{ display: "flex", flexDirection: "column", gap: 4, fontSize: 13, color: "#6B7187" }}>
                {t("MRP per piece (Rs)")}
                <input inputMode="decimal" value={newItem.mrp} onChange={(e) => setNewItem({ ...newItem, mrp: e.target.value.replace(/[^0-9.]/g, ""), error: null })} style={{ ...box, color: "#1E2235", fontSize: 14 }} />
              </label>
              <label style={{ display: "flex", flexDirection: "column", gap: 4, fontSize: 13, color: "#6B7187" }}>
                {t("Quantity")}
                <input inputMode="numeric" value={newItem.quantity} onChange={(e) => setNewItem({ ...newItem, quantity: typedNumber(e.target.value), error: null })} style={{ ...box, color: "#1E2235", fontSize: 14 }} />
              </label>
            </div>
            {newItem.error !== null && (
              <span role="alert" style={{ fontSize: 13, color: "#D6334F" }}>
                {newItem.error}
              </span>
            )}
            <div style={{ display: "flex", gap: 8, justifyContent: "flex-end" }}>
              <button type="button" onClick={closeNewItem} style={{ border: 0, background: "transparent", padding: "8px 12px", fontSize: 14, color: "#6B7187" }}>
                {t("Cancel")}
              </button>
              <button type="button" onClick={addNewItem} style={{ border: 0, borderRadius: 10, background: "#6D4AFF", color: "#FFFFFF", padding: "8px 14px", fontSize: 14, fontWeight: 600 }}>
                {t("Add to bill")}
              </button>
            </div>
          </div>
        </div>
      )}

      {pickerOpen && (
        <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(closePicker)}>
          <div role="dialog" aria-label={t("Customer")} style={modalCard}>
            <div style={{ display: "flex", alignItems: "flex-start", gap: 12 }}>
              <div style={{ flex: 1, display: "flex", flexDirection: "column", gap: 3 }}>
                <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Customer")}</span>
                <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Search by phone number. One phone is one khata account.")}</span>
              </div>
              <button type="button" onClick={closePicker} aria-label={t("Close")} style={closeX}>
                ×
              </button>
            </div>
            <input
              aria-label={t("Phone number or name")}
              aria-invalid={badPhone ? true : undefined}
              aria-describedby={badPhone ? "picker-bad-phone" : undefined}
              inputMode="tel"
              autoFocus
              placeholder={t("Phone number, e.g. 0300 1234567")}
              value={customerQuery}
              onChange={(e) => {
                setCustomerQuery(e.target.value);
                setPicked(null);
              }}
              style={textField}
            />
            {shownResults.length > 0 && (
              <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                {shownResults.map((c) => {
                  const on = picked === c;
                  return (
                    <button
                      key={c.customer.kind === "existing" ? `e${c.customer.customer_id}` : `n${c.customer.client_uuid}`}
                      type="button"
                      aria-pressed={on}
                      onClick={() => pick(c)}
                      style={{ display: "flex", alignItems: "center", gap: 12, padding: "10px 12px", borderRadius: 12, border: `1.5px solid ${on ? "#6D4AFF" : "#ECEEF4"}`, background: on ? "#F6F3FF" : "#FFFFFF", textAlign: "start" }}
                    >
                      <span style={{ width: 36, height: 36, flex: "none", borderRadius: "50%", background: "#6D4AFF", color: "#FFFFFF", fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center" }}>{c.name.trim().charAt(0).toUpperCase()}</span>
                      <span style={{ flex: 1, display: "flex", flexDirection: "column" }}>
                        <span style={{ fontSize: 14, fontWeight: 600 }}>{c.name}</span>
                        <span style={{ fontSize: 12, color: "#6B7187" }}>
                          {c.phone ? phoneLabel(c.phone) : t("no phone")} · {t("khata {amount}", { amount: rupees(exact(c.balance_paisa)) })} ·{" "}
                          {t("{amount} left", { amount: rupees(exact(c.credit_remaining_paisa)) })}
                        </span>
                      </span>
                    </button>
                  );
                })}
              </div>
            )}
            {picked !== null && (
              <>
                <label htmlFor="billname" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
                  {t("Name on this bill")}
                </label>
                <input id="billname" value={billNameInput} maxLength={MAX_BILL_NAME} onChange={(e) => setBillNameInput(e.target.value)} style={{ ...textField, marginTop: -8 }} />
                <span style={{ fontSize: 12, color: "#8A90A6", marginTop: -6 }}>
                  {t("Change it when a family member buys on this account. The bill still goes on {name}'s khata.", { name: picked.name })}
                </span>
              </>
            )}
            {badPhone && (
              <div id="picker-bad-phone" role="alert" style={{ padding: "10px 12px", borderRadius: 10, background: "#FFF0F3", fontSize: 13, color: "#D6334F" }}>
                {t("Enter a mobile number of 11 digits starting with 03, e.g. 0300 1234567.")}
              </div>
            )}
            {creating && (
              <>
                <div style={{ padding: "10px 12px", borderRadius: 10, background: "#F8F8FC", fontSize: 13, color: "#4A5068" }}>{t("No customer with this phone. Add them as new:")}</div>
                <input
                  {...fields.marks("newName")}
                  aria-label={t("New customer's name")}
                  placeholder={t("Customer's full name")}
                  value={newName}
                  onChange={(e) => {
                    setNewName(e.target.value);
                    if (fields.fault === "newName") {
                      fields.clear("newName");
                      setPickerError(null);
                    }
                  }}
                  style={textField}
                />
                {fields.message("newName")}
                <span style={{ fontSize: 12, color: "#8A90A6", marginTop: -6 }}>{t("A new customer starts with no udhaar limit until a manager sets one.")}</span>
              </>
            )}
            {pickerError && (
              <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
                {pickerError}
              </p>
            )}
            <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
              <button
                type="button"
                onClick={() => {
                  setCustomer(null);
                  setBillName(null);
                  closePicker();
                }}
                style={{ border: 0, background: "transparent", padding: 0, fontSize: 14, color: "#6D4AFF" }}
              >
                {t("Walk-in customer")}
              </button>
              <div style={{ flex: 1 }} />
              <button type="button" onClick={closePicker} style={{ height: 46, padding: "0 18px", border: "1px solid #E3E6EF", borderRadius: 12, background: "#FFFFFF", fontSize: 15, fontWeight: 500 }}>
                {t("Cancel")}
              </button>
              <button
                type="button"
                onClick={() => void useCustomer()}
                disabled={!creating && picked === null}
                style={{ height: 46, padding: "0 22px", border: 0, borderRadius: 12, background: !creating && picked === null ? "#C2B6F5" : "#6D4AFF", color: "#FFFFFF", fontSize: 15, fontWeight: 600 }}
              >
                {creating ? t("Save and use") : t("Use customer")}
              </button>
            </div>
          </div>
        </div>
      )}
      {prescribing !== null && (
        <PrescriptionDialog
          medicines={dialogProducts.map((p) => p.name)}
          needs={needsOf(dialogProducts)}
          initial={(prescribing.line === null ? prescription : prescribing.line.prescription) ?? NO_PRESCRIPTION}
          searchPrescribers={api.searchPrescribers}
          onSave={(p) => {
            if (prescribing.line === null) setPrescription(p);
            else updateLine(prescribing.line, { prescription: p });
            setPrescribing(null);
            edited("prescription");
          }}
          onRemove={
            prescribing.line?.prescription
              ? () => {
                  if (prescribing.line) updateLine(prescribing.line, { prescription: undefined });
                  setPrescribing(null);
                }
              : undefined
          }
          onClose={() => setPrescribing(null)}
        />
      )}
      {substitutesFor !== null && api.substitutes && api.confirmSubstitute && api.cashiers && (
        <SubstitutesDialog
          requested={{ id: substitutesFor.id, name: substitutesFor.name, salt: substitutesFor.salt }}
          signedInUserId={signedInUserId}
          priceOf={(id) => {
            const pack = products.find((p) => p.id === id)?.packs[0];
            return pack ? `${rupees(exact(pack.pack_price_paisa))} · ${packLabel(pack, t)}` : "";
          }}
          substitutes={api.substitutes}
          cashiers={api.cashiers}
          confirmSubstitute={api.confirmSubstitute}
          onConfirmed={(productId, confirmation) => {
            const chosen = products.find((p) => p.id === productId);
            const requestedName = substitutesFor.name;
            setSubstitutesFor(null);
            setQuery("");
            if (chosen) void chooseProduct(chosen, { confirmation, requestedName });
          }}
          onClose={() => setSubstitutesFor(null)}
        />
      )}
      {dispenserOpen && api.cashiers && api.confirmDispenser && (
        <DispenserDialog
          cashiers={api.cashiers}
          confirmDispenser={api.confirmDispenser}
          onConfirmed={(user) => {
            setDispenser(user);
            setDispenserOpen(false);
          }}
          onClose={() => setDispenserOpen(false)}
        />
      )}
      {overrideOpen && api.cashiers && api.requestApproval && (
        <ApprovalDialog
          action="stock_override"
          cashiers={api.cashiers}
          requestApproval={api.requestApproval}
          onApproved={(approvalId) => {
            setOverrideOpen(false);
            void complete(approvalId);
          }}
          onClose={() => setOverrideOpen(false)}
        />
      )}
    </div>
  );
}
