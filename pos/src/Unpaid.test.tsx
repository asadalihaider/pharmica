// PRM-6 (slice 20, Q-219, Q-221): an unpaid store. The shell's `status` gains `store_unpaid`, true
// while the last sync said the store is unpaid. `StatusBanners` then shows an element with
// data-testid="unpaid-banner": "Store unpaid: new sales are blocked. Syncing still works."
// `SaleScreen` gains an optional `storeUnpaid` prop: when true, "Pay" is disabled and completeSale
// is never called.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { SaleScreen } from "./SaleScreen";
import { StatusBanners } from "./StatusBanners";

const okStatus = { journal_status: "ok" as const, journal_status_since: "2026-12-21T09:00:00+05:00", lease_lapsed: false, store_unpaid: false };

const catalog = [{ pack_id: 21, product_id: 11, name: "Panadol 500mg", gtin: null, pack_units: 10, pack_price_paisa: 1000 }];

afterEach(cleanup);

describe("Unpaid store (slice 20)", () => {
  it("test_PRM_6_unpaid_banner_shown_and_pay_disabled", async () => {
    const api = {
      catalog: vi.fn(async () => catalog),
      completeSale: vi.fn(async (_sale: unknown) => ({ receipt_number: "B2-W3-E2-000001", printed: true })),
    };
    render(
      <>
        <StatusBanners status={{ ...okStatus, store_unpaid: true }} />
        <SaleScreen api={api} storeUnpaid />
      </>,
    );
    await act(async () => {});

    expect(screen.getByTestId("unpaid-banner").textContent).toBe("Store unpaid: new sales are blocked. Syncing still works.");

    fireEvent.click(await screen.findByRole("button", { name: /panadol/i }));
    fireEvent.click(within(screen.getByRole("group", { name: /payment method/i })).getByRole("button", { name: /^card$/i }));
    fireEvent.change(screen.getByLabelText(/payment reference/i), { target: { value: "CARD-1" } });
    const pay = screen.getByRole("button", { name: /^pay(?!ment)/i }) as HTMLButtonElement;
    fireEvent.click(pay);
    await act(async () => {});

    expect(pay.disabled).toBe(true);
    expect(api.completeSale).not.toHaveBeenCalled();

    cleanup();
    render(<StatusBanners status={okStatus} />);
    expect(screen.queryByTestId("unpaid-banner")).toBeNull();
  });
});
