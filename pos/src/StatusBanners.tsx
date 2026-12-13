// Banners for the shell's journal and licence lease (slice 7; SYN-2, SYN-4; Q-077, Q-078). A
// missing or failing journal never blocks a sale; a lapsed lease blocks new sales until a sync.

export type ShellStatus = {
  journal_status: "ok" | "missing" | "failing";
  journal_status_since: string;
  lease_lapsed: boolean;
  /** Documents held that the server has not acknowledged (SYN-5, slice 9). */
  bills_waiting?: number;
  /** The store's bill discount limit, a whole percent (PRM-2, slice 9). */
  max_discount_percent?: number;
};

export function StatusBanners({ status }: { status: ShellStatus }) {
  return (
    <>
      {status.journal_status === "missing" && (
        <p className="banner" data-testid="journal-banner" role="status">
          Journal missing since {status.journal_status_since}: no journal drive is set or connected. Sales
          continue; ask a manager to connect the USB stick or set the journal folder.
        </p>
      )}
      {status.journal_status === "failing" && (
        <p className="banner" data-testid="journal-banner" role="status">
          Journal failing since {status.journal_status_since}: bills cannot be written to the journal drive.
          Sales continue; ask a manager to check the USB stick.
        </p>
      )}
      {status.lease_lapsed && (
        <p className="banner" data-testid="lease-banner" role="status">
          The licence lease has lapsed: new sales and pay-outs are blocked. Sync with the server (a phone
          hotspot works) to sell again.
        </p>
      )}
    </>
  );
}
