// Substitutes by salt (SAF-3; Q-249 to Q-251): the other brands of the same verified medicine, and the
// qualified person's confirmation of the one chosen. The shell checks the role, the PIN and the
// pair of products again; nothing goes on the bill before it returns a confirmation.
import { useEffect, useState } from "react";
import type { ApprovalUser } from "./ApprovalDialog";
import { backdropClose, useEscape } from "./dismiss";
import { useT } from "./i18n";
import { displayName } from "./LockScreen";
import { card, input, labelled, overlay, pinRefusal, primary, quiet } from "./prescription";

/** Another brand of the same medicine, as the shell lists it; `stock` null when it is not counted. */
export type Substitute = { product_id: number; name: string; stock: number | null };

export function SubstitutesDialog({
  requested,
  signedInUserId,
  priceOf,
  substitutes,
  cashiers,
  confirmSubstitute,
  onConfirmed,
  onClose,
}: {
  /** The brand asked for. */
  requested: { id: number; name: string; salt: string | null };
  signedInUserId?: number;
  /** The price and pack of a product, as text. */
  priceOf: (productId: number) => string;
  substitutes: (productId: number) => Promise<Substitute[]>;
  cashiers: () => Promise<ApprovalUser[]>;
  confirmSubstitute: (requestedProductId: number, productId: number, userId: number, pin: string | null) => Promise<string>;
  onConfirmed: (productId: number, confirmation: string) => void;
  onClose: () => void;
}) {
  const t = useT();
  const [found, setFound] = useState<Substitute[] | null>(null);
  const [qps, setQps] = useState<ApprovalUser[]>([]);
  const [chosen, setChosen] = useState<Substitute | null>(null);
  const [userId, setUserId] = useState<number | null>(null);
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useEscape(true, onClose);

  useEffect(() => {
    let live = true;
    Promise.all([substitutes(requested.id), cashiers()]).then(
      ([list, users]) => {
        if (!live) return;
        const qualified = users.filter((u) => u.role === "qp");
        setFound(list);
        setQps(qualified);
        setUserId(qualified[0]?.user_id ?? null);
      },
      (e: unknown) => live && setError(pinRefusal(e, t)),
    );
    return () => {
      live = false;
    };
    // Read once, when the dialog opens.
  }, []);

  // The QP signed in at the counter confirms with one tap (Q-251).
  const signedIn = qps.find((u) => u.user_id === signedInUserId);

  async function confirm() {
    const user = signedIn?.user_id ?? userId;
    if (busy || chosen === null || user === null) return;
    if (!signedIn && !/^[0-9]{4,6}$/.test(pin)) {
      setError(t("Enter the PIN, 4 to 6 digits."));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const confirmation = await confirmSubstitute(requested.id, chosen.product_id, user, signedIn ? null : pin);
      onConfirmed(chosen.product_id, confirmation);
    } catch (e) {
      setPin("");
      setError(pinRefusal(e, t));
      setBusy(false);
    }
  }

  const stockText = (s: Substitute) => (s.stock === null ? t("Stock not known") : s.stock > 0 ? t("{n} in stock", { n: s.stock }) : t("None in stock"));

  return (
    <div style={overlay} {...backdropClose(onClose)}>
      <div role="dialog" aria-label={t("Substitutes for {name}", { name: requested.name })} style={card}>
        <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Substitutes for {name}", { name: requested.name })}</span>
        {requested.salt !== null && <span style={{ fontSize: 14, fontWeight: 500 }}>{requested.salt}</span>}
        <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Same ingredients, strength and form. A qualified person must confirm.")}</span>
        <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
          {found?.map((s) => (
            <button
              key={s.product_id}
              type="button"
              aria-pressed={chosen?.product_id === s.product_id}
              onClick={() => {
                setChosen(s);
                setError(null);
              }}
              style={{ display: "flex", alignItems: "center", gap: 10, padding: "10px 12px", borderRadius: 10, border: `1.5px solid ${chosen?.product_id === s.product_id ? "#6D4AFF" : "#ECEEF4"}`, background: chosen?.product_id === s.product_id ? "#FAF8FF" : "#FFFFFF", color: "#1E2235", textAlign: "start", fontSize: 14 }}
            >
              <span style={{ flex: 1, fontWeight: 600 }}>{s.name}</span>
              <span style={{ fontSize: 13, color: "#4A5068" }}>{priceOf(s.product_id)}</span>
              <span style={{ fontSize: 13, color: s.stock !== null && s.stock > 0 ? "#0E8A5F" : "#8A90A6" }}>{stockText(s)}</span>
            </button>
          ))}
          {found === null && error === null && <span role="status" style={{ fontSize: 13, color: "#6B7187" }}>{t("Looking for other brands…")}</span>}
          {found?.length === 0 && <span style={{ fontSize: 13, color: "#6B7187" }}>{t("No other brand of this medicine.")}</span>}
        </div>
        {chosen !== null && qps.length === 0 && (
          <span role="alert" style={{ fontSize: 13, color: "#D6334F" }}>
            {t("No qualified person can sign in at this counter, so no substitute can be sold. The owner adds one under Users.")}
          </span>
        )}
        {chosen !== null && qps.length > 0 && (
          <>
            <span style={{ fontSize: 14, fontWeight: 600 }}>{t("Sell {name} in place of {requested}?", { name: chosen.name, requested: requested.name })}</span>
            {!signedIn && (
              <>
                <span style={{ fontSize: 13, color: "#6B7187" }}>{t("The qualified person picks their name and types their own PIN. You stay signed in.")}</span>
                <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 1fr) minmax(0, 1fr)", gap: 8 }}>
                  <label style={labelled}>
                    {t("Qualified person")}
                    <select value={userId ?? ""} onChange={(e) => setUserId(Number(e.target.value))} style={input}>
                      {qps.map((u) => (
                        <option key={u.user_id} value={u.user_id}>
                          {displayName(u.name)}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label style={labelled}>
                    {t("PIN")}
                    <input
                      type="password"
                      inputMode="numeric"
                      autoComplete="off"
                      maxLength={6}
                      value={pin}
                      onChange={(e) => setPin(e.target.value.replace(/\D/g, ""))}
                      onKeyDown={(e) => {
                        if (e.key === "Enter") void confirm();
                      }}
                      style={{ ...input, letterSpacing: 6 }}
                    />
                  </label>
                </div>
              </>
            )}
          </>
        )}
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
        <div style={{ display: "flex", gap: 10, justifyContent: "flex-end" }}>
          <button type="button" onClick={onClose} style={quiet}>
            {t("Cancel")}
          </button>
          {chosen !== null && qps.length > 0 && (
            <button type="button" onClick={() => void confirm()} disabled={busy} style={primary}>
              {busy ? t("Checking…") : t("Confirm")}
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
