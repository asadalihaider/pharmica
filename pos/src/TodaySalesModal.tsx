// Today's sales on this counter (docs/design/pos/Main.dc.html; ACC-4, Q-126): from the counter's
// own documents, acknowledged or not. Laid out as the design's dialog (Q-144).
import { useEffect, useState } from "react";
import { backdropClose, useEscape } from "./dismiss";
import { dateLabel, localYmd } from "./format";
import { useT } from "./i18n";
import { rupees } from "./SaleScreen";

export type TodaySales = {
  /** The counter's business date (Q-145). */
  business_date?: string;
  bill_count: number;
  total_paisa: number;
  /** What returns, cancellations and voids paid back today (Q-165). */
  refund_paisa?: number;
  tenders: { method: string; amount_paisa: number }[];
};

/** The design's rows, in its order; net of refunds (Q-165). */
const ROWS: { method: string; label: string }[] = [
  { method: "cash", label: "Cash" },
  { method: "card", label: "Card" },
  { method: "jazzcash", label: "JazzCash" },
  { method: "easypaisa", label: "Easypaisa" },
  { method: "raast", label: "Raast" },
  { method: "udhaar", label: "Udhaar" },
];

export function TodaySalesModal({ load, onClose, deviceCode }: { load: () => Promise<TodaySales>; onClose: () => void; deviceCode?: string }) {
  const [sales, setSales] = useState<TodaySales | null>(null);
  const [error, setError] = useState<string | null>(null);
  const t = useT();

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

  useEscape(true, onClose);

  return (
    <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(onClose)}>
      <div role="dialog" aria-label={t("Today's sales")} style={{ width: 460, background: "#FFFFFF", borderRadius: 18, padding: 24, display: "flex", flexDirection: "column", gap: 16, boxShadow: "0 30px 70px rgba(0,0,0,.22)" }}>
        <div style={{ display: "flex", alignItems: "flex-start", gap: 12 }}>
          <div style={{ flex: 1, display: "flex", flexDirection: "column", gap: 3 }}>
            <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Today's sales")}</span>
            <span style={{ fontSize: 13, color: "#6B7187" }}>
              {deviceCode ? `${t("Counter {code}", { code: deviceCode })} · ` : ""}
              {dateLabel(sales?.business_date ?? localYmd(), t)} · {t("bills made on this counter")}
            </span>
          </div>
          <button type="button" onClick={onClose} aria-label={t("Close")} style={{ width: 34, height: 34, border: 0, borderRadius: 9, background: "#F3F4F8", color: "#6B7187", fontSize: 18 }}>
            ×
          </button>
        </div>
        {sales && (
          <>
            <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 10 }}>
              <div style={{ padding: 14, borderRadius: 14, background: "#F1EDFF", display: "flex", flexDirection: "column", gap: 2 }}>
                <span style={{ fontSize: 12, color: "#4B3A99" }}>{t("Sales")}</span>
                <span style={{ fontSize: 22, fontWeight: 600, color: "#3B2A8C" }}>{rupees(BigInt(sales.total_paisa))}</span>
              </div>
              <div style={{ padding: 14, borderRadius: 14, background: "#E3F8FC", display: "flex", flexDirection: "column", gap: 2 }}>
                <span style={{ fontSize: 12, color: "#0B6F82" }}>{t("Bills")}</span>
                <span style={{ fontSize: 22, fontWeight: 600, color: "#075E6E" }}>{sales.bill_count}</span>
              </div>
            </div>
            <div style={{ display: "flex", flexDirection: "column" }}>
              {ROWS.map((r) => (
                <div key={r.method} style={{ display: "flex", justifyContent: "space-between", padding: "9px 0", borderBottom: "1px solid #F0F1F6", fontSize: 14 }}>
                  <span style={{ color: "#4A5068" }}>{t(r.label)}</span>
                  <span style={{ fontWeight: 500 }}>{rupees(BigInt(sales.tenders.find((t) => t.method === r.method)?.amount_paisa ?? 0))}</span>
                </div>
              ))}
              <div data-testid="today-refunds" style={{ display: "flex", justifyContent: "space-between", padding: "9px 0", fontSize: 14 }}>
                <span style={{ color: "#4A5068" }}>{t("Refunds")}</span>
                <span style={{ fontWeight: 500, color: "#9A4A0A" }}>− {rupees(BigInt(sales.refund_paisa ?? 0))}</span>
              </div>
            </div>
            <span style={{ fontSize: 12, color: "#8A90A6" }}>{t("Cash in the drawer is counted when the shift closes, on the Shift screen.")}</span>
          </>
        )}
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
      </div>
    </div>
  );
}
