// My profile (docs/design/pos/Main.dc.html; PRM-1 own name and photo only; Q-131, Q-149): the
// signed-in user changes their display name and photo. The photo is cropped to its centre square
// and compressed to at most 200 KB before it is sent. Save opens the six-dot PIN pad; only then the
// shell sends the change, online only, checked with that PIN on the server. Role and PIN are
// changed in the back office, never here.
import { type CSSProperties, useRef, useState } from "react";
import { backdropClose, useEscape } from "./dismiss";
import { initialsOf } from "./format";
import { type Translate, useT } from "./i18n";
import type { CashierItem } from "./LockScreen";
import { photoFromFile, photoSrc, toBase64Url } from "./photo";

/** The longest display name (users.name, Q-131). */
const MAX_NAME = 80;

export type ProfileSave = (name: string, photo: string | null, pin: string) => Promise<CashierItem>;

/** The shell's refusal in words the cashier can act on. */
function refusal(e: unknown, t: Translate): string {
  const text = e instanceof Error ? e.message : String(e);
  if (text.includes("wrong_pin")) return t("That PIN is not right. Check it and try again.");
  if (text.includes("too_many_attempts")) return t("Too many wrong PINs. Wait 15 minutes, then try again.");
  if (text.includes("server unreachable")) return t("Saving your profile needs an internet connection. Try again when the counter is online.");
  if (text.includes("name_invalid")) return t("Enter a display name of 1 to 80 characters.");
  if (text.includes("photo_")) return t("That photo cannot be used. Pick a JPG or PNG picture.");
  if (text.includes("locked")) return t("The counter is locked. Unlock it and try again.");
  return t("Not saved: {error}", { error: text });
}

const outline: CSSProperties = {
  height: 44,
  padding: "0 18px",
  border: "1px solid #E3E6EF",
  borderRadius: 12,
  background: "#FFFFFF",
  fontSize: 14,
  fontWeight: 500,
};

