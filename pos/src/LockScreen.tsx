// The lock screen (slice 7; SYN-7, Q-079, Q-085), laid out as docs/design/pos/Lock.dc.html (slice
// 9; Q-139, Q-144). The shell opens locked, and after 5 minutes without input it locks the POS;
// the sale in progress stays on the sale screen underneath. A cashier picks their card and
// unlocks with their PIN, checked offline by the shell, which also makes them wait after repeated
// wrong PINs. The PIN shows as six round dots drawn over one real PIN field, so typing, paste
// and the number pad share one value.
import { type CSSProperties, useEffect, useRef, useState } from "react";
import { ERROR_TOAST_MS } from "./fieldError";
import { ROLE_LABELS } from "./format";
import { useT } from "./i18n";
import { photoSrc } from "./photo";

/** role (Q-088): owner, manager, qp or cashier; photo: base64url or null (PRM-1, Q-131). */
export type CashierItem = { user_id: number; name: string; role?: string; photo?: string | null };

export type LockApi = {
  cashiers(): Promise<CashierItem[]>;
  unlock(user_id: number, pin: string): Promise<void>;
};

/**
 * The name to show. A user with no display name yet comes as their email: the part before "@",
 * tidied up. A display name (PRM-1, Q-131) shows as the user wrote it.
 */
export function displayName(name: string): string {
  if (!name.includes("@")) return name.trim();
  const local = name.split("@")[0].replace(/[._-]+/g, " ").trim();
  const words = (local || name).split(/\s+/).map((w) => w.charAt(0).toUpperCase() + w.slice(1));
  return words.join(" ");
}

export function lockInitials(name: string): string {
  const parts = displayName(name).split(" ");
  const letters = parts.length > 1 ? parts[0][0] + parts[1][0] : parts[0].slice(0, 2);
  return letters.toUpperCase();
}

/** The longest PIN (4 to 6 digits, Q-079). */
const MAX_PIN = 6;

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

// Labels and aria names are English keys of the i18n table (digits stay as they are).
const KEYS: { label: string; aria: string; size: number; value: string }[] = [
  ...["1", "2", "3", "4", "5", "6", "7", "8", "9"].map((d) => ({ label: d, aria: d, size: 22, value: d })),
  { label: "Clear", aria: "Clear", size: 14, value: "clear" },
  { label: "0", aria: "0", size: 22, value: "0" },
  { label: "Back", aria: "Delete last digit", size: 14, value: "back" },
];

function personStyle(selected: boolean): CSSProperties {
  return {
    width: "100%",
    display: "flex",
    alignItems: "center",
    gap: 14,
    minHeight: 64,
    padding: "10px 14px",
    borderRadius: 14,
    boxSizing: "border-box",
    ...(selected
      ? { border: 0, background: "#FFFFFF", color: "#1E2235", boxShadow: "0 8px 20px rgba(30,20,90,.25)" }
      : { border: "1px solid rgba(255,255,255,.28)", background: "rgba(255,255,255,.08)", color: "#FFFFFF" }),
  };
}

