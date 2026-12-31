// The shell's window in the approved POS design (docs/design/pos; Q-126, Q-142, Q-143, Q-144):
// the left menu with its hide button, the top bar as Main.dc.html (Register, the shift and branch
// chips, the customer chip, sync status, today's sales, language, POS settings and the avatar
// menu) or, on Bills and Shift, as their design files (title and subtitle, sync chip, avatar),
// and the sale, bills and shift screens filling the window. Registration, the lock screen, the
// journal and lease banners and the journal folder setting come from slices 4 to 7. The commands
// are in src-tauri/src/app.rs. Rx, Stock and Recalls stay out of the menu until their slices
// (Q-126). Slice 12 (RET-1 to RET-3, PRM-2; Q-162): the Returns screen, an exchange carried to
// the sale screen as a credit, and cancelling or voiding a bill from the Bills screen.
//
// Sync runs by itself (Q-143): right after each saved sale, pay-out and shift close, and every
// 60 seconds; a failed attempt is silent (the sync popover shows the last error) and is tried
// again next time. The Bills screen reads its list again after every sync.
//
// Slice 10 (LOC-1, PRM-1; Q-130, Q-131, Q-149): the language button switches the counter between
// English and Urdu (kept by the shell; right to left in Urdu, on the document and the app's root),
// and "My profile" in the avatar menu changes the signed-in user's own name and photo.
import { invoke } from "@tauri-apps/api/core";
import { open as chooseDirectory } from "@tauri-apps/plugin-dialog";
import { type CSSProperties, type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { ApprovalAction, ApprovalUser } from "./ApprovalDialog";
import { type Bill, type BillDetail, type BillsApi, BillsScreen, type Reversal } from "./BillsScreen";
import { type CustomerRow, type CustomersApi, CustomersScreen, type KhataPaymentDone, type KhataPaymentDraft } from "./CustomersScreen";
import { message, plainError, registerError } from "./errors";
import { backdropClose, useEscape, usePopoverDismiss } from "./dismiss";
import { ROLE_LABELS, clockLabel, dateLabel, initialsOf, instantDateLabel, localYmd, shortRupees } from "./format";
import { type Language, LanguageContext, translate } from "./i18n";
import { typedNumber } from "./numbers";
import { type CashierItem, type LockApi, LockScreen, displayName } from "./LockScreen";
import { photoSrc } from "./photo";
import { ProfileDialog } from "./ProfileDialog";
import {
  type CatalogPack,
  type PickBatch,
  type Completed,
  type CustomerSummary,
  type PromoCode,
  type SaleApi,
  type SaleDraft,
  type SaleSlots,
  DEFAULT_MEDICINES_ON_SCREEN,
  SaleScreen,
} from "./SaleScreen";
import type { Prescriber } from "./prescription";
import type { Substitute } from "./substitutes";
import { type CompletedRefund, type ExchangeCredit, type FoundBill, type NoBillReturn, type ReturnLine, type ReturnsApi, ReturnsScreen } from "./ReturnsScreen";
import {
  type ClockCheck,
  type CloseDraft,
  type PayoutDraft,
  type Shift,
  type ShiftApi,
  type ShiftClosing,
  ShiftPanel,
  type ShiftSummary,
} from "./ShiftPanel";
import { OldShiftBanner, type ShellStatus, StatusBanners } from "./StatusBanners";
import { type TodaySales, TodaySalesModal } from "./TodaySalesModal";

type Identity = { device_id: number; branch_code: string; device_code: string; install_epoch: number };

type View = "sale" | "bills" | "returns" | "customers" | "shift";

const utcOffsetMinutes = () => -new Date().getTimezoneOffset();

/** An approval given online (PRM-2, Q-162). */
const requestApproval = (action: ApprovalAction, approverUserId: number, pin: string) => invoke<string>("request_approval", { action, approverUserId, pin });
const counterUsers = () => invoke<ApprovalUser[]>("cashiers");

const api: SaleApi = {
  catalog: () => invoke<CatalogPack[]>("catalog"),
  // The product's batches for the counter's pick (SAF-1, Q-204).
  batchesForPick: (productId: number) => invoke<PickBatch[]>("batches_for_pick", { productId }),
  searchPrescribers: (query: string) => invoke<Prescriber[]>("search_prescribers", { query }),
  confirmDispenser: (userId: number, pin: string) => invoke<void>("confirm_dispenser", { userId, pin }),
  // Another brand of the same verified medicine, confirmed by a QP (SAF-3, Q-249 to Q-251).
  substitutes: (productId: number) => invoke<Substitute[]>("substitutes", { productId }),
  confirmSubstitute: (requestedProductId: number, productId: number, userId: number, pin: string | null) =>
    invoke<string>("confirm_substitute", { requestedProductId, productId, userId, pin }),
  completeSale: (sale: SaleDraft) => invoke<Completed>("complete_sale", { sale, utcOffsetMinutes: utcOffsetMinutes() }),
  searchCustomers: (query: string) => invoke<CustomerSummary[]>("search_customers", { query }),
  createCustomer: (name: string, phone: string) => invoke<CustomerSummary>("create_customer", { name, phone }),
  promoCodes: () => invoke<PromoCode[] | null>("promo_codes").then((list) => list ?? []),
  // A manager's override for a sale beyond counted stock (STK-5, Q-194).
  cashiers: counterUsers,
  requestApproval,
};

const billsApi: BillsApi = {
  bills: () => invoke<Bill[]>("bills"),
  detail: (docId: string) => invoke<BillDetail>("bill_detail", { docId }),
  reprint: (docId: string) => invoke<void>("reprint", { docId }),
  cancel: (receiptNumber: string, reason: string) =>
    invoke<Reversal>("reverse_sale", { reversal: { receipt_number: receiptNumber, reason }, utcOffsetMinutes: utcOffsetMinutes() }),
  voidBill: (receiptNumber: string, reason: string, approvalId: string) =>
    invoke<Reversal>("reverse_sale", { reversal: { receipt_number: receiptNumber, reason, approval_id: approvalId }, utcOffsetMinutes: utcOffsetMinutes() }),
  cashiers: counterUsers,
  requestApproval,
};

const returnsApi: ReturnsApi = {
  findBill: (receiptNumber: string) => invoke<FoundBill | null>("find_bill", { receiptNumber }),
  offlineRefundLeft: () => invoke<number | null>("offline_refund_left"),
  returnWindowDays: () => invoke<number>("return_window_days"),
  recordReturn: (refund: { receipt_number: string; lines: ReturnLine[] }) =>
    invoke<CompletedRefund>("record_return", { refund, utcOffsetMinutes: utcOffsetMinutes() }),
  recordReturnWithoutBill: (refund: NoBillReturn) =>
    invoke<CompletedRefund>("record_return_without_bill", { refund, utcOffsetMinutes: utcOffsetMinutes() }),
  catalog: () => invoke<CatalogPack[]>("catalog"),
  cashiers: counterUsers,
  requestApproval,
};

const customersApi: CustomersApi = {
  customers: () => invoke<CustomerRow[]>("customer_rows"),
  recordKhataPayment: (payment: KhataPaymentDraft) =>
    invoke<KhataPaymentDone>("record_khata_payment", { payment, utcOffsetMinutes: utcOffsetMinutes() }),
};

const shiftApi: ShiftApi = {
  currentShift: () => invoke<Shift | null>("current_shift"),
  checkClock: () => invoke<ClockCheck>("check_clock", { utcOffsetMinutes: utcOffsetMinutes() }),
  openShift: (openingFloatPaisa: number, confirmedDate?: string) =>
    confirmedDate === undefined
      ? invoke<Shift>("open_shift", { openingFloatPaisa, utcOffsetMinutes: utcOffsetMinutes() })
      : invoke<Shift>("open_shift_confirmed", {
          openingFloatPaisa,
          confirmedDate,
          utcOffsetMinutes: utcOffsetMinutes(),
        }),
  recordPayout: (payout: PayoutDraft) => invoke("record_payout", { payout, utcOffsetMinutes: utcOffsetMinutes() }),
  closeShift: (close: CloseDraft) => invoke<ShiftClosing>("close_shift", { close, utcOffsetMinutes: utcOffsetMinutes() }),
  summary: () => invoke<ShiftSummary | null>("shift_summary"),
  todaySales: () => invoke<TodaySales>("today_sales", { utcOffsetMinutes: utcOffsetMinutes() }),
};

const lockApi: LockApi = {
  cashiers: () => invoke<CashierItem[]>("cashiers"),
  unlock: (userId: number, pin: string) => invoke<void>("unlock", { userId, pin }),
};

/** How often the shell is ticked: the lease checkpoint and the inactivity lock (Q-078, Q-079). */
const TICK_MS = 30_000;

/** How often the counter syncs by itself (Q-143). */
const SYNC_MS = 60_000;

/** Input is reported to the shell at most this often. */
const TOUCH_MS = 5_000;

/** The keyboard shortcuts (Main.dc.html; Q-143); the descriptions are i18n keys. */
const SHORTCUTS: [string, string][] = [
  ["F2", "Search medicines"],
  ["F4", "Customer"],
  ["F9", "Lock the counter"],
  ["F12", "Pay"],
  ["Shift + ?", "Show all shortcuts"],
  ["Esc", "Close a dialog or popover"],
];

// Styles from the design files, kept as they write them.
const iconButton: CSSProperties = {
  height: 40,
  minWidth: 40,
  padding: "0 9px",
  display: "flex",
  alignItems: "center",
  justifyContent: "center",
  gap: 6,
  border: "1px solid #ECEEF4",
  borderRadius: 11,
  background: "#FFFFFF",
  color: "#4A5068",
  fontSize: 13,
  fontWeight: 500,
};
const railItem: CSSProperties = {
  width: 64,
  height: 54,
  border: 0,
  borderRadius: 13,
  display: "flex",
  flexDirection: "column",
  alignItems: "center",
  justifyContent: "center",
  gap: 3,
  fontSize: 11,
  fontWeight: 500,
  background: "transparent",
  color: "#6B7187",
  padding: 0,
};
const sectionHead: CSSProperties = {
  display: "flex",
  alignItems: "center",
  gap: 8,
  marginTop: 6,
  fontSize: 12,
  fontWeight: 600,
  letterSpacing: ".8px",
  color: "#4B3A99",
};
const settingCard: CSSProperties = {
  display: "flex",
  alignItems: "center",
  gap: 14,
  padding: "14px 16px",
  border: "1px solid #ECEEF4",
  borderRadius: 14,
  background: "#FFFFFF",
  textAlign: "left",
};
const outlineButton: CSSProperties = {
  height: 42,
  padding: "0 16px",
  border: "1px solid #E3E6EF",
  borderRadius: 10,
  background: "#FFFFFF",
  fontSize: 14,
  fontWeight: 500,
};

function Svg({ size, width, children }: { size: number; width?: number; children: ReactNode }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={width ?? 2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      {children}
    </svg>
  );
}

function SectionIcon({ path }: { path: string }) {
  return (
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#6D4AFF" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d={path} />
    </svg>
  );
}

/** The design's avatar: the user's photo, else their initials (PRM-1, Q-131). */
function Avatar({ initials, photo, size = 38 }: { initials: string; photo?: string | null; size?: number }) {
  return (
    <span style={{ width: size, height: size, flex: "none", borderRadius: "50%", background: "linear-gradient(135deg, #8B6CFF, #5B3FE0)", color: "#FFFFFF", fontWeight: 600, fontSize: 13, display: "flex", alignItems: "center", justifyContent: "center", overflow: "hidden" }}>
      {photo ? <img src={photoSrc(photo)} alt="" style={{ width: "100%", height: "100%", objectFit: "cover" }} /> : initials}
    </span>
  );
}

/** The language menu's choices (Main.dc.html). */
const LANGUAGES: { value: Language; label: string }[] = [
  { value: "en", label: "English" },
  { value: "ur", label: "اردو (Urdu)" },
];

/** Focus is in a field the cashier types into, where "?" is just a character. */
function typingIn(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) return false;
  return target.isContentEditable || ["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName);
}

export function App() {
  const [identity, setIdentity] = useState<Identity | null>(null);
  const [code, setCode] = useState("");
  const [regStatus, setRegStatus] = useState<string | null>(null);
  const [registering, setRegistering] = useState(false);
  const [shellStatus, setShellStatus] = useState<ShellStatus | null>(null);
  // The shell opens locked (Q-085).
  const [locked, setLocked] = useState(true);
  // Only an owner or manager who unlocked the POS may change its settings (Q-088).
  const [mayChangeSettings, setMayChangeSettings] = useState(false);
  // How many medicines the sale screen shows before a search: a setting of this counter (Q-136).
  const [medicinesOnScreen, setMedicinesOnScreen] = useState(DEFAULT_MEDICINES_ON_SCREEN);
  const [medicinesDraft, setMedicinesDraft] = useState(String(DEFAULT_MEDICINES_ON_SCREEN));
  const [view, setView] = useState<View>("sale");
  // The Bills screen showing one customer's bills, from the Customers screen.
  const [billsCustomer, setBillsCustomer] = useState<{ customer_id: number; name: string } | null>(null);
  // The bill opened on the Returns screen from the Bills screen, and an exchange's credit on the
  // sale screen (RET-1, Q-162).
  const [returnReceipt, setReturnReceipt] = useState<string | null>(null);
  const [exchange, setExchange] = useState<ExchangeCredit | null>(null);
  const [railOpen, setRailOpen] = useState(true);
  const [accountOpen, setAccountOpen] = useState(false);
  const [syncOpen, setSyncOpen] = useState(false);
  const [todayOpen, setTodayOpen] = useState(false);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [shortcutsOpen, setShortcutsOpen] = useState(false);
  const [settingsNote, setSettingsNote] = useState<string | null>(null);
  // Whoever unlocked the counter: role is the key (cashier, manager, ...), photo base64url.
  const [user, setUser] = useState<{ id: number; name: string; role: string; photo: string | null } | null>(null);
  // The counter's language, kept by the shell (LOC-1, Q-130).
  const [language, setLanguage] = useState<Language>("en");
  const [languageOpen, setLanguageOpen] = useState(false);
  const [profileOpen, setProfileOpen] = useState(false);
  const languageAnchor = useRef<HTMLDivElement>(null);
  const closeLanguage = useCallback(() => setLanguageOpen(false), []);
  const closeProfile = useCallback(() => setProfileOpen(false), []);
  usePopoverDismiss(languageOpen, languageAnchor, closeLanguage);
  const t = useCallback((key: string, vars?: Record<string, string | number>) => translate(language, key, vars), [language]);
  const [shift, setShift] = useState<Shift | null>(null);
  const [todayTotal, setTodayTotal] = useState<number | null>(null);
  // The last shift's business date when none is open, from today_sales (Q-145).
  const [lastBusinessDate, setLastBusinessDate] = useState<string | null>(null);
  // The last sync attempt's error, shown only in the sync popover (Q-143).
  const [syncError, setSyncError] = useState<string | null>(null);
  // Counts finished syncs: screens that list documents read them again (Q-143).
  const [syncCount, setSyncCount] = useState(0);
  const [slots, setSlots] = useState<SaleSlots>({ customer: null, addCustomer: null });
  const lastTouch = useRef(0);
  const syncing = useRef(false);
  const syncAnchor = useRef<HTMLDivElement>(null);
  const accountAnchor = useRef<HTMLDivElement>(null);
  const closeSync = useCallback(() => setSyncOpen(false), []);
  const closeAccount = useCallback(() => setAccountOpen(false), []);
  const closeSettings = useCallback(() => {
    setSettingsOpen(false);
    setSettingsNote(null);
  }, []);
  const closeShortcuts = useCallback(() => setShortcutsOpen(false), []);
  usePopoverDismiss(syncOpen, syncAnchor, closeSync);
  usePopoverDismiss(accountOpen, accountAnchor, closeAccount);
  useEscape(settingsOpen, closeSettings);
  useEscape(shortcutsOpen, closeShortcuts);

  const customerSlot = useCallback((el: HTMLDivElement | null) => setSlots((s) => (s.customer === el ? s : { ...s, customer: el })), []);
  const addCustomerSlot = useCallback((el: HTMLDivElement | null) => setSlots((s) => (s.addCustomer === el ? s : { ...s, addCustomer: el })), []);

  useEffect(() => {
    invoke<Identity | null>("identity").then(setIdentity, (e) => setRegStatus(message(e)));
    // The counter's language survives a restart: the shell keeps it (LOC-1).
    invoke<string | null>("language").then(
      (l) => setLanguage(l === "ur" ? "ur" : "en"),
      () => undefined,
    );
  }, []);

  // Urdu runs right to left, on the whole document (Q-130).
  useEffect(() => {
    const root = document.documentElement;
    root.setAttribute("lang", language);
    root.setAttribute("dir", language === "ur" ? "rtl" : "ltr");
    return () => {
      root.removeAttribute("lang");
      root.removeAttribute("dir");
    };
  }, [language]);

  const chooseLanguage = useCallback((next: Language) => {
    setLanguageOpen(false);
    setLanguage(next);
    invoke("set_language", { language: next }).catch(() => undefined);
  }, []);

  const refreshStatus = useCallback(() => {
    invoke<ShellStatus>("status").then(
      (s) => s && setShellStatus(s),
      () => undefined,
    );
    invoke<boolean>("may_change_settings").then(
      (may) => setMayChangeSettings(may === true),
      () => undefined,
    );
  }, []);

  // The shift chip and today's total on the top bar.
  const refreshCounter = useCallback(() => {
    invoke<Shift | null>("current_shift").then(
      (s) => setShift(s ?? null),
      () => undefined,
    );
    invoke<TodaySales | null>("today_sales", { utcOffsetMinutes: utcOffsetMinutes() }).then(
      (t) => {
        setTodayTotal(t ? t.total_paisa : null);
        setLastBusinessDate(t?.business_date ?? null);
      },
      () => undefined,
    );
  }, []);

  /** One sync; silent when it fails (Q-143). */
  const runSync = useCallback(async () => {
    if (syncing.current) return;
    syncing.current = true;
    try {
      await invoke("sync");
      setSyncError(null);
    } catch (e) {
      setSyncError(message(e));
    } finally {
      syncing.current = false;
      setSyncCount((n) => n + 1);
      refreshStatus();
      refreshCounter();
    }
  }, [refreshStatus, refreshCounter]);

  // The tick saves the lease checkpoint and reports the lock state, and who may change settings.
  useEffect(() => {
    if (identity === null) return;
    const tick = () => {
      invoke<boolean>("tick").then(
        (l) => setLocked(l === true),
        () => undefined,
      );
      refreshStatus();
      refreshCounter();
    };
    tick();
    const timer = setInterval(tick, TICK_MS);
    return () => clearInterval(timer);
  }, [identity, refreshStatus, refreshCounter]);

  // Sync every 60 seconds while the counter is open (Q-143).
  useEffect(() => {
    if (identity === null) return;
    const timer = setInterval(() => void runSync(), SYNC_MS);
    return () => clearInterval(timer);
  }, [identity, runSync]);

  // Keys and clicks are input; a locked POS stays locked until a PIN unlocks it.
  useEffect(() => {
    if (identity === null) return;
    const onInput = () => {
      const now = Date.now();
      if (now - lastTouch.current < TOUCH_MS) return;
      lastTouch.current = now;
      invoke("touch").then(
        () => invoke<boolean>("is_locked").then((l) => setLocked(l === true)),
        () => undefined,
      );
    };
    window.addEventListener("keydown", onInput);
    window.addEventListener("pointerdown", onInput);
    return () => {
      window.removeEventListener("keydown", onInput);
      window.removeEventListener("pointerdown", onInput);
    };
  }, [identity]);

  // The name and role on the avatar: whoever unlocked the counter.
  useEffect(() => {
    if (identity === null || locked) return;
    Promise.all([invoke<number | null>("current_user_id"), invoke<CashierItem[] | null>("cashiers")]).then(
      ([id, list]) => {
        const me = list?.find((c) => c.user_id === id);
        setUser(me ? { id: me.user_id, name: displayName(me.name), role: me.role ?? "", photo: me.photo ?? null } : null);
      },
      () => setUser(null),
    );
  }, [identity, locked]);

  // The medicines-on-screen setting of this counter, read once the counter is unlocked.
  useEffect(() => {
    if (identity === null || locked) return;
    invoke<number | null>("medicines_on_screen").then(
      (n) => {
        const value = typeof n === "number" && n >= 1 ? n : DEFAULT_MEDICINES_ON_SCREEN;
        setMedicinesOnScreen(value);
        setMedicinesDraft(String(value));
      },
      () => undefined,
    );
  }, [identity, locked]);

  const logOut = useCallback(async () => {
    setAccountOpen(false);
    try {
      await invoke("lock");
      setLocked(true);
    } catch {
      // The tick reports the lock state again.
    }
  }, []);

  // F9 locks the counter; Shift + ? shows all shortcuts (Main.dc.html, Q-143).
  useEffect(() => {
    if (identity === null || locked) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "F9") {
        e.preventDefault();
        void logOut();
      } else if (e.key === "?" && !typingIn(e.target)) {
        e.preventDefault();
        setShortcutsOpen(true);
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [identity, locked, logOut]);

  // The journal folder is picked with the system folder dialog, never typed (SYN-2, Q-135); the
  // shell checks it. Cancelling sets nothing.
  async function chooseJournalFolder() {
    try {
      const picked = await chooseDirectory({ directory: true, multiple: false, title: t("Choose the journal folder") });
      if (typeof picked !== "string") return;
      await invoke("set_journal_folder", { folder: picked });
      setSettingsNote(t("Journal folder set."));
    } catch (e) {
      setSettingsNote(t("Journal folder not set: {error}", { error: plainError(e, t) }));
    }
    refreshStatus();
  }

  async function saveSettings() {
    const text = medicinesDraft.trim();
    const count = /^[0-9]{1,3}$/.test(text) ? Number(text) : 0;
    if (count < 1 || count > 500) {
      setSettingsNote(t("Medicines on screen must be a whole number from 1 to 500."));
      return;
    }
    try {
      await invoke("set_medicines_on_screen", { count });
      setMedicinesOnScreen(count);
      closeSettings();
    } catch (e) {
      setSettingsNote(t("Not saved: {error}", { error: plainError(e, t) }));
    }
  }

  // The catalog is read again after every sync.
  const saleApi = useMemo(() => ({ ...api }), [syncCount]);
  // Cashiers synced while locked can unlock without losing what is typed (Q-085).
  const lockScreenApi = useMemo(() => ({ ...lockApi }), [syncCount]);
  // Shift actions sync straight after (Q-143); the lease is checked at shift close (SYN-4).
  const panelApi = useMemo<ShiftApi>(
    () => ({
      ...shiftApi,
      openShift: async (float: number, date?: string) => {
        const opened = await shiftApi.openShift(float, date);
        refreshCounter();
        return opened;
      },
      recordPayout: async (payout: PayoutDraft) => {
        const done = await shiftApi.recordPayout(payout);
        void runSync();
        return done;
      },
      closeShift: async (close: CloseDraft) => {
        const done = await shiftApi.closeShift(close);
        refreshStatus();
        void runSync();
        return done;
      },
    }),
    [refreshStatus, refreshCounter, runSync],
  );
  const loadToday = useCallback(() => invoke<TodaySales>("today_sales", { utcOffsetMinutes: utcOffsetMinutes() }), [todayOpen]);
  const onSaved = useCallback(() => {
    refreshCounter();
    void runSync();
  }, [refreshCounter, runSync]);

  async function register() {
    if (registering) return;
    setRegistering(true);
    setRegStatus(null);
    try {
      setIdentity(await invoke<Identity>("register", { code: code.trim() }));
      await runSync();
    } catch (e) {
      setRegStatus(message(e));
    } finally {
      setRegistering(false);
    }
  }

  if (identity === null) {
    return (
      <LanguageContext.Provider value={language}>
        <main className="reg" dir={language === "ur" ? "rtl" : "ltr"} lang={language}>
          <h2>{t("Register this counter")}</h2>
          <label>
            {t("Enrolment code")}
            <input value={code} onChange={(e) => setCode(e.target.value)} maxLength={8} />
          </label>
          <button type="button" className="primary" onClick={register} disabled={registering}>
            {registering ? t("Registering…") : t("Register this counter")}
          </button>
          {regStatus && <p role="alert">{registerError(regStatus, t)}</p>}
        </main>
      </LanguageContext.Provider>
    );
  }

  const counter = identity.device_code;
  const waiting = shellStatus?.bills_waiting ?? 0;
  const lastSync = shellStatus?.last_sync_at ?? null;
  const syncedText = lastSync ? t("Synced {time}", { time: clockLabel(lastSync) }) : t("Synced");
  const journalOk = shellStatus?.journal_status === "ok";
  const sameDisk = journalOk && shellStatus?.journal_same_volume === true;
  const journalText = t(shellStatus?.journal_status === "missing" ? "Folder not set" : shellStatus?.journal_status === "failing" ? "Failing" : sameDisk ? "On this computer's own disk" : "Working");
  const licenceText = shellStatus?.lease_lapsed
    ? t("Lapsed: sync to sell")
    : shellStatus?.lease_expires_at
      ? t("Valid to {date}", { date: instantDateLabel(shellStatus.lease_expires_at, t) })
      : t("Valid");
  const lastSyncToday = lastSync !== null && new Date(lastSync).toDateString() === new Date().toDateString();
  const myInitials = user ? initialsOf(user.name) : "";
  const roleLabel = user?.role ? t(ROLE_LABELS[user.role] ?? user.role) : "";
  const roleLine = `${roleLabel || t("Cashier")} · ${t("Counter {code}", { code: counter })}`;

  const views: { id: View; label: string; icon: ReactNode }[] = [
    {
      id: "sale",
      label: t("Sale"),
      icon: (
        <>
          <circle cx="9" cy="20" r="1.4" />
          <circle cx="18" cy="20" r="1.4" />
          <path d="M2 3h3l2.6 12.2a1.6 1.6 0 0 0 1.6 1.3h8.7a1.6 1.6 0 0 0 1.6-1.2L22 7H6" />
        </>
      ),
    },
    {
      id: "bills",
      label: t("Bills"),
      icon: (
        <>
          <path d="M6 2h12v20l-3-2-3 2-3-2-3 2z" />
          <path d="M9 7h6M9 11h6M9 15h4" />
        </>
      ),
    },
    {
      id: "customers",
      label: t("Customers"),
      icon: (
        <>
          <circle cx="9" cy="8" r="4" />
          <path d="M2 21c1-4 4-6 7-6s6 2 7 6" />
          <path d="M16 3.5a4 4 0 0 1 0 8M18 15c2 .6 3.4 2.6 4 6" />
        </>
      ),
    },
    {
      id: "returns",
      label: t("Returns"),
      icon: (
        <>
          <path d="M9 14L4 9l5-5" />
          <path d="M4 9h11a5 5 0 0 1 0 10h-3" />
        </>
      ),
    },
    { id: "shift", label: t("Shift"), icon: <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" /> },
  ];

  const syncChip =
    view === "sale" ? (
      <button
        type="button"
        aria-label={t("Sync status")}
        aria-expanded={syncOpen}
        onClick={() => setSyncOpen((open) => !open)}
        style={{ height: 40, display: "flex", alignItems: "center", gap: 7, padding: "0 12px", border: `1px solid ${waiting ? "#FFD9B0" : "#CFEFE0"}`, borderRadius: 11, background: waiting ? "#FFF6EA" : "#F0FBF6", color: waiting ? "#B4580C" : "#0E8A5F", fontSize: 13, fontWeight: 500 }}
      >
        <Svg size={18}>
          <path d="M17.5 19a4.5 4.5 0 0 0 .5-9 6 6 0 0 0-11.7 1.5A4 4 0 0 0 7 19z" />
          <path d="M9.5 14l2 2 3.5-3.5" />
        </Svg>
        {waiting ? t("{n} to upload", { n: waiting }) : syncedText}
      </button>
    ) : (
      <button
        type="button"
        aria-label={t("Sync status")}
        aria-expanded={syncOpen}
        onClick={() => setSyncOpen((open) => !open)}
        style={{ display: "flex", alignItems: "center", gap: 6, fontSize: 13, fontWeight: 500, border: 0, color: waiting ? "#B4580C" : "#0E8A5F", background: waiting ? "#FFF3E6" : "#E6F8F0", padding: view === "bills" || view === "customers" ? "7px 12px" : "6px 12px", borderRadius: view === "bills" || view === "customers" ? 10 : 999 }}
      >
        <span style={{ width: 7, height: 7, borderRadius: "50%", background: waiting ? "#F59E0B" : "#10B981" }} />
        {waiting ? t("{n} to upload", { n: waiting }) : syncedText}
      </button>
    );

  const syncPopover = syncOpen && (
    <div style={{ position: "absolute", top: "calc(100% + 8px)", right: 0, zIndex: 30, width: 340, whiteSpace: "normal", background: "#FFFFFF", borderRadius: 16, padding: 12, display: "flex", flexDirection: "column", gap: 10, boxShadow: "0 16px 40px rgba(30,34,53,.18)", border: "1px solid #ECEEF4" }}>
      <div style={{ display: "flex", alignItems: "center", gap: 12, padding: 12, borderRadius: 12, background: waiting ? "#FFF6EA" : "#ECF9F2" }}>
        <span style={{ width: 40, height: 40, flex: "none", borderRadius: 10, background: "#FFFFFF", display: "flex", alignItems: "center", justifyContent: "center" }}>
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke={waiting ? "#B4580C" : "#0E8A5F"} strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
            <path d="M17.5 19a4.5 4.5 0 0 0 .5-9 6 6 0 0 0-11.7 1.5A4 4 0 0 0 7 19z" />
          </svg>
        </span>
        <span style={{ display: "flex", flexDirection: "column", gap: 2 }}>
          <span style={{ fontSize: 15, fontWeight: 600 }}>{waiting ? t(waiting === 1 ? "{n} bill waiting to upload" : "{n} bills waiting to upload", { n: waiting }) : t("All sales are synced")}</span>
          <span style={{ fontSize: 12, color: "#4A5068" }}>{waiting ? t("They upload on their own when the internet is back.") : t("Nothing is waiting on this counter.")}</span>
        </span>
      </div>
      <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 1fr) minmax(0, 1fr)", gap: 8 }}>
        <div style={{ padding: "10px 12px", border: "1px solid #ECEEF4", borderRadius: 12, display: "flex", flexDirection: "column" }}>
          <span style={{ fontSize: 20, fontWeight: 600 }}>{waiting}</span>
          <span style={{ fontSize: 12, color: "#8A90A6" }}>{t("Bills waiting to upload")}</span>
        </div>
        <div style={{ padding: "10px 12px", border: "1px solid #ECEEF4", borderRadius: 12, display: "flex", flexDirection: "column" }}>
          <span style={{ fontSize: 20, fontWeight: 600 }}>{lastSync ? clockLabel(lastSync) : "—"}</span>
          <span style={{ fontSize: 12, color: "#8A90A6" }}>{lastSync ? (lastSyncToday ? t("Last sync today") : t("Last sync {date}", { date: instantDateLabel(lastSync, t) })) : t("Not synced yet")}</span>
        </div>
      </div>
      <div style={{ display: "flex", flexDirection: "column", fontSize: 13 }}>
        <div style={{ display: "flex", justifyContent: "space-between", gap: 10, padding: "7px 2px", borderBottom: "1px solid #F0F1F6" }}>
          <span style={{ color: "#6B7187" }}>{t("Prices and customers")}</span>
          <span>{lastSync === null ? t("Not synced yet") : syncError === null ? t("Up to date") : t("As of {time}", { time: clockLabel(lastSync) })}</span>
        </div>
        <div style={{ display: "flex", justifyContent: "space-between", gap: 10, padding: "7px 2px", borderBottom: "1px solid #F0F1F6" }}>
          <span style={{ color: "#6B7187" }}>{t("Journal backup")}</span>
          <span style={{ color: journalOk && !sameDisk ? undefined : "#B4580C", textAlign: "right" }}>{journalText}</span>
        </div>
        <div style={{ display: "flex", justifyContent: "space-between", gap: 10, padding: "7px 2px" }}>
          <span style={{ color: "#6B7187" }}>{t("Licence")}</span>
          <span style={{ color: shellStatus?.lease_lapsed ? "#D6334F" : undefined }}>{licenceText}</span>
        </div>
      </div>
      {syncError !== null && <span style={{ fontSize: 12, color: "#D6334F" }}>{t("Last try did not sync: {error}", { error: plainError(syncError, t) })}</span>}
      <button type="button" onClick={() => void runSync()} style={{ height: 44, border: 0, borderRadius: 12, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
        {t("Sync now")}
      </button>
      <span style={{ fontSize: 12, color: "#8A90A6", textAlign: "center" }}>{t("Bills are safe on this counter even when offline.")}</span>
    </div>
  );

  const accountButton = (
    <div ref={accountAnchor} style={{ position: "relative", flex: "none", ...(view === "sale" ? {} : { paddingLeft: 16, borderLeft: "1px solid #ECEEF4" }) }}>
      <button
        type="button"
        aria-label={t("Your account")}
        aria-haspopup="menu"
        aria-expanded={accountOpen}
        onClick={() => {
          setAccountOpen((open) => !open);
          setLanguageOpen(false);
        }}
        style={{ display: "flex", alignItems: "center", gap: 10, padding: 0, border: 0, background: "transparent" }}
      >
        <Avatar initials={myInitials} photo={user?.photo} />
        <span style={{ display: "flex", flexDirection: "column", textAlign: "start" }}>
          <span title={user?.name} style={{ maxWidth: 150, fontSize: 14, fontWeight: 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{user?.name ?? ""}</span>
          <span style={{ fontSize: 12, color: "#6B7187" }}>{roleLabel}</span>
        </span>
      </button>
      {accountOpen && (
        <div role="menu" style={{ position: "absolute", top: "calc(100% + 10px)", right: 0, zIndex: 30, width: 250, background: "#FFFFFF", border: "1px solid #ECEEF4", borderRadius: 14, padding: 8, boxShadow: "0 18px 40px rgba(30,34,53,.16)", display: "flex", flexDirection: "column", gap: 2 }}>
          <div style={{ display: "flex", alignItems: "center", gap: 10, padding: "8px 8px 12px", borderBottom: "1px solid #F0F1F6", marginBottom: 4 }}>
            <Avatar initials={myInitials} photo={user?.photo} />
            <span style={{ display: "flex", flexDirection: "column" }}>
              <span style={{ fontSize: 14, fontWeight: 600 }}>{user?.name ?? ""}</span>
              <span style={{ fontSize: 12, color: "#6B7187" }}>{roleLine}</span>
            </span>
          </div>
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              setAccountOpen(false);
              setProfileOpen(true);
            }}
            style={{ width: "100%", height: 40, display: "flex", alignItems: "center", gap: 10, padding: "0 12px", border: 0, borderRadius: 9, background: "transparent", fontSize: 14, fontWeight: 500, textAlign: "start", color: "#1E2235" }}
          >
            <Svg size={18}>
              <circle cx="12" cy="8" r="4" />
              <path d="M4 21c1-4 4-6 8-6s7 2 8 6" />
            </Svg>
            {t("My profile")}
          </button>
          <button
            type="button"
            role="menuitem"
            onClick={() => void logOut()}
            style={{ width: "100%", height: 40, display: "flex", alignItems: "center", gap: 10, padding: "0 12px", border: 0, borderRadius: 9, background: "transparent", fontSize: 14, fontWeight: 500, textAlign: "start", color: "#D6334F" }}
          >
            <Svg size={18}>
              <path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 16l-4-4 4-4M6 12h10" />
            </Svg>
            {t("Log out")}
          </button>
        </div>
      )}
    </div>
  );

  // The counter's business date: the open shift's, else the last shift's (Q-145).
  const businessDate = shift?.business_date ?? lastBusinessDate ?? localYmd();
  // A bill's business date: the open shift's, else today's, as the shift a sale opens (promo dates).
  const saleBusinessDate = shift?.business_date ?? localYmd();
  const subtitle =
    view === "bills"
      ? `${t("Counter {code}", { code: counter })} · ${t("reprint a receipt or start a return")}`
      : view === "customers"
        ? t("Khata balances and payments")
        : view === "returns"
          ? t("Return items against a bill")
        : `${t("Counter {code}", { code: counter })} · ${t("business date {date}", { date: dateLabel(businessDate, t) })}`;

  const lockFooter = `${lastSync ? t("Synced {time}", { time: clockLabel(lastSync) }) : t("Not synced yet")} · ${shellStatus?.lease_lapsed ? t("licence lapsed") : t("licence valid")}`;

  return (
    <LanguageContext.Provider value={language}>
      {locked && (
        <div style={{ position: "fixed", inset: 0, zIndex: 100 }}>
          <LockScreen
            api={lockScreenApi}
            branchCode={identity.branch_code}
            deviceCode={identity.device_code}
            storeName={shellStatus?.store_name}
            footer={lockFooter}
            onUnlocked={() => {
              setLocked(false);
              refreshStatus();
              refreshCounter();
            }}
          />
        </div>
      )}
      {/* Kept mounted while locked, so the sale in progress is not lost (SYN-7). */}
      <div hidden={locked} dir={language === "ur" ? "rtl" : "ltr"} lang={language} style={{ position: "relative", width: "100%", minWidth: 1280, height: "100vh", minHeight: 720, boxSizing: "border-box", display: "flex", color: "#1E2235", background: "#F6F7FB", fontVariantNumeric: "tabular-nums" }}>
        {railOpen && (
          <nav aria-label="Main" style={{ width: 84, flex: "none", background: "#FFFFFF", borderRight: "1px solid #ECEEF4", display: "flex", flexDirection: "column", alignItems: "center", padding: "12px 0", gap: 4 }}>
            <span style={{ width: 42, height: 42, borderRadius: 13, background: "linear-gradient(135deg, #8B6CFF, #5B3FE0)", display: "flex", alignItems: "center", justifyContent: "center", marginBottom: 12, boxShadow: "0 6px 14px rgba(109,74,255,.35)" }}>
              <svg width="19" height="19" viewBox="0 0 18 18" aria-hidden="true">
                <path d="M6 0h6v6h6v6h-6v6H6v-6H0V6h6z" fill="#FFFFFF" />
              </svg>
            </span>
            {views.map((v) => (
              <button
                key={v.id}
                type="button"
                title={v.label}
                aria-current={view === v.id ? "page" : undefined}
                onClick={() => {
                  setView(v.id);
                  setBillsCustomer(null);
                  setReturnReceipt(null);
                  setSyncOpen(false);
                  setAccountOpen(false);
                  setLanguageOpen(false);
                }}
                style={{ ...railItem, ...(view === v.id ? { background: "#F1EDFF", color: "#6D4AFF" } : {}) }}
              >
                <Svg size={21}>{v.icon}</Svg>
                {v.label}
              </button>
            ))}
            <div style={{ flex: 1 }} />
            <button type="button" title={t("Lock")} onClick={() => void logOut()} style={railItem}>
              <Svg size={21}>
                <rect x="5" y="11" width="14" height="10" rx="2" />
                <path d="M8 11V7a4 4 0 0 1 8 0v4" />
              </Svg>
              {t("Lock")}
            </button>
          </nav>
        )}
        <div style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column" }}>
          <header style={{ height: view === "sale" ? 64 : 68, flex: "none", display: "flex", alignItems: "center", gap: view === "shift" ? 18 : view === "sale" ? 10 : 14, padding: view === "sale" ? "0 20px" : "0 24px", background: "#FFFFFF", borderBottom: "1px solid #ECEEF4" }}>
            <button
              type="button"
              aria-label={t("Show or hide the menu")}
              aria-expanded={railOpen}
              onClick={() => setRailOpen((open) => !open)}
              style={{ width: 40, height: 40, flex: "none", display: "flex", alignItems: "center", justifyContent: "center", border: "1px solid #ECEEF4", borderRadius: 11, background: "#FFFFFF", color: "#4A5068", padding: 0 }}
            >
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
                <path d="M4 6h16M4 12h16M4 18h16" />
              </svg>
            </button>
            {view === "sale" ? (
              <>
                <span style={{ fontSize: 17, fontWeight: 600 }}>{t("Register")}</span>
                <span style={{ display: "flex", alignItems: "center", gap: 6, fontSize: 12, fontWeight: 500, color: shift ? "#0E8A5F" : "#6B7187", background: shift ? "#E6F8F0" : "#F3F4F8", padding: "5px 10px", borderRadius: 8, whiteSpace: "nowrap" }}>
                  <span style={{ width: 6, height: 6, borderRadius: "50%", background: shift ? "#10B981" : "#A3A8BA" }} />
                  {shift ? t("SHIFT OPEN") : t("NO SHIFT OPEN")}
                </span>
                <div style={{ display: "flex", alignItems: "center", gap: 10, height: 44, padding: "0 14px 0 6px", borderRadius: 12, background: "#F1EDFF", minWidth: 0 }}>
                  <span style={{ width: 32, height: 32, flex: "none", borderRadius: 9, background: "#6D4AFF", display: "flex", alignItems: "center", justifyContent: "center" }}>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#FFFFFF" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                      <path d="M3 21V9l9-6 9 6v12" />
                      <path d="M9 21v-7h6v7" />
                    </svg>
                  </span>
                  <span style={{ minWidth: 0, display: "flex", flexDirection: "column", lineHeight: 1.2 }}>
                    <span style={{ fontSize: 10, fontWeight: 500, letterSpacing: ".6px", color: "#6D4AFF" }}>{t("BRANCH")}</span>
                    {/* A long store name shortens, so the bar fits 1280 px with the user's name on it. */}
                    <span dir="auto" title={shellStatus?.store_name ?? undefined} style={{ fontSize: 14, fontWeight: 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>
                      {shellStatus?.store_name ? shellStatus.store_name : t("Branch {code}", { code: identity.branch_code })} · {counter}
                    </span>
                  </span>
                </div>
                <div ref={customerSlot} style={{ display: "contents" }} />
              </>
            ) : (
              <div style={{ display: "flex", flexDirection: "column", gap: 2 }}>
                <span style={{ fontSize: 19, fontWeight: 600 }}>{view === "bills" ? t("Bills") : view === "customers" ? t("Customers") : view === "returns" ? t("Returns") : t("Shift")}</span>
                <span style={{ fontSize: 13, color: "#6B7187" }}>{subtitle}</span>
              </div>
            )}
            <div style={{ flex: 1 }} />
            <div ref={syncAnchor} style={{ position: "relative", flex: "none", whiteSpace: "nowrap" }}>
              {syncChip}
              {syncPopover}
            </div>
            {view === "sale" && (
              <div style={{ flex: "none", display: "flex", alignItems: "center", gap: 6, whiteSpace: "nowrap" }}>
                <div ref={addCustomerSlot} style={{ display: "contents" }} />
                <button type="button" onClick={() => setTodayOpen(true)} aria-label={t("Today's sales")} title={t("Today's sales")} style={iconButton}>
                  <Svg size={19} width={1.9}>
                    <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />
                  </Svg>
                  {todayTotal === null ? "" : shortRupees(todayTotal)}
                </button>
                <div ref={languageAnchor} style={{ position: "relative" }}>
                  <button
                    type="button"
                    aria-label={t("Language")}
                    title={t("Language")}
                    aria-haspopup="menu"
                    aria-expanded={languageOpen}
                    onClick={() => {
                      setLanguageOpen((open) => !open);
                      setAccountOpen(false);
                      setSyncOpen(false);
                    }}
                    style={iconButton}
                  >
                    <Svg size={19} width={1.9}>
                      <circle cx="12" cy="12" r="9" />
                      <path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18" />
                    </Svg>
                    {language === "ur" ? "اردو" : "EN"}
                  </button>
                  {languageOpen && (
                    <div role="menu" aria-label={t("Language")} style={{ position: "absolute", top: "calc(100% + 8px)", insetInlineEnd: 0, zIndex: 30, width: 200, background: "#FFFFFF", borderRadius: 14, padding: 6, boxShadow: "0 16px 40px rgba(30,34,53,.18)", border: "1px solid #ECEEF4" }}>
                      {LANGUAGES.map((l) => (
                        <button
                          key={l.value}
                          type="button"
                          role="menuitem"
                          onClick={() => chooseLanguage(l.value)}
                          style={{ width: "100%", height: 44, display: "flex", alignItems: "center", gap: 10, padding: "0 12px", border: 0, borderRadius: 9, background: language === l.value ? "#F1EDFF" : "transparent", textAlign: "start", fontSize: 15 }}
                        >
                          <span style={{ flex: 1 }} lang={l.value}>
                            {l.label}
                          </span>
                          <span style={{ color: "#6D4AFF" }}>{language === l.value ? "✓" : ""}</span>
                        </button>
                      ))}
                    </div>
                  )}
                </div>
                <button type="button" onClick={() => setSettingsOpen(true)} aria-label={t("POS settings")} title={t("POS settings")} style={iconButton}>
                  <Svg size={19} width={1.9}>
                    <circle cx="12" cy="12" r="3" />
                    <path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 0 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 0 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 0 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 0 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z" />
                  </Svg>
                  {shellStatus && !journalOk && <span style={{ width: 7, height: 7, borderRadius: "50%", background: "#F59E0B" }} title={t("Journal drive not set")} />}
                </button>
              </div>
            )}
            {accountButton}
          </header>
          {shellStatus && <StatusBanners status={shellStatus} />}
          <OldShiftBanner businessDate={shift?.business_date ?? null} today={localYmd()} onOpenShift={() => setView("shift")} />
          <div className="content" style={{ flex: 1, minHeight: 0, display: "flex", flexDirection: "column" }}>
            {/* Kept mounted on every screen, so the sale in progress is not lost. */}
            <div hidden={view !== "sale"} style={{ flex: 1, minHeight: 0, display: view === "sale" ? "flex" : undefined }}>
              <SaleScreen
                api={saleApi}
                leaseLapsed={shellStatus?.lease_lapsed ?? false}
                storeUnpaid={shellStatus?.store_unpaid ?? false}
                maxDiscountPercent={shellStatus?.max_discount_percent ?? 0}
                businessDate={saleBusinessDate}
                medicinesOnScreen={medicinesOnScreen}
                active={view === "sale" && !locked && !settingsOpen && !todayOpen && !shortcutsOpen}
                slots={slots}
                onSaved={onSaved}
                signedInUserId={user?.id}
                exchange={exchange}
                onClearExchange={() => setExchange(null)}
              />
            </div>
            {view === "bills" && (
              <BillsScreen
                api={billsApi}
                refreshKey={syncCount}
                businessDate={businessDate}
                customer={billsCustomer}
                onClearCustomer={() => setBillsCustomer(null)}
                onReturn={(receiptNumber) => {
                  setReturnReceipt(receiptNumber);
                  setView("returns");
                }}
              />
            )}
            {view === "returns" && (
              <ReturnsScreen
                api={returnsApi}
                businessDate={businessDate}
                receipt={returnReceipt}
                onSaved={onSaved}
                onExchange={(credit) => {
                  setExchange(credit);
                  setView("sale");
                }}
              />
            )}
            {view === "customers" && (
              <CustomersScreen
                api={customersApi}
                refreshKey={syncCount}
                onSeeBills={(c) => {
                  setBillsCustomer(c);
                  setView("bills");
                }}
              />
            )}
            {view === "shift" && <ShiftPanel api={panelApi} />}
          </div>
        </div>

        {todayOpen && <TodaySalesModal load={loadToday} deviceCode={counter} onClose={() => setTodayOpen(false)} />}

        {shortcutsOpen && (
          <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(closeShortcuts)}>
            <div role="dialog" aria-label={t("Keyboard shortcuts")} style={{ width: 420, background: "#FFFFFF", borderRadius: 18, padding: 22, display: "flex", flexDirection: "column", gap: 14, boxShadow: "0 30px 70px rgba(0,0,0,.22)" }}>
              <div style={{ display: "flex", alignItems: "center" }}>
                <span style={{ flex: 1, fontSize: 18, fontWeight: 600 }}>{t("Keyboard shortcuts")}</span>
                <button type="button" onClick={closeShortcuts} aria-label={t("Close")} style={{ width: 34, height: 34, border: 0, borderRadius: 9, background: "#F3F4F8", color: "#6B7187", fontSize: 18 }}>
                  ×
                </button>
              </div>
              <div style={{ display: "flex", flexDirection: "column" }}>
                {SHORTCUTS.map(([key, what]) => (
                  <div key={key} style={{ display: "flex", alignItems: "center", gap: 12, padding: "9px 0", borderBottom: "1px solid #F0F1F6", fontSize: 14 }}>
                    <span style={{ minWidth: 76 }}>
                      <span style={{ fontSize: 12, fontWeight: 500, background: "#FFFFFF", border: "1px solid #E3E6EF", borderRadius: 6, padding: "3px 7px" }}>{key}</span>
                    </span>
                    <span style={{ color: "#4A5068" }}>{t(what)}</span>
                  </div>
                ))}
              </div>
            </div>
          </div>
        )}

        {settingsOpen && (
          <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(closeSettings)}>
            <div role="dialog" aria-label={t("POS settings")} style={{ width: 720, maxHeight: 700, maxWidth: "94vw", background: "#FFFFFF", borderRadius: 20, overflow: "hidden", display: "flex", flexDirection: "column", boxShadow: "0 30px 70px rgba(0,0,0,.25)" }}>
              <div style={{ padding: "20px 24px", background: "linear-gradient(120deg, #6D4AFF 0%, #A68BFF 100%)", color: "#FFFFFF", display: "flex", alignItems: "flex-start", gap: 12 }}>
                <div style={{ flex: 1, display: "flex", flexDirection: "column", gap: 4 }}>
                  <span style={{ fontSize: 22, fontWeight: 600 }}>{t("POS settings")}</span>
                  <span style={{ fontSize: 13, opacity: 0.9 }}>
                    {t("Counter {code}", { code: counter })} · {t("Branch {code}", { code: identity.branch_code })} · {t("these apply to this counter only")}
                  </span>
                </div>
                <button type="button" onClick={closeSettings} aria-label={t("Close")} style={{ width: 36, height: 36, border: 0, borderRadius: 10, background: "rgba(255,255,255,.2)", color: "#FFFFFF", fontSize: 20 }}>
                  ×
                </button>
              </div>
              <div style={{ flex: 1, minHeight: 0, overflow: "auto", padding: "18px 24px", display: "flex", flexDirection: "column", gap: 12 }}>
                {!mayChangeSettings && (
                  <div style={{ padding: "10px 12px", borderRadius: 10, background: "#F1EDFF", color: "#4B3A99", fontSize: 13 }}>
                    {t("Only an owner or manager can change these.")}
                    {user ? ` ${t("{name} is signed in as {role}, so they are read-only now.", { name: user.name, role: roleLabel || t("staff") })}` : ""}
                  </div>
                )}
                <div style={sectionHead}>
                  <SectionIcon path="M13 2L3 14h9l-1 8 10-12h-9z" />
                  {t("SELLING")}
                </div>
                <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 10 }}>
                  <div style={settingCard}>
                    <span style={{ flex: 1, display: "flex", flexDirection: "column", gap: 3 }}>
                      <label htmlFor="medicines-on-screen" style={{ fontSize: 14, fontWeight: 600 }}>
                        {t("Medicines on screen")}
                      </label>
                      <span style={{ fontSize: 12, color: "#8A90A6", lineHeight: 1.4 }}>{t("How many medicines show before a search. A search lists every match.")}</span>
                    </span>
                    <input
                      id="medicines-on-screen"
                      type="number"
                      min={1}
                      max={500}
                      inputMode="numeric"
                      disabled={!mayChangeSettings}
                      value={medicinesDraft}
                      onChange={(e) => setMedicinesDraft(typedNumber(e.target.value))}
                      style={{ width: 72, height: 40, boxSizing: "border-box", border: "1px solid #E3E6EF", borderRadius: 10, padding: "0 10px", fontSize: 15, background: "#FFFFFF", textAlign: "end" }}
                    />
                  </div>
                  <div style={settingCard}>
                    <span style={{ flex: 1, display: "flex", flexDirection: "column", gap: 3 }}>
                      <span style={{ fontSize: 14, fontWeight: 600 }}>{t("Keyboard shortcuts")}</span>
                      <span style={{ fontSize: 12, color: "#8A90A6", lineHeight: 1.4 }}>{t("F2 search, F4 customer, F9 lock, F12 pay. Shift + ? shows all.")}</span>
                    </span>
                  </div>
                </div>
                <div style={sectionHead}>
                  <SectionIcon path="M4 4h16v6H4zM4 14h16v6H4zM8 7h0M8 17h0" />
                  {t("BACKUP")}
                </div>
                <span style={{ fontSize: 13, color: "#6B7187", marginTop: -4 }}>{t("Every bill is also written to a second drive or USB stick, so sales survive if this PC's disk fails.")}</span>
                <div style={{ display: "flex", gap: 8 }}>
                  <div
                    style={{ height: 42, boxSizing: "border-box", border: "1px solid #E3E6EF", borderRadius: 10, padding: "0 12px", fontSize: 14, display: "flex", alignItems: "center", flex: 1, minWidth: 0, overflow: "hidden", whiteSpace: "nowrap", textOverflow: "ellipsis", ...(shellStatus?.journal_folder ? { background: "#FFFFFF" } : { color: "#B4580C", background: "#FFF8F0", borderColor: "#FFD9B0" }) }}
                  >
                    {shellStatus?.journal_folder ?? t("Journal folder not set")}
                  </div>
                  <button type="button" disabled={!mayChangeSettings} onClick={() => void chooseJournalFolder()} style={outlineButton}>
                    {shellStatus?.journal_folder ? t("Change folder") : t("Choose folder")}
                  </button>
                </div>
                <div style={sectionHead}>
                  <SectionIcon path="M7 11h10a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-6a2 2 0 0 1 2-2zM8 11V7a4 4 0 0 1 8 0v4" />
                  {t("SECURITY")}
                </div>
                <span style={{ fontSize: 13, color: "#6B7187", marginTop: -4 }}>{t("The counter locks after 5 minutes without use. Staff unlock with their own PIN.")}</span>
                {settingsNote && (
                  <span role="status" style={{ fontSize: 13, color: "#4A5068" }}>
                    {settingsNote}
                  </span>
                )}
              </div>
              <div style={{ padding: "14px 24px", borderTop: "1px solid #ECEEF4", background: "#FAFAFD", display: "flex", justifyContent: "flex-end", gap: 8 }}>
                <button type="button" onClick={closeSettings} style={{ height: 46, padding: "0 20px", border: "1px solid #E3E6EF", borderRadius: 12, background: "#FFFFFF", fontSize: 15, fontWeight: 500 }}>
                  {t("Cancel")}
                </button>
                <button
                  type="button"
                  disabled={!mayChangeSettings}
                  onClick={() => void saveSettings()}
                  style={{ height: 46, padding: "0 24px", border: 0, borderRadius: 12, background: mayChangeSettings ? "#6D4AFF" : "#C2B6F5", color: "#FFFFFF", fontSize: 15, fontWeight: 600 }}
                >
                  {t("Save")}
                </button>
              </div>
            </div>
          </div>
        )}

        {profileOpen && user !== null && (
          <ProfileDialog
            name={user.name}
            photo={user.photo}
            onClose={closeProfile}
            save={(name, photo, pin) => invoke<CashierItem>("update_profile", { name, photo, pin })}
            onSaved={(me) => {
              setUser({ id: me.user_id, name: displayName(me.name), role: me.role ?? user.role, photo: me.photo ?? null });
              setProfileOpen(false);
            }}
          />
        )}
      </div>
    </LanguageContext.Provider>
  );
}
