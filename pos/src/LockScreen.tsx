// The lock screen (slice 7; SYN-7, Q-079, Q-085). The shell opens locked, and after 5 minutes
// without input it locks the POS;
// the sale in progress stays on the sale screen underneath. A cashier unlocks it with their PIN,
// checked offline by the shell, which also makes them wait after repeated wrong PINs.
import { useEffect, useState } from "react";

/** role (Q-088): owner, manager, qp or cashier. */
export type CashierItem = { user_id: number; name: string; role?: string };

export type LockApi = {
  cashiers(): Promise<CashierItem[]>;
  unlock(user_id: number, pin: string): Promise<void>;
};

function message(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

export function LockScreen({ api, onUnlocked }: { api: LockApi; onUnlocked: () => void }) {
  const [cashiers, setCashiers] = useState<CashierItem[]>([]);
  const [userId, setUserId] = useState("");
  const [pin, setPin] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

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

  async function unlock() {
    if (busy || userId === "") return;
    setBusy(true);
    setError(null);
    try {
      // The PIN goes exactly as typed: a leading 0 matters.
      await api.unlock(Number(userId), pin);
      setPin("");
      onUnlocked();
    } catch (e) {
      setPin("");
      setError(`Not unlocked: ${message(e)}`);
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="lock">
      <div className="lock-side">
        <div style={{ display: "flex", alignItems: "center", gap: 12 }}>
          <span className="rail-logo" style={{ margin: 0, background: "#fff", boxShadow: "none" }}>
            <svg width="20" height="20" viewBox="0 0 18 18" aria-hidden="true">
              <path d="M6 0h6v6h6v6h-6v6H6v-6H0V6h6z" fill="#6D4AFF" />
            </svg>
          </span>
          <span style={{ fontSize: 18, fontWeight: 600 }}>PharmicaPro</span>
        </div>
        <div style={{ display: "flex", flexDirection: "column", gap: 6, marginTop: 18 }}>
          <h1>Who's at the counter?</h1>
          <p>Choose your name, then enter your PIN.</p>
        </div>
      </div>
      <div className="lock-main">
        <div className="lock-card">
          <h2 style={{ fontSize: 20 }}>Locked</h2>
          <label>
            Cashier
            <select value={userId} onChange={(e) => setUserId(e.target.value)}>
              {cashiers.map((c) => (
                <option key={c.user_id} value={String(c.user_id)}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            PIN
            <input
              type="password"
              inputMode="numeric"
              autoComplete="off"
              maxLength={6}
              value={pin}
              onChange={(e) => setPin(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === "Enter") void unlock();
              }}
            />
          </label>
          <button type="button" className="primary" onClick={() => void unlock()} disabled={busy}>
            Unlock
          </button>
          {error && (
            <p role="alert" className="err">
              {error}
            </p>
          )}
        </div>
      </div>
    </main>
  );
}