export function LockScreen({
  api,
  onUnlocked,
  branchCode,
  deviceCode,
  storeName,
  footer,
}: {
  api: LockApi;
  onUnlocked: () => void;
  /** The counter's branch and device codes, for "Branch B1 · Counter W1". */
  branchCode?: string;
  deviceCode?: string;
  /** The store's name from the last sync (Q-146); "PharmicaPro" until one has synced. */
  storeName?: string | null;
  /** The footer line, e.g. "Synced 11:42 · licence valid". */
  footer?: string;
}) {
  const [cashiers, setCashiers] = useState<CashierItem[]>([]);
  const [userId, setUserId] = useState("");
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // A refused PIN marks the PIN field until it is typed in again (LOC-2).
  const [pinRefused, setPinRefused] = useState(false);
  const pinRef = useRef<HTMLInputElement>(null);
  // Set at once, so a 6th digit and a click on Unlock never send the PIN twice.
  const checking = useRef(false);
  const t = useT();

  // An error hides by itself (LOC-2).
  useEffect(() => {
    if (error === null) return;
    const timer = setTimeout(() => setError(null), ERROR_TOAST_MS);
    return () => clearTimeout(timer);
  }, [error]);

  useEffect(() => {
    if (pinRefused) pinRef.current?.focus();
  }, [pinRefused]);

  function pinEdited() {
    if (!pinRefused) return;
    setPinRefused(false);
    setError(null);
  }

  useEffect(() => {
    let live = true;
    api.cashiers().then(
      (list) => {
        if (!live) return;
        setCashiers(list);
        if (list.length > 0) setUserId((current) => current || String(list[0].user_id));
      },
      (e: unknown) => live && setError(message(e)),
    );
    return () => {
      live = false;
    };
  }, [api]);

  function press(value: string) {
    pinEdited();
    if (value === "clear") setPin("");
    else if (value === "back") setPin((p) => p.slice(0, -1));
    else if (pin.length < MAX_PIN) typed(pin + value);
    pinRef.current?.focus();
  }

  /** A new PIN as typed; the 6th digit, the longest PIN, tries to unlock at once (Q-161). */
  function typed(next: string) {
    setPin(next);
    if (next.length === MAX_PIN) void unlock(next);
  }

  async function unlock(entered: string = pin) {
    if (checking.current || userId === "") return;
    checking.current = true;
    setBusy(true);
    setError(null);
    try {
      // The PIN goes exactly as typed: a leading 0 matters.
      await api.unlock(Number(userId), entered);
      setPin("");
      onUnlocked();
    } catch (e) {
      setPin("");
      setError(t("Not unlocked: {error}", { error: message(e) }));
      setPinRefused(true);
      pinRef.current?.focus();
    } finally {
      checking.current = false;
      setBusy(false);
    }
  }

  const selected = cashiers.find((c) => String(c.user_id) === userId);
  const place = [branchCode ? t("Branch {code}", { code: branchCode }) : null, deviceCode ? t("Counter {code}", { code: deviceCode }) : null].filter(Boolean).join(" · ");

  return (
    <main style={{ width: "100%", minWidth: 1280, height: "100vh", minHeight: 720, boxSizing: "border-box", display: "flex", color: "#1E2235", background: "#F6F7FB" }}>
      <div style={{ width: 560, flex: "none", boxSizing: "border-box", background: "linear-gradient(160deg, #7B5CFF 0%, #5536E0 100%)", color: "#FFFFFF", padding: "40px 44px", display: "flex", flexDirection: "column", gap: 22, overflow: "hidden" }}>
        <div style={{ display: "flex", alignItems: "center", gap: 12 }}>
          <span style={{ width: 44, height: 44, borderRadius: 12, background: "#FFFFFF", display: "flex", alignItems: "center", justifyContent: "center" }}>
            <svg width="20" height="20" viewBox="0 0 18 18" aria-hidden="true">
              <path d="M6 0h6v6h6v6h-6v6H6v-6H0V6h6z" fill="#6D4AFF" />
            </svg>
          </span>
          <div style={{ display: "flex", flexDirection: "column" }}>
            <span style={{ fontSize: 18, fontWeight: 600 }}>{storeName || "PharmicaPro"}</span>
            {place !== "" && <span style={{ fontSize: 13, color: "#E2DAFF" }}>{place}</span>}
          </div>
        </div>
        <div style={{ display: "flex", flexDirection: "column", gap: 6, marginTop: 18 }}>
          <h1 style={{ margin: 0, fontSize: 34, fontWeight: 600, letterSpacing: "-0.5px" }}>{t("Who's at the counter?")}</h1>
          <span style={{ fontSize: 15, color: "#E2DAFF" }}>{t("Choose your name, then enter your PIN.")}</span>
        </div>
        <div role="group" aria-label={t("Staff at the counter")} style={{ display: "flex", flexDirection: "column", gap: 8, minHeight: 0, overflowY: "auto" }}>
          {cashiers.map((c) => {
            const sel = String(c.user_id) === userId;
            return (
              <button
                key={c.user_id}
                type="button"
                aria-pressed={sel}
                onClick={() => {
                  setUserId(String(c.user_id));
                  setPin("");
                  setError(null);
                  setPinRefused(false);
                  pinRef.current?.focus();
                }}
                style={personStyle(sel)}
              >
                <span style={{ width: 42, height: 42, flex: "none", borderRadius: "50%", background: sel ? "#6D4AFF" : "rgba(255,255,255,.18)", color: "#FFFFFF", fontSize: 14, fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center", overflow: "hidden" }}>
                  {c.photo ? <img src={photoSrc(c.photo)} alt="" style={{ width: "100%", height: "100%", objectFit: "cover" }} /> : lockInitials(c.name)}
                </span>
                <span style={{ flex: 1, display: "flex", flexDirection: "column", textAlign: "start" }}>
                  <span style={{ fontSize: 16, fontWeight: 500 }}>{displayName(c.name)}</span>
                  <span style={{ fontSize: 13, opacity: 0.75 }}>{c.role ? t(ROLE_LABELS[c.role] ?? c.role) : ""}</span>
                </span>
              </button>
            );
          })}
        </div>
        <div style={{ flex: 1 }} />
        {footer && (
          <div style={{ display: "flex", alignItems: "center", gap: 8, fontSize: 13, color: "#E2DAFF" }}>
            <span style={{ width: 7, height: 7, borderRadius: "50%", background: "#7CF0BE" }} />
            {footer}
          </div>
        )}
      </div>

      <div style={{ flex: 1, display: "flex", alignItems: "center", justifyContent: "center" }}>
        <div style={{ width: 400, boxSizing: "border-box", background: "#FFFFFF", borderRadius: 22, border: "1px solid #ECEEF4", boxShadow: "0 20px 50px rgba(15,27,45,.08)", padding: 32, display: "flex", flexDirection: "column", alignItems: "center", gap: 22 }}>
          <div style={{ display: "flex", flexDirection: "column", alignItems: "center", gap: 10 }}>
            <span style={{ width: 64, height: 64, borderRadius: "50%", background: "#F1EDFF", color: "#6D4AFF", fontSize: 20, fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center", overflow: "hidden" }}>
              {selected?.photo ? <img src={photoSrc(selected.photo)} alt="" style={{ width: "100%", height: "100%", objectFit: "cover" }} /> : selected ? lockInitials(selected.name) : ""}
            </span>
            <span style={{ fontSize: 20, fontWeight: 600 }}>{selected ? displayName(selected.name) : t("Locked")}</span>
            <span style={{ fontSize: 14, color: "#6B7187" }}>{t("Enter your PIN")}</span>
          </div>
          <label className="sr-only">
            {t("Cashier")}
            <select value={userId} onChange={(e) => setUserId(e.target.value)}>
              {cashiers.map((c) => (
                <option key={c.user_id} value={String(c.user_id)}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          {/* Six round dots that fill in violet as digits are entered (Q-144), over one real field. */}
          <label style={{ position: "relative", display: "flex", gap: 14, padding: "4px 8px", cursor: "text" }}>
            <span className="sr-only">{t("PIN")}</span>
            {[0, 1, 2, 3, 4, 5].map((i) => (
              <span key={i} aria-hidden="true" style={{ width: 16, height: 16, borderRadius: "50%", background: i < pin.length ? "#6D4AFF" : "transparent", boxShadow: `inset 0 0 0 2px ${pinRefused ? "#D6334F" : "#6D4AFF"}` }} />
            ))}
            <input
              ref={pinRef}
              aria-invalid={pinRefused ? true : undefined}
              aria-describedby={pinRefused ? "pin-error" : undefined}
              type="password"
              inputMode="numeric"
              autoComplete="off"
              autoFocus
              maxLength={MAX_PIN}
              value={pin}
              onChange={(e) => {
                pinEdited();
                typed(e.target.value.replace(/\D/g, "").slice(0, MAX_PIN));
              }}
              onKeyDown={(e) => {
                if (e.key === "Enter") void unlock();
              }}
              style={{ position: "absolute", inset: 0, width: "100%", height: "100%", padding: 0, margin: 0, opacity: 0, border: 0, background: "transparent", color: "transparent", caretColor: "transparent", cursor: "text" }}
            />
          </label>
          {pinRefused && (
            <span id="pin-error" className="field-error">
              {t("Check the PIN and enter it again.")}
            </span>
          )}
          <div style={{ display: "grid", gridTemplateColumns: "repeat(3, minmax(0, 1fr))", gap: 10, width: "100%" }}>
            {KEYS.map((k) => (
              <button key={k.value} type="button" aria-label={/^\d$/.test(k.aria) ? k.aria : t(k.aria)} onClick={() => press(k.value)} style={{ height: 60, borderRadius: 14, border: 0, background: "#F6F7FB", fontSize: k.size, fontWeight: 500 }}>
                {/^\d$/.test(k.label) ? k.label : t(k.label)}
              </button>
            ))}
          </div>
          <button
            type="button"
            onClick={() => void unlock()}
            disabled={busy}
            aria-busy={busy}
            style={{ width: "100%", height: 56, display: "flex", alignItems: "center", justifyContent: "center", gap: 10, borderRadius: 14, border: 0, background: busy ? "#8B72FF" : "#6D4AFF", boxShadow: "0 8px 18px rgba(109,74,255,.35)", color: "#FFFFFF", fontSize: 17, fontWeight: 600 }}
          >
            {busy && <span data-testid="unlock-spinner" className="spinner" aria-hidden="true" />}
            {busy ? t("Unlocking…") : t("Unlock")}
          </button>
          {error && (
            <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F", textAlign: "center" }}>
              {error}
            </p>
          )}
        </div>
      </div>
    </main>
  );
}
