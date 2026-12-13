// The shell's window in the approved POS design (docs/design/pos): the left menu with its hide
// button, the top bar (sync status, today's sales, POS settings, the avatar menu with Log out),
// and the sale, bills and shift screens filling the window. Registration, the lock screen, the
// journal and lease banners and the journal folder setting come from slices 4 to 7. The commands
// are in src-tauri/src/app.rs. Customers, Returns, Rx, Stock and Recalls stay out of the menu
// until their slices (Q-126).
import { invoke } from "@tauri-apps/api/core";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { type Bill, type BillsApi, BillsScreen } from "./BillsScreen";
import { type CashierItem, type LockApi, LockScreen } from "./LockScreen";
import {
  type CatalogPack,
  type Completed,
  type CustomerSummary,
  type SaleApi,
  type SaleDraft,
  SaleScreen,
} from "./SaleScreen";
import {
  type ClockCheck,
  type CloseDraft,
  type PayoutDraft,
  type Shift,
  type ShiftApi,
  type ShiftClosing,
  ShiftPanel,
} from "./ShiftPanel";
import { type ShellStatus, StatusBanners } from "./StatusBanners";
import { type TodaySales, TodaySalesModal } from "./TodaySalesModal";

type Identity = { device_id: number; branch_code: string; device_code: string; install_epoch: number };

type View = "sale" | "bills" | "shift";

const utcOffsetMinutes = () => -new Date().getTimezoneOffset();

const api: SaleApi = {
  catalog: () => invoke<CatalogPack[]>("catalog"),
  completeSale: (sale: SaleDraft) => invoke<Completed>("complete_sale", { sale, utcOffsetMinutes: utcOffsetMinutes() }),
  searchCustomers: (query: string) => invoke<CustomerSummary[]>("search_customers", { query }),
  createCustomer: (name: string, phone: string) => invoke<CustomerSummary>("create_customer", { name, phone }),
};

const billsApi: BillsApi = {
  bills: () => invoke<Bill[]>("bills"),
  reprint: (docId: string) => invoke<void>("reprint", { docId }),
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
};

const lockApi: LockApi = {
  cashiers: () => invoke<CashierItem[]>("cashiers"),
  unlock: (userId: number, pin: string) => invoke<void>("unlock", { userId, pin }),
};

/** How often the shell is ticked: the lease checkpoint and the inactivity lock (Q-078, Q-079). */
const TICK_MS = 30_000;

/** Input is reported to the shell at most this often. */
const TOUCH_MS = 5_000;

function initialsOf(name: string): string {
  const letters = name
    .split(/\s+/)
    .filter((part) => part !== "")
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase());
  return letters.join("") || "?";
}

function Icon({ path }: { path: string }) {
  return (
    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d={path} />
    </svg>
  );
}

