// Banners for the shell's journal and licence lease (slice 7; SYN-2, SYN-4; Q-077, Q-078). A
// missing or failing journal never blocks a sale; a lapsed lease blocks new sales until a sync.
// A journal on this computer's own disk shows only in the sync popover (Q-143), not here.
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
  /** Documents held that the server has not acknowledged (SYN-5, slice 9). */
  bills_waiting?: number;
  /** The store's bill discount limit, a whole percent (PRM-2, slice 9). */
  max_discount_percent?: number;
};

export function StatusBanners({ status }: { status: ShellStatus }) {
  const t = useT();
  return (
    <>
      {status.journal_status === "missing" && (
        <p className="banner" data-testid="journal-banner" role="status">
          {t(
            "Journal missing since {since}: no journal drive is set or connected. Sales continue; ask a manager to connect the USB stick or set the journal folder.",
            { since: status.journal_status_since },
          )}
        </p>
      )}
      {status.journal_status === "failing" && (
        <p className="banner" data-testid="journal-banner" role="status">
          {t("Journal failing since {since}: bills cannot be written to the journal drive. Sales continue; ask a manager to check the USB stick.", {
            since: status.journal_status_since,
          })}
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
