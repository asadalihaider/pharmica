// The shell's window: registration, cashier ID, sync, the sale screen and the shift panel, and
// (slice 7) the lock screen, the journal and lease banners and the journal folder setting.
// The commands are in src-tauri/src/app.rs.
import { invoke } from "@tauri-apps/api/core";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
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

type Identity = { device_id: number; branch_code: string; device_code: string; install_epoch: number };

const utcOffsetMinutes = () => -new Date().getTimezoneOffset();

const api: SaleApi = {
  catalog: () => invoke<CatalogPack[]>("catalog"),
  completeSale: (sale: SaleDraft) => invoke<Completed>("complete_sale", { sale, utcOffsetMinutes: utcOffsetMinutes() }),
  searchCustomers: (query: string) => invoke<CustomerSummary[]>("search_customers", { query }),
  createCustomer: (name: string, phone: string) => invoke<CustomerSummary>("create_customer", { name, phone }),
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

export function App() {
  const [identity, setIdentity] = useState<Identity | null>(null);
  const [code, setCode] = useState("");
  const [cashier, setCashier] = useState("");
  const [status, setStatus] = useState<string | null>(null);
  const [generation, setGeneration] = useState(0);
  const [shellStatus, setShellStatus] = useState<ShellStatus | null>(null);
  // The shell opens locked (Q-085).
  const [locked, setLocked] = useState(true);
  // Only an owner or manager who unlocked the POS may change its settings (Q-088).
  const [mayChangeSettings, setMayChangeSettings] = useState(false);
  const [journalFolder, setJournalFolder] = useState("");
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

  async function setJournal() {
    try {
      await invoke("set_journal_folder", { folder: journalFolder.trim() });
      setStatus("Journal folder set");
    } catch (e) {
      setStatus(`Journal folder not set: ${String(e)}`);
    }
    refreshStatus();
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
      <main>
        <label>
          Enrolment code
          <input value={code} onChange={(e) => setCode(e.target.value)} maxLength={8} />
        </label>
        <button type="button" onClick={register}>
          Register this counter
        </button>
        {status && <p role="status">{status}</p>}
      </main>
    );
  }

  const cashierUserId = /^[1-9][0-9]*$/.test(cashier) ? Number(cashier) : undefined;

  return (
    <>
      {shellStatus && <StatusBanners status={shellStatus} />}
      {locked && (
        <>
          {/* Remounted after a sync, so cashiers synced while locked can unlock (Q-085). */}
          <LockScreen
            key={generation}
            api={lockApi}
            onUnlocked={() => {
              setLocked(false);
              refreshStatus();
            }}
          />
          <button type="button" onClick={sync}>
            Sync
          </button>
          {status && <p role="status">{status}</p>}
        </>
      )}
      {/* Kept mounted while locked, so the sale in progress is not lost (SYN-7). */}
      <div hidden={locked}>
      <header>
        {identity.branch_code}-{identity.device_code}-E{identity.install_epoch}{" "}
        <label>
          Cashier user ID
          <input inputMode="numeric" value={cashier} onChange={(e) => setCashier(e.target.value)} />
        </label>
        <button type="button" onClick={sync}>
          Sync
        </button>
        {status && <span role="status">{status}</span>}
      </header>
      <SaleScreen api={saleApi} cashierUserId={cashierUserId} leaseLapsed={shellStatus?.lease_lapsed ?? false} />
      <ShiftPanel api={panelApi} cashierUserId={cashierUserId} />
      <section>
        <h2>Settings (owner or manager)</h2>
        {mayChangeSettings ? (
          <>
            <label>
              Journal folder (on a USB stick or second drive)
              <input value={journalFolder} onChange={(e) => setJournalFolder(e.target.value)} />
            </label>
            <button type="button" onClick={setJournal}>
              Set journal folder
            </button>
          </>
        ) : (
          <p>Only an owner or manager who unlocked the POS can change settings.</p>
        )}
      </section>
      </div>
    </>
  );
}
