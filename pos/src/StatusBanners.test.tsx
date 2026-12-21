// SYN-2 and SYN-4 (slice 7, Q-077, Q-078): banners for the shell's journal and licence lease.
//
// The component under test: `StatusBanners` from `./StatusBanners`, with a `status` prop:
//   { journal_status: "ok" | "missing" | "failing"; journal_status_since: string; lease_lapsed: boolean }
//   (the shell's journal_status() and lease_lapsed()).
// UI: an element with data-testid="journal-banner" when the journal is missing or failing (none
// when ok), whose text says which; an element with data-testid="lease-banner" when the lease has
// lapsed (none otherwise), whose text says the counter must sync to sell again.
// `SaleScreen` (slice 4) gains an optional `leaseLapsed` prop: when true, "Pay" is disabled and
// completeSale is never called. Rewritten for the slice 9 sale screen (Q-133): one card per product,
// a "Payment method" group, a "Payment reference" field and a "Pay" button (SaleScreen.test.tsx).
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";
import { StatusBanners } from "./StatusBanners";

const okStatus = { journal_status: "ok" as const, journal_status_since: "2026-12-10T09:00:00+05:00", lease_lapsed: false };

const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 10, pack_price_paisa: 1000 }];

afterEach(cleanup);

describe("StatusBanners", () => {
  it("SYN_2 journal banner shows when the journal is missing or failing", () => {
    const { rerender } = render(<StatusBanners status={okStatus} />);
    expect(screen.queryByTestId("journal-banner")).toBeNull();
    expect(screen.queryByTestId("lease-banner")).toBeNull();

    rerender(<StatusBanners status={{ ...okStatus, journal_status: "missing" }} />);
    expect(screen.getByTestId("journal-banner").textContent).toMatch(/journal/i);
    expect(screen.getByTestId("journal-banner").textContent).toMatch(/missing|not (set|connected|found)|no journal/i);

    rerender(<StatusBanners status={{ ...okStatus, journal_status: "failing", journal_status_since: "2026-12-10T11:15:00+05:00" }} />);
    expect(screen.getByTestId("journal-banner").textContent).toMatch(/journal/i);
    expect(screen.getByTestId("journal-banner").textContent).toMatch(/fail|cannot|can't|error/i);

    rerender(<StatusBanners status={okStatus} />);
    expect(screen.queryByTestId("journal-banner")).toBeNull();
  });

  it("SYN_4 lapsed lease banner blocks new sales", async () => {
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown) => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(
      <>
        <StatusBanners status={{ ...okStatus, lease_lapsed: true }} />
        <SaleScreen api={api} leaseLapsed />
      </>,
    );
    await act(async () => {});

    expect(screen.getByTestId("lease-banner").textContent).toMatch(/sync/i);

    const payByCard = async () => {
      fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
      fireEvent.click(within(screen.getByRole("group", { name: /payment method/i })).getByRole("button", { name: /^card$/i }));
      fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "CARD-1" } });
      const pay = screen.getByRole("button", { name: /^pay(?!ment)/i }) as HTMLButtonElement;
      fireEvent.click(pay);
      await act(async () => {});
      return pay;
    };

    const pay = await payByCard();
    expect(pay.disabled).toBe(true);
    expect(api.completeSale).not.toHaveBeenCalled();

    // Once a sync renews the lease, selling works again.
    cleanup();
    render(
      <>
        <StatusBanners status={okStatus} />
        <SaleScreen api={api} leaseLapsed={false} />
      </>,
    );
    await act(async () => {});
    expect(screen.queryByTestId("lease-banner")).toBeNull();
    await payByCard();
    expect(api.completeSale).toHaveBeenCalledTimes(1);
  });
});

// REC-5 (slice 16a; Q-191 item 2, Q-206): the counter warns when its own lease ends within 3 days,
// from the lease_expires_at it already holds, so the cashier syncs before sales stop. The banner
// has data-testid="lease-soon-banner", names the date and asks for a sync; a `now` prop (ms) fixes
// the clock for the test.
describe("Lease ending soon (slice 16a)", () => {
  const now = Date.parse("2026-12-21T10:00:00+05:00");

  it("test_REC_5_counter_shows_sync_soon_within_3_days", () => {
    render(<StatusBanners status={{ ...okStatus, lease_expires_at: "2026-12-23T18:00:00+05:00" }} now={now} />);
    const banner = screen.getByTestId("lease-soon-banner");
    expect(banner.textContent).toMatch(/sync/i);
    expect(banner.textContent).toContain("23 Dec 2026");
  });

  it("test_REC_5_no_sync_soon_banner_beyond_3_days", () => {
    const { rerender } = render(<StatusBanners status={{ ...okStatus, lease_expires_at: "2026-12-24T10:30:00+05:00" }} now={now} />);
    expect(screen.queryByTestId("lease-soon-banner")).toBeNull();

    rerender(<StatusBanners status={{ ...okStatus, lease_expires_at: null }} now={now} />);
    expect(screen.queryByTestId("lease-soon-banner")).toBeNull();

    // A lapsed lease shows only the lapsed banner.
    rerender(<StatusBanners status={{ ...okStatus, lease_expires_at: "2026-12-21T09:00:00+05:00", lease_lapsed: true }} now={now} />);
    expect(screen.queryByTestId("lease-soon-banner")).toBeNull();
    expect(screen.getByTestId("lease-banner")).toBeTruthy();
  });
});
