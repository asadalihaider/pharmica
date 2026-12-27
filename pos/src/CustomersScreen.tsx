// The counter's Customers screen (docs/design/pos/Customers.dc.html; ACC-1, ACC-4, SYN-1, SYN-6;
// Q-157, Q-158): the customers the server sent, with the khata balance the counter shows (posted,
// plus this counter's unposted udhaar, less its unposted khata payments), their limit and last
// bill here. The selected customer's panel takes a khata payment in cash, card or transfer: no
// more than the balance shown, a card or transfer with its reference. Saved by the shell as a
// signed khata_payment document, with a printed receipt; the list is read again after it.
import { type CSSProperties, useCallback, useEffect, useState } from "react";
import { dayMonthLabel, groupedRupees, initialsOf } from "./format";
import { ERROR_TOAST_MS, useFieldFault } from "./fieldError";
import { useT } from "./i18n";
import { typedNumber, wholeNumber } from "./numbers";
import { phoneLabel } from "./SaleScreen";

export type CustomerRow = {
  /** Null for a customer created on this counter that the server has not sent yet (Q-160). */
  customer_id: number | null;
  client_uuid?: string | null;
  /** Created on this counter and not sent back by the server yet: no khata to pay (Q-160). */
  waiting_to_sync?: boolean;
  name: string;
  phone: string | null;
  limit_paisa: number;
  balance_paisa: number;
  /** Business date (YYYY-MM-DD) of this counter's latest bill for the customer. */
  last_bill: string | null;
  /** The latest other name the customer was billed as on this counter. */
  alias: string | null;
};

export type KhataPaymentMethod = "cash" | "card" | "jazzcash" | "easypaisa" | "raast";

export type KhataPaymentDraft = {
  customer_id: number;
  amount_paisa: number;
  method: KhataPaymentMethod;
  reference?: string;
  cashier_user_id?: number;
};

export type KhataPaymentDone = { receipt_number: string; balance_after_paisa: number; printed: boolean };

export type CustomersApi = {
  customers(): Promise<CustomerRow[]>;
  recordKhataPayment(p: KhataPaymentDraft): Promise<KhataPaymentDone>;
};

type PaidBy = "cash" | "card" | "transfer";
type Wallet = "jazzcash" | "easypaisa" | "raast";
type Field = "amount" | "reference";

const PAID_BY: { value: PaidBy; label: string }[] = [
  { value: "cash", label: "Cash" },
  { value: "card", label: "Card" },
  { value: "transfer", label: "Transfer" },
];

const WALLETS: { value: Wallet; label: string }[] = [
  { value: "jazzcash", label: "JazzCash" },
  { value: "easypaisa", label: "Easypaisa" },
  { value: "raast", label: "Raast" },
];

/** The largest amount the counter takes (the shell's MAX_MONEY), in rupees. */
const MAX_RUPEES = 999_999_999;

const WAITING_PILL: CSSProperties = { flex: "none", fontSize: 11, fontWeight: 500, padding: "2px 8px", borderRadius: 7, color: "#B4580C", background: "#FFF3E6" };

const COLUMNS = "1fr 140px 120px 120px 100px";

const CARD: CSSProperties = {
  background: "#FFFFFF",
  border: "1px solid #ECEEF4",
  borderRadius: 16,
  boxShadow: "0 1px 2px rgba(30,34,53,.04)",
  padding: 16,
  display: "flex",
  alignItems: "center",
  gap: 14,
};

const INPUT_BOX: CSSProperties = {
  height: 44,
  boxSizing: "border-box",
  border: "1px solid #E3E6EF",
  borderRadius: 11,
  padding: "0 12px",
  fontSize: 14,
  background: "#FFFFFF",
};

function seg(on: boolean): CSSProperties {
  return {
    height: 34,
    padding: "0 10px",
    border: 0,
    borderRadius: 9,
    fontSize: 13,
    ...(on
      ? { background: "#FFFFFF", color: "#5536E0", fontWeight: 600, boxShadow: "0 1px 3px rgba(30,34,53,.12)" }
      : { background: "transparent", color: "#4A5068", fontWeight: 500 }),
  };
}

