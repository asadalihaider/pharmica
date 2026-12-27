// What the counter captures before a sale (RX-1, RX-4, SAF-4, PRM-3; Q-234 to Q-239): the
// prescription dialog and who dispensed. The shell checks all of it again and builds what is sent.
// Patient details stay in the open bill's memory only and are never shown outside the dialog (SAF-5).
import { type CSSProperties, useEffect, useState } from "react";
import type { ApprovalUser } from "./ApprovalDialog";
import { backdropClose, useEscape } from "./dismiss";
import { useFieldFault } from "./fieldError";
import { type Translate, useT } from "./i18n";
import { plainError } from "./errors";
import { displayName } from "./LockScreen";

/** The shell's PrescriptionInput; a field the bill does not need stays empty. */
export type Prescription = {
  prescriber_name: string;
  registration_number: string;
  prescription_number: string;
  patient_name: string;
  patient_address: string;
  directions: string;
  original_reference: string;
};

type Field = keyof Prescription;

export const NO_PRESCRIPTION: Prescription = {
  prescriber_name: "",
  registration_number: "",
  prescription_number: "",
  patient_name: "",
  patient_address: "",
  directions: "",
  original_reference: "",
};

/** A prescriber the store has recorded before (RX-4, Q-237). */
export type Prescriber = { name: string; registration_number: string };

/** What the lines a prescription is for need: the reference, a controlled line's full record, or both. */
export type PrescriptionNeeds = { reference: boolean; fullRecord: boolean };

/** Every field in the order shown, with its English label, the refusal when empty, and who needs it. */
const FIELDS: { field: Field; label: string; missing: string; needed: (n: PrescriptionNeeds) => boolean }[] = [
  { field: "prescriber_name", label: "Prescriber", missing: "Enter the prescriber's name.", needed: () => true },
  { field: "registration_number", label: "Registration number", missing: "Enter the prescriber's registration number.", needed: (n) => n.fullRecord },
  { field: "prescription_number", label: "Prescription number or date", missing: "Enter the prescription's number or, if it has none, its date.", needed: (n) => n.reference },
  { field: "patient_name", label: "Patient's name", missing: "Enter the patient's name.", needed: (n) => n.fullRecord },
  { field: "patient_address", label: "Patient's address", missing: "Enter the patient's address.", needed: (n) => n.fullRecord },
  { field: "directions", label: "Directions", missing: "Enter the directions on the prescription.", needed: (n) => n.fullRecord },
  { field: "original_reference", label: "Original prescription (register serial)", missing: "Enter the serial written on the original prescription.", needed: (n) => n.fullRecord },
];

/** The first field still empty that these lines need; null when nothing is missing. */
function missingField(p: Prescription, needs: PrescriptionNeeds) {
  return FIELDS.find((f) => f.needed(needs) && p[f.field].trim() === "") ?? null;
}

export function isComplete(p: Prescription | null | undefined, needs: PrescriptionNeeds): boolean {
  return p != null && missingField(p, needs) === null;
}

const MAX_FIELD = 200;
/** Letters typed before prescribers are searched, and the wait after the last one. */
const SEARCH_LETTERS = 2;
const SEARCH_DEBOUNCE_MS = 150;

