// The shell's window: registration, cashier ID, sync, the sale screen and the shift panel.
// The commands are in src-tauri/src/app.rs.
import { invoke } from "@tauri-apps/api/core";
import { useEffect, useMemo, useState } from "react";
import {
  type CatalogPack,
  type Completed,
  type CustomerSummary,
  type SaleApi,
  type SaleDraft,
  SaleScreen,
} from "./SaleScreen";
import { type CloseDraft, type PayoutDraft, type Shift, type ShiftApi, type ShiftClosing, ShiftPanel } from "./ShiftPanel";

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
  openShift: (openingFloatPaisa: number) =>
    invoke<Shift>("open_shift", { openingFloatPaisa, utcOffsetMinutes: utcOffsetMinutes() }),
  recordPayout: (payout: PayoutDraft) => invoke("record_payout", { payout, utcOffsetMinutes: utcOffsetMinutes() }),
  closeShift: (close: CloseDraft) => invoke<ShiftClosing>("close_shift", { close, utcOffsetMinutes: utcOffsetMinutes() }),
};

export function App() {
  const [identity, setIdentity] = useState<Identity | null>(null);
  const [code, setCode] = useState("");
  const [cashier, setCashier] = useState("");
  const [status, setStatus] = useState<string | null>(null);
  const [generation, setGeneration] = useState(0);

  useEffect(() => {
    invoke<Identity | null>("identity").then(setIdentity, (e) => setStatus(String(e)));
  }, []);

  const saleApi = useMemo(() => ({ ...api }), [generation]);
  const panelApi = useMemo(() => ({ ...shiftApi }), [generation]);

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
      <SaleScreen api={saleApi} cashierUserId={cashierUserId} />
      <ShiftPanel api={panelApi} cashierUserId={cashierUserId} />
    </>
  );
}