function walletStyle(on: boolean): CSSProperties {
  return {
    flex: 1,
    height: 30,
    borderRadius: 8,
    fontSize: 12,
    ...(on
      ? { border: "1.5px solid #6D4AFF", background: "#F1EDFF", color: "#5536E0", fontWeight: 600 }
      : { border: "1px solid #E3E6EF", background: "#FFFFFF", color: "#4A5068", fontWeight: 500 }),
  };
}

/** At or above 90% of a limit above 0 (the design's red balances and "Near their limit"). */
function nearLimit(c: CustomerRow): boolean {
  return c.limit_paisa > 0 && c.balance_paisa * 10 >= c.limit_paisa * 9;
}

/** A row's key: the server's ID, or the client_uuid of one waiting to sync. */
function keyOf(c: CustomerRow): string {
  return c.customer_id !== null ? `c${c.customer_id}` : `u${c.client_uuid ?? c.name}`;
}

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

export function CustomersScreen({
  api,
  onSeeBills,
  cashierUserId,
  refreshKey = 0,
}: {
  api: CustomersApi;
  onSeeBills?(customer: { customer_id: number; name: string }): void;
  cashierUserId?: number;
  /** Read again after every sync. */
  refreshKey?: number;
}) {
  const t = useT();
  const [rows, setRows] = useState<CustomerRow[] | null>(null);
  const [selected, setSelected] = useState<string | null>(null);
  const [search, setSearch] = useState("");
  const [amount, setAmount] = useState("");
  const [paidBy, setPaidBy] = useState<PaidBy>("cash");
  const [wallet, setWallet] = useState<Wallet>("jazzcash");
  const [reference, setReference] = useState("");
  const [received, setReceived] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const fields = useFieldFault<Field>();

  const load = useCallback(
    () =>
      api.customers().then(
        (list) => setRows(list),
        (e: unknown) => setError(message(e)),
      ),
    [api],
  );

  useEffect(() => {
    void load();
  }, [load, refreshKey]);

  // An error hides by itself (LOC-2).
  useEffect(() => {
    if (error === null) return;
    const timer = setTimeout(() => setError(null), ERROR_TOAST_MS);
    return () => clearTimeout(timer);
  }, [error]);

  const all = rows ?? [];
  const q = search.trim().toLowerCase();
  const qDigits = q.replace(/\D/g, "");
  const shown = all.filter(
    (c) => q === "" || c.name.toLowerCase().includes(q) || (qDigits !== "" && (c.phone ?? "").replace(/\D/g, "").includes(qDigits)),
  );

  // The first customer is selected until one is picked.
  const customer = all.find((c) => keyOf(c) === selected) ?? shown[0] ?? null;
  const waiting = customer?.waiting_to_sync === true || customer?.customer_id === null;
  const owed = all.reduce((sum, c) => sum + BigInt(c.balance_paisa), 0n);
  const near = all.filter(nearLimit).length;

  function resetPayment() {
    setAmount("");
    setReference("");
    setReceived(null);
    setError(null);
    fields.clear();
  }

  function pick(c: CustomerRow) {
    setSelected(keyOf(c));
    setPaidBy("cash");
    resetPayment();
  }

  async function record() {
    if (customer === null || customer.customer_id === null || saving) return;
    setReceived(null);
    setError(null);
    const rupeesTyped = wholeNumber(amount) ?? 0;
    if (!Number.isSafeInteger(rupeesTyped) || rupeesTyped < 1 || rupeesTyped > MAX_RUPEES) {
      fields.refuse("amount", t("Enter the payment in whole rupees."));
      return;
    }
    const amountPaisa = rupeesTyped * 100;
    if (amountPaisa > customer.balance_paisa) {
      fields.refuse("amount", t("The payment is more than the khata balance ({amount}).", { amount: groupedRupees(customer.balance_paisa) }));
      return;
    }
    const draft: KhataPaymentDraft = {
      customer_id: customer.customer_id,
      amount_paisa: amountPaisa,
      method: paidBy === "transfer" ? wallet : paidBy,
    };
    if (paidBy !== "cash") {
      const ref = reference.trim();
      if (ref === "") {
        fields.refuse("reference", t("A card or transfer needs its payment reference."));
        return;
      }
      draft.reference = ref;
    }
    if (cashierUserId !== undefined) draft.cashier_user_id = cashierUserId;

    setSaving(true);
    try {
      const done = await api.recordKhataPayment(draft);
      setAmount("");
      setReference("");
      setReceived(
        done.printed
          ? t("Received {amount}. Receipt printed.", { amount: groupedRupees(amountPaisa) })
          : t("Received {amount}. The receipt did not print.", { amount: groupedRupees(amountPaisa) }),
      );
      await load();
    } catch (e) {
      setError(t("The payment was not saved: {error}", { error: message(e) }));
    } finally {
      setSaving(false);
    }
  }

  const balance = customer?.balance_paisa ?? 0;
  const limit = customer?.limit_paisa ?? 0;
  const pct = limit > 0 ? Math.min(100, Math.round((balance * 100) / limit)) : 0;

  return (
    <div style={{ flex: 1, minHeight: 0, display: "flex", gap: 20, padding: "20px 24px" }}>
      <section style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 14 }}>
        <div style={{ display: "grid", gridTemplateColumns: "repeat(3, minmax(0, 1fr))", gap: 14 }}>
          <div data-testid="card-customers" style={CARD}>
            <span style={{ width: 46, height: 46, borderRadius: 14, background: "#F1EDFF", display: "flex", alignItems: "center", justifyContent: "center" }}>
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#6D4AFF" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
                <circle cx="9" cy="8" r="4" />
                <path d="M2 21c1-4 4-6 7-6s6 2 7 6" />
              </svg>
            </span>
            <span style={{ display: "flex", flexDirection: "column", gap: 2 }}>
              <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Customers")}</span>
              <span style={{ fontSize: 22, fontWeight: 600 }}>{all.length}</span>
            </span>
          </div>
          <div data-testid="card-owed" data-paisa={owed.toString()} style={CARD}>
            <span style={{ width: 46, height: 46, borderRadius: 14, background: "#FFF3E6", display: "flex", alignItems: "center", justifyContent: "center" }}>
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#B4580C" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
                <path d="M6 2h12v20l-3-2-3 2-3-2-3 2z" />
                <path d="M9 8h6M9 12h6" />
              </svg>
            </span>
            <span style={{ display: "flex", flexDirection: "column", gap: 2 }}>
              <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Total on khata")}</span>
              <span style={{ fontSize: 22, fontWeight: 600 }}>{groupedRupees(owed)}</span>
            </span>
          </div>
          <div data-testid="card-near" style={CARD}>
            <span style={{ width: 46, height: 46, borderRadius: 14, background: "#FFF0F3", display: "flex", alignItems: "center", justifyContent: "center" }}>
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#D6334F" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
                <path d="M12 3l10 18H2z" />
                <path d="M12 10v5M12 18h.01" />
              </svg>
            </span>
            <span style={{ display: "flex", flexDirection: "column", gap: 2 }}>
              <span style={{ fontSize: 13, color: "#6B7187" }}>{t("Near their limit")}</span>
              <span style={{ fontSize: 22, fontWeight: 600 }}>{near}</span>
            </span>
          </div>
        </div>

        <div style={{ background: "#FFFFFF", border: "1px solid #ECEEF4", borderRadius: 16, boxShadow: "0 1px 2px rgba(30,34,53,.04)", flex: 1, minHeight: 0, display: "flex", flexDirection: "column", overflow: "hidden" }}>
          <div style={{ padding: "12px 14px", borderBottom: "1px solid #ECEEF4" }}>
            <input aria-label={t("Search customers")} value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t("Search by phone or name")} style={{ ...INPUT_BOX, minWidth: 0, width: "100%" }} />
          </div>
          <div style={{ display: "grid", gridTemplateColumns: COLUMNS, gap: 10, padding: "10px 18px", borderBottom: "1px solid #ECEEF4", fontSize: 11, fontWeight: 600, letterSpacing: ".5px", color: "#8A90A6" }}>
            <span>{t("CUSTOMER")}</span>
            <span>{t("PHONE")}</span>
            <span style={{ textAlign: "end" }}>{t("KHATA")}</span>
            <span style={{ textAlign: "end" }}>{t("LIMIT")}</span>
            <span>{t("LAST BILL")}</span>
          </div>
          <div style={{ flex: 1, overflow: "auto" }}>
            {shown.map((c) => (
              <button
                key={keyOf(c)}
                type="button"
                aria-pressed={customer !== null && keyOf(c) === keyOf(customer)}
                onClick={() => pick(c)}
                style={{ width: "100%", display: "grid", gridTemplateColumns: COLUMNS, gap: 10, alignItems: "center", padding: "11px 18px", border: 0, borderBottom: "1px solid #F3F4F8", background: customer !== null && keyOf(c) === keyOf(customer) ? "#F6F3FF" : "#FFFFFF", textAlign: "start", fontSize: 14 }}
              >
                <span style={{ display: "flex", alignItems: "center", gap: 10, minWidth: 0 }}>
                  <span aria-hidden="true" style={{ width: 30, height: 30, flex: "none", borderRadius: "50%", background: "#F1EDFF", color: "#6D4AFF", fontSize: 12, fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center" }}>
                    {initialsOf(c.name).slice(0, 1)}
                  </span>
                  <span style={{ fontWeight: 500, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{c.name}</span>
                  {(c.waiting_to_sync || c.customer_id === null) && <span style={WAITING_PILL}>{t("Waiting to sync")}</span>}
                </span>
                <span style={{ color: "#6B7187" }}>{c.phone ? phoneLabel(c.phone) : "—"}</span>
                <span style={{ textAlign: "end", fontWeight: 600, color: nearLimit(c) ? "#D6334F" : "#1E2235" }}>{groupedRupees(c.balance_paisa)}</span>
                <span style={{ textAlign: "end", color: "#6B7187" }}>{c.limit_paisa > 0 ? groupedRupees(c.limit_paisa) : t("No udhaar")}</span>
                <span style={{ color: "#6B7187" }}>{c.last_bill ? dayMonthLabel(c.last_bill) : "—"}</span>
              </button>
            ))}
            {rows !== null && shown.length === 0 && (
              <div style={{ padding: "50px 10px", textAlign: "center", display: "flex", flexDirection: "column", alignItems: "center", gap: 6 }}>
                <span style={{ fontSize: 15, fontWeight: 500 }}>{all.length === 0 ? t("No customers on this counter yet") : t("No customer matches the search")}</span>
                <span style={{ fontSize: 13, color: "#8A90A6" }}>{t("Customers come from the server after a sync.")}</span>
              </div>
            )}
          </div>
        </div>
      </section>

      <aside data-testid="customer-panel" style={{ width: 380, flex: "none", background: "#FFFFFF", border: "1px solid #ECEEF4", borderRadius: 16, boxShadow: "0 1px 2px rgba(30,34,53,.04)", padding: 20, display: "flex", flexDirection: "column", gap: 14 }}>
        {customer === null ? (
          <span style={{ fontSize: 13, color: "#8A90A6" }}>{t("Pick a customer to see their khata.")}</span>
        ) : (
          <>
            <div style={{ display: "flex", alignItems: "center", gap: 12 }}>
              <span aria-hidden="true" style={{ width: 48, height: 48, flex: "none", borderRadius: "50%", background: "#6D4AFF", color: "#FFFFFF", fontSize: 18, fontWeight: 600, display: "flex", alignItems: "center", justifyContent: "center" }}>
                {initialsOf(customer.name).slice(0, 1)}
              </span>
              <span style={{ display: "flex", flexDirection: "column", gap: 2, minWidth: 0 }}>
                <span style={{ fontSize: 17, fontWeight: 600 }}>{customer.name}</span>
                <span style={{ fontSize: 13, color: "#6B7187" }}>{customer.phone ? phoneLabel(customer.phone) : t("no phone")}</span>
              </span>
            </div>
            <div style={{ display: "flex", flexDirection: "column", gap: 8, padding: 14, borderRadius: 12, background: "#F8F8FC" }}>
              <div style={{ display: "flex", justifyContent: "space-between", alignItems: "baseline" }}>
                <span style={{ fontSize: 13, color: "#6B7187" }}>{t("On khata")}</span>
                <span style={{ fontSize: 22, fontWeight: 600 }}>{groupedRupees(balance)}</span>
              </div>
              <div style={{ height: 8, borderRadius: 4, background: "#E6E8F0", overflow: "hidden" }}>
                <div style={{ height: "100%", width: `${pct}%`, background: pct >= 90 ? "#D6334F" : "#6D4AFF", borderRadius: 4 }} />
              </div>
              <span style={{ fontSize: 12, color: "#6B7187" }}>
                {t("Limit {limit} · {left} left", { limit: groupedRupees(limit), left: groupedRupees(Math.max(0, limit - balance)) })}
              </span>
            </div>
            {waiting && (
              <div style={{ display: "flex", flexDirection: "column", gap: 4, padding: "10px 12px", borderRadius: 10, background: "#FFF3E6", color: "#9A4A0A", fontSize: 13 }}>
                <span style={{ fontWeight: 600 }}>{t("Waiting to sync")}</span>
                <span>{t("This customer was added on this counter. Khata payments can be taken after the next sync.")}</span>
              </div>
            )}
            {customer.alias && (
              <span style={{ fontSize: 12, color: "#6B7187" }}>
                {t("Also billed as:")} <b style={{ fontWeight: 600, color: "#1E2235" }}>{customer.alias}</b>
              </span>
            )}

            <span style={{ fontSize: 14, fontWeight: 600, marginTop: 4 }}>{t("Take khata payment")}</span>
            <div style={{ display: "flex", gap: 8 }}>
              <div style={{ display: "flex", flexDirection: "column", gap: 4, flex: 1, minWidth: 0 }}>
                <div style={{ ...INPUT_BOX, display: "flex", alignItems: "center", gap: 6, minWidth: 0 }}>
                  <span style={{ fontSize: 13, color: "#6B7187" }}>Rs</span>
                  <input
                    {...fields.marks("amount")}
                    aria-label={t("Payment amount")}
                    inputMode="numeric"
                    value={amount}
                    onChange={(e) => {
                      setAmount(typedNumber(e.target.value));
                      setReceived(null);
                      setError(null);
                      fields.clear("amount");
                    }}
                    placeholder="0"
                    size={4}
                    style={{ flex: 1, width: "100%", minWidth: 0, border: 0, padding: 0, fontSize: 15, fontWeight: 500, background: "transparent" }}
                  />
                </div>
                {fields.message("amount")}
              </div>
              <div role="group" aria-label={t("Paid by")} style={{ flex: "none", display: "flex", alignSelf: "flex-start", padding: 3, borderRadius: 11, background: "#ECEEF4" }}>
                {PAID_BY.map((m) => (
                  <button
                    key={m.value}
                    type="button"
                    aria-pressed={paidBy === m.value}
                    onClick={() => {
                      setPaidBy(m.value);
                      fields.clear("reference");
                    }}
                    style={seg(paidBy === m.value)}
                  >
                    {t(m.label)}
                  </button>
                ))}
              </div>
            </div>
            {paidBy === "transfer" && (
              <div role="group" aria-label={t("Transfer by")} style={{ display: "flex", gap: 6 }}>
                {WALLETS.map((w) => (
                  <button key={w.value} type="button" aria-pressed={wallet === w.value} onClick={() => setWallet(w.value)} style={walletStyle(wallet === w.value)}>
                    {w.label}
                  </button>
                ))}
              </div>
            )}
            {paidBy !== "cash" && (
              <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
                <input
                  {...fields.marks("reference")}
                  aria-label={t("Payment reference")}
                  value={reference}
                  onChange={(e) => {
                    setReference(e.target.value);
                    setError(null);
                    fields.clear("reference");
                  }}
                  placeholder={paidBy === "card" ? t("Card slip or approval number") : t("Transaction ID")}
                  style={{ ...INPUT_BOX, minWidth: 0 }}
                />
                {fields.message("reference")}
              </div>
            )}
            <button
              type="button"
              onClick={() => void record()}
              disabled={balance <= 0 || waiting || saving}
              style={{ height: 48, border: 0, borderRadius: 13, background: balance <= 0 || waiting ? "#C9CDDB" : "#6D4AFF", color: "#FFFFFF", fontSize: 15, fontWeight: 600 }}
            >
              {t("Record payment")}
            </button>
            {received !== null && <span style={{ fontSize: 13, color: "#0E8A5F" }}>{received}</span>}
            {error !== null && (
              <p role="alert" style={{ margin: 0, fontSize: 13, color: "#D6334F" }}>
                {error}
              </p>
            )}
            <div style={{ flex: 1 }} />
            {!waiting && (
            <a
              href="#bills"
              onClick={(e) => {
                e.preventDefault();
                if (customer.customer_id !== null) onSeeBills?.({ customer_id: customer.customer_id, name: customer.name });
              }}
              style={{ fontSize: 13, color: "#6D4AFF", textDecoration: "none" }}
            >
              {t("See this customer's bills →")}
            </a>
            )}
          </>
        )}
      </aside>
    </div>
  );
}