export function ProfileDialog({
  name,
  photo,
  onClose,
  save,
  onSaved,
}: {
  /** The display name now. */
  name: string;
  /** The photo now, base64url, or null. */
  photo: string | null;
  onClose: () => void;
  save: ProfileSave;
  onSaved: (cashier: CashierItem) => void;
}) {
  const t = useT();
  const [nameDraft, setNameDraft] = useState(name);
  const [photoDraft, setPhotoDraft] = useState<string | null>(photo);
  const [askPin, setAskPin] = useState(false);
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const pinRef = useRef<HTMLInputElement>(null);

  useEscape(true, onClose);

  async function pickPhoto(file: File | undefined) {
    if (!file) return;
    setError(null);
    if (!["image/jpeg", "image/png"].includes(file.type)) {
      setError(t("That photo cannot be used. Pick a JPG or PNG picture."));
      return;
    }
    try {
      setPhotoDraft(toBase64Url(await photoFromFile(file)));
    } catch {
      setError(t("That photo cannot be made small enough. Pick another picture."));
    }
  }

  async function submit() {
    if (busy) return;
    const trimmed = nameDraft.trim();
    if (trimmed === "" || trimmed.length > MAX_NAME) {
      setError(t("Enter a display name of 1 to 80 characters."));
      return;
    }
    // Save opens the PIN pad first; nothing is sent before the PIN (Q-149).
    if (!askPin) {
      setError(null);
      setAskPin(true);
      return;
    }
    if (!/^[0-9]{4,6}$/.test(pin)) {
      setError(t("Enter your PIN, 4 to 6 digits."));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const saved = await save(trimmed, photoDraft, pin);
      onSaved(saved);
    } catch (e) {
      setPin("");
      setError(refusal(e, t));
      pinRef.current?.focus();
    } finally {
      setBusy(false);
    }
  }

  return (
    <div style={{ position: "fixed", inset: 0, zIndex: 40, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(onClose)}>
      <div role="dialog" aria-label={t("My profile")} style={{ width: 440, background: "#FFFFFF", borderRadius: 18, padding: 22, display: "flex", flexDirection: "column", gap: 14, boxShadow: "0 30px 70px rgba(0,0,0,.22)" }}>
        <div style={{ display: "flex", alignItems: "center" }}>
          <span style={{ flex: 1, fontSize: 18, fontWeight: 600 }}>{t("My profile")}</span>
          <button type="button" onClick={onClose} aria-label={t("Close")} style={{ width: 34, height: 34, border: 0, borderRadius: 9, background: "#F3F4F8", color: "#6B7187", fontSize: 18 }}>
            ×
          </button>
        </div>
        <div style={{ display: "flex", alignItems: "center", gap: 16 }}>
          <span style={{ width: 72, height: 72, flex: "none", borderRadius: "50%", background: "linear-gradient(135deg, #8B6CFF, #5B3FE0)", color: "#FFFFFF", fontSize: 24, fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center", overflow: "hidden" }}>
            {photoDraft ? <img src={photoSrc(photoDraft)} alt="" style={{ width: "100%", height: "100%", objectFit: "cover" }} /> : initialsOf(nameDraft)}
          </span>
          <div style={{ display: "flex", flexDirection: "column", gap: 6, alignItems: "flex-start" }}>
            <button
              type="button"
              onClick={() => {
                setError(null);
                if (photoDraft) setPhotoDraft(null);
                else fileRef.current?.click();
              }}
              style={{ height: 36, padding: "0 14px", border: "1px solid #E3E6EF", borderRadius: 10, background: "#FFFFFF", fontSize: 13, fontWeight: 500 }}
            >
              {photoDraft ? t("Remove photo") : t("Upload photo")}
            </button>
            <span style={{ fontSize: 12, color: "#8A90A6" }}>{t("JPG or PNG, shown on every counter")}</span>
            <input
              ref={fileRef}
              type="file"
              accept="image/jpeg,image/png"
              hidden
              tabIndex={-1}
              onChange={(e) => {
                void pickPhoto(e.target.files?.[0]);
                e.target.value = "";
              }}
            />
          </div>
        </div>
        <label htmlFor="myname" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
          {t("Display name")}
        </label>
        <input
          id="myname"
          value={nameDraft}
          maxLength={MAX_NAME}
          onChange={(e) => setNameDraft(e.target.value)}
          style={{ height: 44, boxSizing: "border-box", marginTop: -8, border: "1px solid #E3E6EF", borderRadius: 10, padding: "0 12px", fontSize: 15 }}
        />
        <div style={{ padding: "10px 12px", borderRadius: 10, background: "#F8F8FC", fontSize: 12, color: "#6B7187" }}>{t("Your role and PIN are set by the owner or manager in the back office.")}</div>
        {askPin && (
          <div style={{ display: "flex", flexDirection: "column", alignItems: "center", gap: 10, padding: "12px 0 4px", borderTop: "1px solid #F0F1F6" }}>
            <span style={{ fontSize: 14, color: "#6B7187" }}>{t("Enter your PIN to save")}</span>
            {/* Six round dots over one real PIN field, as on the lock screen (Q-149). */}
            <label style={{ position: "relative", display: "flex", gap: 14, padding: "4px 8px", cursor: "text" }}>
              <span className="sr-only">{t("PIN")}</span>
              {[0, 1, 2, 3, 4, 5].map((i) => (
                <span key={i} aria-hidden="true" style={{ width: 16, height: 16, borderRadius: "50%", background: i < pin.length ? "#6D4AFF" : "transparent", boxShadow: "inset 0 0 0 2px #6D4AFF" }} />
              ))}
              <input
                ref={pinRef}
                type="password"
                inputMode="numeric"
                autoComplete="off"
                autoFocus
                maxLength={6}
                value={pin}
                onChange={(e) => setPin(e.target.value.replace(/\D/g, ""))}
                onKeyDown={(e) => {
                  if (e.key === "Enter") void submit();
                }}
                style={{ position: "absolute", inset: 0, width: "100%", height: "100%", padding: 0, margin: 0, opacity: 0, border: 0, background: "transparent", color: "transparent", caretColor: "transparent", cursor: "text" }}
              />
            </label>
          </div>
        )}
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
        <div style={{ display: "flex", justifyContent: "flex-end", gap: 8 }}>
          <button type="button" onClick={onClose} style={outline}>
            {t("Cancel")}
          </button>
          <button type="button" onClick={() => void submit()} disabled={busy} style={{ height: 44, padding: "0 22px", border: 0, borderRadius: 12, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
            {busy ? t("Saving…") : t("Save")}
          </button>
        </div>
      </div>
    </div>
  );
}
