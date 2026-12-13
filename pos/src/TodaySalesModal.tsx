// Today's sales on this counter (docs/design/pos/Main.dc.html; ACC-4, Q-126): from the counter's
// own documents, acknowledged or not.
import { useEffect, useState } from "react";
import { rupees } from "./SaleScreen";

export type TodaySales = {
  bill_count: number;
  total_paisa: number;
  tenders: { method: string; amount_paisa: number }[];
};

const LABELS: Record<string, string> = {
  cash: "Cash",
  card: "Card",
  jazzcash: "JazzCash",
  easypaisa: "Easypaisa",
  raast: "Raast",
  udhaar: "Credit (khata)",
};

export function TodaySalesModal({ load, onClose }: { load: () => Promise<TodaySales>; onClose: () => void }) {
  const [sales, setSales] = useState<TodaySales | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    load().then(
      (s) => live && setSales(s),
      (e: unknown) => live && setError(e instanceof Error ? e.message : String(e)),
    );
    return () => {
      live = false;
    };
  }, [load]);

  return (
    <div className="overlay">
      <div className="modal" role="dialog" aria-label="Today's sales">
        <div className="modal-head">
          <div>
            <h2>Today's sales</h2>
            <p>Bills made on this counter today</p>
          </div>
          <button type="button" className="close" aria-label="Close" onClick={onClose}>
            ×
          </button>
        </div>
        {sales && (
          <>
            <div className="tile-row">
              <div className="tile sales">
                <span>Sales</span>
                <b>{rupees(BigInt(sales.total_paisa))}</b>
              </div>
              <div className="tile bills">
                <span>Bills</span>
                <b>{sales.bill_count}</b>
              </div>
            </div>
            <div>
              {sales.tenders
                .filter((t) => t.amount_paisa !== 0)
                .map((t) => (
                  <div className="line-row" key={t.method}>
                    <span style={{ color: "#4A5068" }}>{LABELS[t.method] ?? t.method}</span>
                    <span style={{ fontWeight: 500 }}>{rupees(BigInt(t.amount_paisa))}</span>
                  </div>
                ))}
            </div>
            <span style={{ fontSize: 12, color: "#8A90A6" }}>Cash in the drawer is counted when the shift closes, on the Shift screen.</span>
          </>
        )}
        {error && (
          <p role="alert" className="err">
            {error}
          </p>
        )}
      </div>
    </div>
  );
}
