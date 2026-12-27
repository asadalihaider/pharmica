// A month calendar for picking a range of business dates (Bills screen custom range; owner testing
// slice 12, 2026-12-15). The first day clicked is one end, the second the other, in either order;
// then the range is handed back. Days after `max` cannot be picked. Dates are YYYY-MM-DD.
import { type CSSProperties, useState } from "react";
import { useEscape } from "./dismiss";
import { dateLabel } from "./format";
import { useT } from "./i18n";

const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
const WEEKDAYS = ["Mo", "Tu", "We", "Th", "Fr", "Sa", "Su"];

function ymd(year: number, month: number, day: number): string {
  return `${year}-${String(month + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
}

export function DateRangePicker({
  from,
  to,
  max,
  onPick,
  onClose,
}: {
  from: string | null;
  to: string | null;
  /** The last day that can be picked: today's business date. */
  max: string;
  onPick: (from: string, to: string) => void;
  onClose: () => void;
}) {
  const t = useT();
  const start = from ?? max;
  const [year, setYear] = useState(Number(start.slice(0, 4)));
  const [month, setMonth] = useState(Number(start.slice(5, 7)) - 1);
  const [first, setFirst] = useState<string | null>(null);
  const [hover, setHover] = useState<string | null>(null);
  useEscape(true, onClose);

  function shift(by: number) {
    const m = month + by;
    setYear(year + Math.floor(m / 12));
    setMonth(((m % 12) + 12) % 12);
  }

  function pick(date: string) {
    if (first === null) {
      setFirst(date);
      return;
    }
    onPick(first <= date ? first : date, first <= date ? date : first);
  }

  // What is shown as chosen: the range being picked, else the current one.
  const end = first !== null ? (hover ?? first) : null;
  const lo = first !== null ? (first <= end! ? first : end!) : from;
  const hi = first !== null ? (first <= end! ? end! : first) : to;

  const lead = (new Date(Date.UTC(year, month, 1)).getUTCDay() + 6) % 7;
  const days = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
  const cells: (string | null)[] = [...Array<null>(lead).fill(null), ...Array.from({ length: days }, (_, i) => ymd(year, month, i + 1))];
  const nextDisabled = ymd(year, month, days) >= max;

  const arrow: CSSProperties = { width: 32, height: 32, border: 0, borderRadius: 8, background: "#F3F4F8", color: "#4A5068", fontSize: 16 };

  return (
    <div
      role="dialog"
      aria-label={t("Pick dates")}
      style={{ position: "absolute", top: "calc(100% + 8px)", right: 0, zIndex: 30, width: 300, background: "#FFFFFF", border: "1px solid #ECEEF4", borderRadius: 16, padding: 14, boxShadow: "0 16px 40px rgba(30,34,53,.18)", display: "flex", flexDirection: "column", gap: 10 }}
    >
      <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
        <button type="button" aria-label={t("Previous month")} onClick={() => shift(-1)} style={arrow}>
          ‹
        </button>
        <span style={{ flex: 1, textAlign: "center", fontSize: 14, fontWeight: 600 }}>
          {t(MONTHS[month])} {year}
        </span>
        <button type="button" aria-label={t("Next month")} onClick={() => shift(1)} disabled={nextDisabled} style={{ ...arrow, opacity: nextDisabled ? 0.4 : 1 }}>
          ›
        </button>
      </div>
      <div style={{ display: "grid", gridTemplateColumns: "repeat(7, 1fr)", gap: 2, fontSize: 13 }}>
        {WEEKDAYS.map((w) => (
          <span key={w} style={{ textAlign: "center", fontSize: 11, fontWeight: 600, color: "#8A90A6", padding: "4px 0" }}>
            {t(w)}
          </span>
        ))}
        {cells.map((date, i) => {
          if (date === null) return <span key={`blank-${i}`} />;
          const disabled = date > max;
          const edge = date === lo || date === hi;
          const inside = lo !== null && hi !== null && date > lo && date < hi;
          return (
            <button
              key={date}
              type="button"
              aria-label={dateLabel(date, t)}
              disabled={disabled}
              onClick={() => pick(date)}
              onMouseEnter={() => setHover(date)}
              style={{
                height: 34,
                border: 0,
                borderRadius: 8,
                fontSize: 13,
                fontWeight: edge ? 600 : 400,
                background: edge ? "#6D4AFF" : inside ? "#F1EDFF" : "transparent",
                color: edge ? "#FFFFFF" : disabled ? "#C5C9D6" : date === max ? "#5536E0" : "#1E2235",
              }}
            >
              {Number(date.slice(8))}
            </button>
          );
        })}
      </div>
      <span style={{ fontSize: 12, color: "#8A90A6" }}>{first === null ? t("Pick the first day.") : t("Now pick the last day.")}</span>
      <span style={{ fontSize: 12, color: "#8A90A6" }}>{t("This counter keeps its synced bills for 14 days.")}</span>
    </div>
  );
}