export const card: CSSProperties = {
  width: 480,
  maxHeight: "92vh",
  overflow: "auto",
  background: "#FFFFFF",
  borderRadius: 18,
  padding: 22,
  display: "flex",
  flexDirection: "column",
  gap: 10,
  boxShadow: "0 30px 70px rgba(0,0,0,.22)",
};
export const overlay: CSSProperties = { position: "fixed", inset: 0, zIndex: 45, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" };
export const input: CSSProperties = { height: 40, boxSizing: "border-box", border: "1px solid #E3E6EF", borderRadius: 10, padding: "0 12px", fontSize: 15, background: "#FFFFFF", color: "#1E2235" };
export const labelled: CSSProperties = { display: "flex", flexDirection: "column", gap: 4, fontSize: 13, color: "#4A5068" };
export const quiet: CSSProperties = { height: 42, padding: "0 16px", border: "1px solid #E3E6EF", borderRadius: 12, background: "#FFFFFF", fontSize: 14, fontWeight: 500 };
export const primary: CSSProperties = { height: 42, padding: "0 22px", border: 0, borderRadius: 12, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 };

export function PrescriptionDialog({
  medicines,
  needs,
  initial,
  searchPrescribers,
  onSave,
  onRemove,
  onClose,
}: {
  /** The names of the medicines this prescription is for. */
  medicines: string[];
  needs: PrescriptionNeeds;
  initial: Prescription;
  searchPrescribers?: (query: string) => Promise<Prescriber[]>;
  onSave: (p: Prescription) => void;
  /** For a line with its own prescription: go back to the bill's. */
  onRemove?: () => void;
  onClose: () => void;
}) {
  const t = useT();
  const [p, setP] = useState<Prescription>(initial);
  const [found, setFound] = useState<Prescriber[]>([]);
  // Searches only for a name typed here, not one already chosen.
  const [typedName, setTypedName] = useState("");
  const fields = useFieldFault<Field>();
  useEscape(true, onClose);

  useEffect(() => {
    const text = typedName.trim();
    if (text.length < SEARCH_LETTERS || !searchPrescribers) {
      setFound([]);
      return;
    }
    let live = true;
    const timer = setTimeout(() => {
      // Without the list the name is simply typed.
      searchPrescribers(text).then(
        (list) => live && setFound(list),
        () => live && setFound([]),
      );
    }, SEARCH_DEBOUNCE_MS);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [typedName, searchPrescribers]);

  function change(field: Field, value: string) {
    setP((current) => ({ ...current, [field]: value }));
    fields.clear(field);
    if (field === "prescriber_name") setTypedName(value);
  }

  function choose(prescriber: Prescriber) {
    setP((current) => ({ ...current, prescriber_name: prescriber.name, registration_number: prescriber.registration_number }));
    setTypedName("");
    fields.clear();
  }

  function save() {
    const missing = missingField(p, needs);
    if (missing !== null) {
      fields.refuse(missing.field, t(missing.missing));
      return;
    }
    onSave(Object.fromEntries(Object.entries(p).map(([k, v]) => [k, v.trim()])) as Prescription);
  }

  return (
    <div style={overlay} {...backdropClose(onClose)}>
      <div role="dialog" aria-label={t("Prescription")} style={card}>
        <div style={{ display: "flex", flexDirection: "column", gap: 3 }}>
          <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Prescription")}</span>
          <span style={{ fontSize: 13, color: "#6B7187" }}>{t("For {names}", { names: medicines.join(", ") })}</span>
        </div>
        {FIELDS.filter((f) => f.needed(needs)).map(({ field, label }, i) => (
          <div key={field} style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <label style={labelled}>
              {t(label)}
              <input {...fields.marks(field)} autoFocus={i === 0} autoComplete="off" maxLength={MAX_FIELD} value={p[field]} onChange={(e) => change(field, e.target.value)} style={input} />
            </label>
            {fields.message(field)}
            {field === "prescriber_name" && found.length > 0 && (
              <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
                {found.map((d) => (
                  <button key={`${d.name}:${d.registration_number}`} type="button" onClick={() => choose(d)} style={{ display: "flex", gap: 10, padding: "8px 12px", border: "1px solid #ECEEF4", borderRadius: 10, background: "#F8F8FC", fontSize: 14, textAlign: "start" }}>
                    <span style={{ flex: 1, fontWeight: 600 }}>{d.name}</span>
                    <span style={{ color: "#6B7187" }}>{d.registration_number}</span>
                  </button>
                ))}
              </div>
            )}
          </div>
        ))}
        <div style={{ display: "flex", gap: 10, justifyContent: "flex-end", marginTop: 4 }}>
          {onRemove && (
            <button type="button" onClick={onRemove} style={{ border: 0, background: "transparent", padding: 0, marginInlineEnd: "auto", fontSize: 13, color: "#6D4AFF" }}>
              {t("Use the bill's prescription")}
            </button>
          )}
          <button type="button" onClick={onClose} style={quiet}>
            {t("Cancel")}
          </button>
          <button type="button" onClick={save} style={primary}>
            {t("Save")}
          </button>
        </div>
      </div>
    </div>
  );
}

/** The shell's refusal of a user's PIN, in words the cashier can act on. */
export function pinRefusal(e: unknown, t: Translate): string {
  const text = e instanceof Error ? e.message : String(e);
  if (text.includes("too many wrong PINs")) return t("Too many tries. Wait a few minutes, then try again.");
  if (text.includes("wrong cashier or PIN")) return t("Wrong PIN. Check it and try again.");
  if (text.includes("locked")) return t("The counter is locked. Unlock it and try again.");
  return plainError(e, t);
}

/** Another user enters their own PIN to be named as the one who dispensed (PRM-3, Q-238); works offline. */
export function DispenserDialog({
  cashiers,
  confirmDispenser,
  onConfirmed,
  onClose,
}: {
  cashiers: () => Promise<ApprovalUser[]>;
  confirmDispenser: (userId: number, pin: string) => Promise<void>;
  onConfirmed: (user: ApprovalUser) => void;
  onClose: () => void;
}) {
  const t = useT();
  const [users, setUsers] = useState<ApprovalUser[]>([]);
  const [userId, setUserId] = useState<number | null>(null);
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useEscape(true, onClose);

  useEffect(() => {
    let live = true;
    cashiers().then(
      (list) => {
        if (!live) return;
        setUsers(list);
        setUserId((current) => current ?? list[0]?.user_id ?? null);
      },
      (e: unknown) => live && setError(pinRefusal(e, t)),
    );
    return () => {
      live = false;
    };
    // The users are read once, when the dialog opens.
  }, []);

  async function confirm() {
    const user = users.find((u) => u.user_id === userId);
    if (busy || user === undefined) return;
    if (!/^[0-9]{4,6}$/.test(pin)) {
      setError(t("Enter the PIN, 4 to 6 digits."));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await confirmDispenser(user.user_id, pin);
      onConfirmed(user);
    } catch (e) {
      setPin("");
      setError(pinRefusal(e, t));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div style={overlay} {...backdropClose(onClose)}>
      <div role="dialog" aria-label={t("Who dispensed")} style={{ ...card, width: 400 }}>
        <span style={{ fontSize: 18, fontWeight: 600 }}>{t("Who dispensed")}</span>
        <span style={{ fontSize: 13, color: "#6B7187" }}>{t("The person who dispensed picks their name and types their own PIN. You stay signed in.")}</span>
        <label style={labelled}>
          {t("Name")}
          <select value={userId ?? ""} onChange={(e) => setUserId(Number(e.target.value))} style={input}>
            {users.map((u) => (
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
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
        <div style={{ display: "flex", gap: 10, justifyContent: "flex-end" }}>
          <button type="button" onClick={onClose} style={quiet}>
            {t("Cancel")}
          </button>
          <button type="button" onClick={() => void confirm()} disabled={busy} style={primary}>
            {busy ? t("Checking…") : t("Confirm")}
          </button>
        </div>
      </div>
    </div>
  );
}

/** A batch typed from the pack of a controlled medicine that is not on the list (SAF-4, Q-239). */
export function TypedBatch({ today, isRecalled, onUse }: { today: string; isRecalled: (number: string) => boolean; onUse: (number: string, expiry: string) => void }) {
  const t = useT();
  const [number, setNumber] = useState("");
  const [month, setMonth] = useState("");
  const fields = useFieldFault<"number" | "month">();

  function use() {
    const typed = number.trim();
    if (typed === "") return fields.refuse("number", t("Enter the batch number printed on the pack."));
    if (isRecalled(typed)) return fields.refuse("number", t("This batch is recalled. Do not sell it; set the pack aside."));
    const expiry = monthEnd(month);
    if (expiry === null) return fields.refuse("month", t("Enter the expiry as month and year, e.g. 06/2027."));
    if (expiry < today) return fields.refuse("month", t("This batch has expired. Do not sell it."));
    onUse(typed, expiry);
  }

  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
      <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Not in the list? Type it from the pack:")}</span>
      <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 1fr) minmax(0, 1fr) auto", gap: 8, alignItems: "end" }}>
        <label style={labelled}>
          {t("Batch number")}
          <input
            {...fields.marks("number")}
            autoComplete="off"
            maxLength={100}
            value={number}
            onChange={(e) => {
              setNumber(e.target.value);
              fields.clear("number");
            }}
            style={input}
          />
        </label>
        <label style={labelled}>
          {t("Expiry (MM/YYYY)")}
          <input
            {...fields.marks("month")}
            autoComplete="off"
            maxLength={7}
            value={month}
            onChange={(e) => {
              setMonth(e.target.value);
              fields.clear("month");
            }}
            style={input}
          />
        </label>
        <button type="button" onClick={use} style={{ ...primary, height: 40, padding: "0 14px" }}>
          {t("Use this batch")}
        </button>
      </div>
      {fields.message("number")}
      {fields.message("month")}
    </div>
  );
}

/** The last day of "06/2027" as "2027-06-30": a pack is good through its expiry month. */
function monthEnd(text: string): string | null {
  const m = /^(0?[1-9]|1[0-2])\s*\/\s*(20\d{2})$/.exec(text.trim());
  if (m === null) return null;
  const last = new Date(Date.UTC(Number(m[2]), Number(m[1]), 0)).getUTCDate();
  return `${m[2]}-${m[1].padStart(2, "0")}-${last}`;
}
