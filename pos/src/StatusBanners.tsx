// Banners for the shell's journal and licence lease (slice 7; SYN-2, SYN-4; Q-077, Q-078), and the
// warning 3 days before the lease ends (slice 16a; REC-5, Q-191, Q-206). A
// missing or failing journal never blocks a sale; a lapsed lease blocks new sales until a sync.
// An unpaid store blocks new sales while the last sync says so (slice 20; PRM-6, Q-219).
// A journal on this computer's own disk shows only in the sync popover (Q-143), not here.
import { dateLabel, dateTimeLabel, instantDateLabel } from "./format";
import { useT } from "./i18n";

export type ShellStatus = {
  journal_status: "ok" | "missing" | "failing";
  journal_status_since: string;
  /** The journal folder is on this computer's own disk (SYN-2, Q-140). */
  journal_same_volume?: boolean;
  /** The journal folder set, or null (Q-143). */
  journal_folder?: string | null;
  /** When the counter last synced in full, RFC 3339 (Q-143). */
  last_sync_at?: string | null;
  /** The licence lease's expiry, RFC 3339 (SYN-4). */
  lease_expires_at?: string | null;
  /** The store's name from the last sync (Q-146); null before one has carried it. */
  store_name?: string | null;
  lease_lapsed: boolean;
  /** The last sync said the store is unpaid: new sales and pay-outs are blocked (PRM-6, Q-219). */
  store_unpaid?: boolean;
  /** Documents held that the server has not acknowledged (SYN-5, slice 9). */
  bills_waiting?: number;
  /** The store's bill discount limit, a whole percent (PRM-2, slice 9). */
  max_discount_percent?: number;
};

/** The counter warns this many days before its lease ends (REC-5, Q-191, Q-206). */
const LEASE_WARNING_MS = 3 * 24 * 60 * 60 * 1000;

/** Whether the lease ends after `now` and within 3 days of it. */
function leaseEndsSoon(status: ShellStatus, now: number): boolean {
  if (status.lease_lapsed || !status.lease_expires_at) return false;
  const ends = Date.parse(status.lease_expires_at);
  return !Number.isNaN(ends) && ends > now && ends - now <= LEASE_WARNING_MS;
}

export function StatusBanners({ status, now = Date.now() }: { status: ShellStatus; now?: number }) {
  const t = useT();
  return (
    <>
      {status.journal_status === "missing" && (
        <p className="banner" data-testid="journal-banner" role="status">
          {t(
            "Journal missing since {since}: no journal drive is set or connected. Sales continue; ask a manager to connect the USB stick or set the journal folder.",
            { since: dateTimeLabel(status.journal_status_since, t) },
          )}
        </p>
      )}
      {status.journal_status === "failing" && (
        <p className="banner" data-testid="journal-banner" role="status">
          {t("Journal failing since {since}: bills cannot be written to the journal drive. Sales continue; ask a manager to check the USB stick.", {
            since: dateTimeLabel(status.journal_status_since, t),
          })}
        </p>
      )}
      {leaseEndsSoon(status, now) && status.lease_expires_at && (
        <p className="banner" data-testid="lease-soon-banner" role="status">
          {t("Sync soon: the licence lease ends on {date}. Sync with the server (a phone hotspot works) so sales do not stop.", {
            date: instantDateLabel(status.lease_expires_at, t),
          })}
        </p>
      )}
      {status.store_unpaid && (
        <p className="banner" data-testid="unpaid-banner" role="status">
          {t("Store unpaid: new sales are blocked. Syncing still works.")}
        </p>
      )}
      {status.lease_lapsed && (
        <p className="banner" data-testid="lease-banner" role="status">
          {t("The licence lease has lapsed: new sales and pay-outs are blocked. Sync with the server (a phone hotspot works) to sell again.")}
        </p>
      )}
    </>
  );
}

/** SYN-8 (Q-159): the open shift is from an earlier day than the PC's. Selling is not blocked. */
export function OldShiftBanner({ businessDate, today, onOpenShift }: { businessDate: string | null; today: string; onOpenShift(): void }) {
  const t = useT();
  if (businessDate === null || businessDate >= today) return null;
  return (
    <p className="banner" data-testid="old-shift-banner" role="status" style={{ display: "flex", alignItems: "center", gap: 12 }}>
      <span style={{ flex: 1 }}>{t("This shift opened on {date}. Close it and open today's shift.", { date: dateLabel(businessDate, t) })}</span>
      <button type="button" onClick={onOpenShift} style={{ height: 32, padding: "0 14px", border: 0, borderRadius: 8, background: "#6D4AFF", color: "#FFFFFF", fontSize: 13, fontWeight: 600 }}>
        {t("Go to Shift")}
      </button>
    </p>
  );
}
