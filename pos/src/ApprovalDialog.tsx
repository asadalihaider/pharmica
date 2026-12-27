// An approval on the counter (PRM-2, RET-2, RET-3; Q-162): a user whose role has the permission
// picks their name and types their own PIN here, and the server checks both, online only. The
// counter's users are listed, managers and owners first; the server decides who may approve.
// The user who started the action may approve it themselves; the server flags it.
import { type CSSProperties, type ReactNode, useEffect, useState } from "react";
import { backdropClose, useEscape } from "./dismiss";
import { type Translate, useT } from "./i18n";
import { displayName } from "./LockScreen";

export type ApprovalUser = { user_id: number; name: string; role: string };

/** Actions an approval is asked for (sync-api.yaml ApprovalRequest). */
export type ApprovalAction = "return_without_bill" | "void_bill" | "stock_override";

/** Managers and owners first, then the rest, each by name. */
const ROLE_ORDER: Record<string, number> = { owner: 0, manager: 1 };

/** The shell's refusal in words the cashier can act on. */
function refusal(e: unknown, t: Translate): string {
  const text = e instanceof Error ? e.message : String(e);
  if (text.includes("wrong_pin")) return t("Wrong PIN. Check it and try again.");
  if (text.includes("not_permitted")) return t("This user may not approve this. Pick a user who may.");
  if (text.includes("429") || text.includes("too_many")) return t("Too many tries. Wait a few minutes, then try again.");
  if (text.includes("unreachable") || text.includes("could not be reached") || text.includes("offline"))
    return t("Approvals need the server. Connect the counter and try again.");
  if (text.includes("locked")) return t("The counter is locked. Unlock it and try again.");
  return t("Not approved: {error}", { error: text });
}

const field: CSSProperties = {
  height: 44,
  boxSizing: "border-box",
  border: "1px solid #E3E6EF",
  borderRadius: 10,
  padding: "0 12px",
  fontSize: 15,
  background: "#FFFFFF",
};

export function ApprovalDialog({
  action,
  cashiers,
  requestApproval,
  onApproved,
  onClose,
  children,
}: {
  action: ApprovalAction;
  /** The users of this counter (the shell's cashiers). */
  cashiers: () => Promise<ApprovalUser[]>;
  requestApproval: (action: ApprovalAction, approverUserId: number, pin: string) => Promise<string>;
  /** Called with the approval_id to put on the document. */
  onApproved: (approvalId: string) => void;
  onClose: () => void;
  /** What is approved, shown to the approver. */
  children?: ReactNode;
}) {
  const t = useT();
  const [users, setUsers] = useState<ApprovalUser[]>([]);
  const [approver, setApprover] = useState<number | null>(null);
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useEscape(true, onClose);

  useEffect(() => {
    let live = true;
    cashiers().then(
      (list) => {
        if (!live) return;
        const sorted = [...list].sort((a, b) => (ROLE_ORDER[a.role] ?? 9) - (ROLE_ORDER[b.role] ?? 9) || a.name.localeCompare(b.name));
        setUsers(sorted);
        setApprover((current) => current ?? sorted[0]?.user_id ?? null);
      },
      (e: unknown) => live && setError(refusal(e, t)),
    );
    return () => {
      live = false;
    };
    // The users are read once, when the dialog opens.
  }, []);

  async function approve() {
    if (busy) return;
    if (approver === null) {
      setError(t("Pick who approves."));
      return;
    }
    if (!/^[0-9]{4,6}$/.test(pin)) {
      setError(t("Enter the PIN, 4 to 6 digits."));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const approvalId = await requestApproval(action, approver, pin);
      onApproved(approvalId);
    } catch (e) {
      setPin("");
      setError(refusal(e, t));
    } finally {
      setBusy(false);
    }
  }

  const title =
    action === "void_bill"
      ? t("Approval to void a bill")
      : action === "stock_override"
        ? t("Approval to sell beyond stock")
        : t("Approval for a return without a bill");

  return (
    <div style={{ position: "fixed", inset: 0, zIndex: 50, background: "rgba(30,34,53,.40)", display: "flex", alignItems: "center", justifyContent: "center" }} {...backdropClose(onClose)}>
      <div role="dialog" aria-label={t("Approval")} style={{ width: 420, background: "#FFFFFF", borderRadius: 18, padding: 22, display: "flex", flexDirection: "column", gap: 12, boxShadow: "0 30px 70px rgba(0,0,0,.22)" }}>
        <div style={{ display: "flex", alignItems: "center" }}>
          <span style={{ flex: 1, fontSize: 18, fontWeight: 600 }}>{title}</span>
          <button type="button" onClick={onClose} aria-label={t("Close")} style={{ width: 34, height: 34, border: 0, borderRadius: 9, background: "#F3F4F8", color: "#6B7187", fontSize: 18 }}>
            ×
          </button>
        </div>
        <span style={{ fontSize: 13, color: "#6B7187" }}>{t("A user allowed to approve this picks their name and types their own PIN. The counter must be online.")}</span>
        {children}
        <label htmlFor="approver" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
          {t("Approved by")}
        </label>
        <select id="approver" value={approver ?? ""} onChange={(e) => setApprover(Number(e.target.value))} style={{ ...field, marginTop: -6 }}>
          {users.map((u) => (
            <option key={u.user_id} value={u.user_id}>
              {displayName(u.name)}
            </option>
          ))}
        </select>
        <label htmlFor="approval-pin" style={{ fontSize: 13, fontWeight: 500, color: "#4A5068" }}>
          {t("PIN")}
        </label>
        <input
          id="approval-pin"
          type="password"
          inputMode="numeric"
          autoComplete="off"
          maxLength={6}
          value={pin}
          onChange={(e) => setPin(e.target.value.replace(/\D/g, ""))}
          onKeyDown={(e) => {
            if (e.key === "Enter") void approve();
          }}
          style={{ ...field, marginTop: -6, letterSpacing: 6 }}
        />
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
            {error}
          </p>
        )}
        <div style={{ display: "flex", gap: 10, justifyContent: "flex-end" }}>
          <button type="button" onClick={onClose} style={{ height: 44, padding: "0 18px", border: "1px solid #E3E6EF", borderRadius: 12, background: "#FFFFFF", fontSize: 14, fontWeight: 500 }}>
            {t("Cancel")}
          </button>
          <button type="button" onClick={() => void approve()} disabled={busy} style={{ height: 44, padding: "0 22px", border: 0, borderRadius: 12, background: "#6D4AFF", color: "#FFFFFF", fontSize: 14, fontWeight: 600 }}>
            {busy ? t("Checking…") : t("Approve")}
          </button>
        </div>
      </div>
    </div>
  );
}