export function App() {
  const [identity, setIdentity] = useState<Identity | null>(null);
  const [code, setCode] = useState("");
  const [status, setStatus] = useState<string | null>(null);
  const [generation, setGeneration] = useState(0);
  const [shellStatus, setShellStatus] = useState<ShellStatus | null>(null);
  // The shell opens locked (Q-085).
  const [locked, setLocked] = useState(true);
  // Only an owner or manager who unlocked the POS may change its settings (Q-088).
  const [mayChangeSettings, setMayChangeSettings] = useState(false);
  const [journalFolder, setJournalFolder] = useState("");
  const [view, setView] = useState<View>("sale");
  const [railOpen, setRailOpen] = useState(true);
  const [accountOpen, setAccountOpen] = useState(false);
  const [syncOpen, setSyncOpen] = useState(false);
  const [todayOpen, setTodayOpen] = useState(false);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [userName, setUserName] = useState("");
  const lastTouch = useRef(0);

  useEffect(() => {
    invoke<Identity | null>("identity").then(setIdentity, (e) => setStatus(String(e)));
  }, []);

  const refreshStatus = useCallback(() => {
    invoke<ShellStatus>("status").then(setShellStatus, (e) => setStatus(String(e)));
    invoke<boolean>("may_change_settings").then(setMayChangeSettings, (e) => setStatus(String(e)));
  }, []);

  // The tick saves the lease checkpoint and reports the lock state, and who may change settings.
  useEffect(() => {
    if (identity === null) return;
    const tick = () => {
      invoke<boolean>("tick").then(setLocked, (e) => setStatus(String(e)));
      refreshStatus();
    };
    tick();
    const timer = setInterval(tick, TICK_MS);
    return () => clearInterval(timer);
  }, [identity, refreshStatus]);

  // Keys and clicks are input; a locked POS stays locked until a PIN unlocks it.
  useEffect(() => {
    if (identity === null) return;
    const onInput = () => {
      const now = Date.now();
      if (now - lastTouch.current < TOUCH_MS) return;
      lastTouch.current = now;
      invoke("touch").then(
        () => invoke<boolean>("is_locked").then(setLocked),
        (e) => setStatus(String(e)),
      );
    };
    window.addEventListener("keydown", onInput);
    window.addEventListener("pointerdown", onInput);
    return () => {
      window.removeEventListener("keydown", onInput);
      window.removeEventListener("pointerdown", onInput);
    };
  }, [identity]);

  // The name on the avatar: whoever unlocked the counter.
  useEffect(() => {
    if (identity === null || locked) return;
    Promise.all([invoke<number | null>("current_user_id"), invoke<CashierItem[] | null>("cashiers")]).then(
      ([id, list]) => setUserName(list?.find((c) => c.user_id === id)?.name ?? ""),
      () => setUserName(""),
    );
  }, [identity, locked]);

  async function setJournal() {
    try {
      await invoke("set_journal_folder", { folder: journalFolder.trim() });
      setStatus("Journal folder set");
    } catch (e) {
      setStatus(`Journal folder not set: ${String(e)}`);
    }
    refreshStatus();
  }

  async function logOut() {
    setAccountOpen(false);
    try {
      await invoke("lock");
      setLocked(true);
    } catch (e) {
      setStatus(String(e));
    }
  }

  const saleApi = useMemo(() => ({ ...api }), [generation]);
  // The lease is checked at shift close (SYN-4): refresh the banners after a closing.
  const panelApi = useMemo<ShiftApi>(
    () => ({
      ...shiftApi,
      closeShift: async (close: CloseDraft) => {
        const done = await shiftApi.closeShift(close);
        refreshStatus();
        return done;
      },
    }),
    [generation, refreshStatus],
  );
  // Reprinting saves nothing; the list is read again when the Bills screen opens.
  const listApi = useMemo(() => ({ ...billsApi }), [view]);
  const loadToday = useCallback(
    () => invoke<TodaySales>("today_sales", { utcOffsetMinutes: utcOffsetMinutes() }),
    [todayOpen],
  );

  async function register() {
    try {
      setIdentity(await invoke<Identity>("register", { code: code.trim() }));
      await sync();
    } catch (e) {
      setStatus(String(e));
    }
  }

  async function sync() {
    try {
      await invoke("sync");
      setStatus("Synced");
      setGeneration((g) => g + 1);
    } catch (e) {
      setStatus(`Not synced: ${String(e)}`);
    }
    refreshStatus();
  }

  if (identity === null) {
    return (
      <main className="reg">
        <h2>Register this counter</h2>
        <label>
          Enrolment code
          <input value={code} onChange={(e) => setCode(e.target.value)} maxLength={8} />
        </label>
        <button type="button" className="primary" onClick={register}>
          Register this counter
        </button>
        {status && <p role="status">{status}</p>}
      </main>
    );
  }

  const waiting = shellStatus?.bills_waiting ?? 0;
  const mainViews: { id: View; label: string; path: string }[] = [
    { id: "sale", label: "Sale", path: "M2 3h3l2.6 12.2a1.6 1.6 0 0 0 1.6 1.3h8.7a1.6 1.6 0 0 0 1.6-1.2L22 7H6" },
    { id: "bills", label: "Bills", path: "M6 2h12v20l-3-2-3 2-3-2-3 2zM9 7h6M9 11h6M9 15h4" },
    { id: "shift", label: "Shift", path: "M4 20V10M10 20V4M16 20v-7M22 20H2" },
  ];
  const title = mainViews.find((v) => v.id === view)?.label ?? "";

  return (
    <>
      {locked && (
        <div style={{ position: "fixed", inset: 0, zIndex: 100 }}>
          {/* Remounted after a sync, so cashiers synced while locked can unlock (Q-085). */}
          <LockScreen
            key={generation}
            api={lockApi}
            onUnlocked={() => {
              setLocked(false);
              refreshStatus();
            }}
          />
          <div style={{ position: "fixed", left: 44, bottom: 36, display: "flex", alignItems: "center", gap: 12, color: "#fff" }}>
            <button type="button" className="secondary" onClick={sync}>
              Sync
            </button>
            {status && <span role="status">{status}</span>}
          </div>
        </div>
      )}
      {/* Kept mounted while locked, so the sale in progress is not lost (SYN-7). */}
      <div className="shell" hidden={locked}>
        {railOpen && (
          <nav className="rail" aria-label="Main">
            <span className="rail-logo">
              <svg width="19" height="19" viewBox="0 0 18 18" aria-hidden="true">
                <path d="M6 0h6v6h6v6h-6v6H6v-6H0V6h6z" fill="#FFFFFF" />
              </svg>
            </span>
            {mainViews.map((v) => (
              <button key={v.id} type="button" className="rail-item" title={v.label} aria-current={view === v.id ? "page" : undefined} onClick={() => setView(v.id)}>
                <Icon path={v.path} />
                {v.label}
              </button>
            ))}
          </nav>
        )}
        <div className="shell-main">
          <header className="topbar">
            <button type="button" className="icon-btn" aria-label="Show or hide the menu" aria-expanded={railOpen} onClick={() => setRailOpen((open) => !open)}>
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
                <path d="M4 6h16M4 12h16M4 18h16" />
              </svg>
            </button>
            <span className="topbar-title">{title}</span>
            <div className="chip-branch">
              <span className="glyph">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#FFFFFF" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                  <path d="M3 21V9l9-6 9 6v12M9 21v-7h6v7" />
                </svg>
              </span>
              <span className="chip-label">
                <small>COUNTER</small>
                <span>
                  {identity.branch_code} · {identity.device_code}
                </span>
              </span>
            </div>
            <div className="spacer" />
            <button
              type="button"
              className={`sync-chip${waiting > 0 ? " waiting" : ""}`}
              aria-label="Sync status"
              aria-expanded={syncOpen}
              onClick={() => setSyncOpen((open) => !open)}
            >
              {waiting > 0 ? `${waiting} waiting to upload` : "Synced"}
            </button>
            <button type="button" className="icon-btn" aria-label="Today's sales" title="Today's sales" onClick={() => setTodayOpen(true)}>
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />
              </svg>
            </button>
            <button type="button" className="icon-btn" aria-label="POS settings" title="POS settings" onClick={() => setSettingsOpen(true)}>
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <circle cx="12" cy="12" r="3" />
                <path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1" />
              </svg>
              {shellStatus && shellStatus.journal_status !== "ok" && (
                <span style={{ width: 7, height: 7, borderRadius: "50%", background: "#F59E0B" }} title="Journal drive not set" />
              )}
            </button>
            <button type="button" className="avatar" aria-label="Your account" aria-haspopup="menu" aria-expanded={accountOpen} onClick={() => setAccountOpen((open) => !open)}>
              {userName === "" ? "" : initialsOf(userName)}
            </button>
            {accountOpen && (
              <div className="menu" role="menu">
                <button type="button" role="menuitem" onClick={() => void logOut()}>
                  Log out
                </button>
              </div>
            )}
            {syncOpen && (
              <div className="popover">
                <div style={{ display: "flex", flexDirection: "column", gap: 2 }}>
                  <span style={{ fontSize: 15, fontWeight: 600 }}>{waiting > 0 ? `${waiting} bills waiting to upload` : "Everything is synced"}</span>
                  <span style={{ fontSize: 12, color: "#4A5068" }}>Bills are safe on this counter even when offline.</span>
                </div>
                <div className="stat">
                  <b>{waiting}</b>
                  <span>Bills waiting to upload</span>
                </div>
                <div className="row">
                  <span>Journal backup</span>
                  <span>{shellStatus?.journal_status === "ok" ? "Working" : "Needs attention"}</span>
                </div>
                <div className="row">
                  <span>Licence</span>
                  <span>{shellStatus?.lease_lapsed ? "Lapsed: sync to sell" : "Valid"}</span>
                </div>
                <button type="button" className="primary" onClick={() => void sync()}>
                  Sync now
                </button>
                {status && <span role="status" style={{ fontSize: 12, color: "#6B7187" }}>{status}</span>}
              </div>
            )}
          </header>
          {shellStatus && <StatusBanners status={shellStatus} />}
          <div className="content">
            {/* Kept mounted on every screen, so the sale in progress is not lost. */}
            <div hidden={view !== "sale"} style={{ flex: 1, minHeight: 0, display: view === "sale" ? "flex" : undefined }}>
              <SaleScreen
                api={saleApi}
                leaseLapsed={shellStatus?.lease_lapsed ?? false}
                maxDiscountPercent={shellStatus?.max_discount_percent ?? 0}
              />
            </div>
            {view === "bills" && <BillsScreen api={listApi} />}
            {view === "shift" && <ShiftPanel api={panelApi} />}
          </div>
        </div>
        {todayOpen && <TodaySalesModal load={loadToday} onClose={() => setTodayOpen(false)} />}
        {settingsOpen && (
          <div className="overlay">
            <div className="modal" role="dialog" aria-label="POS settings">
              <div className="modal-head">
                <div>
                  <h2>POS settings</h2>
                  <p>
                    Counter {identity.branch_code} · {identity.device_code}. These apply to this counter only.
                  </p>
                </div>
                <button type="button" className="close" aria-label="Close" onClick={() => setSettingsOpen(false)}>
                  ×
                </button>
              </div>
              {mayChangeSettings ? (
                <>
                  <label className="field-label">
                    Journal folder (on a USB stick or second drive)
                    <input className="text-input" value={journalFolder} onChange={(e) => setJournalFolder(e.target.value)} />
                  </label>
                  <button type="button" className="primary" onClick={setJournal}>
                    Set journal folder
                  </button>
                </>
              ) : (
                <p className="note">Only an owner or manager who unlocked the POS can change settings.</p>
              )}
              {status && <p role="status" className="note">{status}</p>}
            </div>
          </div>
        )}
      </div>
    </>
  );
}
