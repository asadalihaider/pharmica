// The bills list (docs/design/pos/Bills.dc.html; SYN-5, Q-126): the sales this counter holds,
// newest first, with whether the server has them, and a reprint from the stored document. A
// reprint saves nothing and needs no server.
import { useCallback, useEffect, useState } from "react";
import { rupees } from "./SaleScreen";

export type Bill = {
  doc_id: string;
  receipt_number: string;
  device_sequence: number;
  occurred_at: string;
  business_date: string;
  total_paisa: number;
  synced: boolean;
};

export type BillsApi = {
  bills(): Promise<Bill[]>;
  reprint(docId: string): Promise<void>;
};

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

export function BillsScreen({ api }: { api: BillsApi }) {
  const [bills, setBills] = useState<Bill[] | null>(null);
  const [status, setStatus] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    api.bills().then(
      (list) => setBills(list),
      (e: unknown) => setError(message(e)),
    );
  }, [api]);

  useEffect(load, [load]);

  async function reprint(bill: Bill) {
    setError(null);
    setStatus(null);
    try {
      await api.reprint(bill.doc_id);
      setStatus(`Reprinted ${bill.receipt_number}.`);
    } catch (e) {
      setError(`Not reprinted: ${message(e)}`);
    }
  }

  return (
    <div className="page">
      <h2>Bills</h2>
      <div className="table">
        <div className="trow head">
          <span>Bill</span>
          <span>Date and time</span>
          <span>Total</span>
          <span>Server</span>
          <span />
        </div>
        {(bills ?? []).map((b) => (
          <div className="trow" key={b.doc_id}>
            <span style={{ fontWeight: 500 }}>{b.receipt_number}</span>
            <span>
              {b.business_date} {b.occurred_at.slice(11, 16)}
            </span>
            <span>{rupees(BigInt(b.total_paisa))}</span>
            <span>
              <span className={`pill${b.synced ? " ok" : ""}`}>{b.synced ? "Synced" : "Waiting to upload"}</span>
            </span>
            <button type="button" className="secondary" onClick={() => void reprint(b)} aria-label={`Reprint ${b.receipt_number}`}>
              Reprint
            </button>
          </div>
        ))}
        {bills !== null && bills.length === 0 && (
          <div className="empty">
            <b>No bills on this counter yet</b>
            <span>Bills made here show up in this list.</span>
          </div>
        )}
      </div>
      {status && <p role="status">{status}</p>}
      {error && (
        <p role="alert" className="err">
          {error}
        </p>
      )}
    </div>
  );
}
