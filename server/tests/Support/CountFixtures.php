<?php

namespace Tests\Support;

use App\Modules\Stock\CountPoster;
use App\Modules\Stock\Data\StockCountData;
use App\Modules\Stock\Data\StockCountLineData;
use App\Modules\Tenancy\Models\User;
use DateTimeInterface;

/**
 * Slice 5b (opening stock, progressive onboarding and counts) helpers (STK-7, STK-10; core-tables.md
 * sections 16 and 18 and `devices.last_synced_at`; flags.md COUNT_VARIANCE and OPENING_BALANCE;
 * docs/worked-examples/costing.md rule 11, E11, E12, E14 to E17; Q-093, Q-098, Q-104 to Q-107).
 * Use with CostingFixtures and SalesFixtures (or DeviceFixtures).
 *
 * The test-facing API the tests assume (plain services in server/app/Modules/Stock, Q-093):
 *
 * - `App\Modules\Stock\CountPoster::post(StockCountData $count, User $by): int` posts an
 *   `opening_stock` or `stock_count` document at once and returns its `documents.id` (source
 *   `back_office`, `created_by_user_id` = $by). It runs inside the caller's tenant transaction
 *   (the back-office request's, TenantWebContext), joining it; tenant, legal entity and branch come
 *   from the user (TEN-3). It writes one `stock_counts` row (`started_at` as given, `counted_at` the
 *   server time it posts, Q-098), one `stock_count_lines` row per line (`ledger_units` the saleable
 *   quantity when posted, `first_count` true when the product was uncounted), one
 *   `stock_count_marks` row per (device, install epoch) of the branch with its posted-through
 *   sequence (the highest posted device sequence, 0 when none; the marks /sync/state reports), and
 *   per line the movement and posting fact of method rule 11 on the count's document.
 * - DTOs in `App\Modules\Stock\Data`, readonly, built with named arguments:
 *   - `StockCountData(string $kind ('opening_stock'|'stock_count'), DateTimeInterface $startedAt,
 *     array $lines (list<StockCountLineData>))`;
 *   - `StockCountLineData(int $productId, int $countedUnits)`, counted saleable base units.
 * - Refusals throw `App\Modules\Stock\Exceptions\CountRefused` (a RuntimeException) with a public
 *   readonly string `$reason`: `product_already_counted` (an `opening_stock` line for a counted
 *   product, Q-104). Nothing is written.
 * - A user who is not an owner or manager gets `Illuminate\Auth\Access\AuthorizationException`;
 *   nothing is written (Q-093).
 * - A late bill (Q-098, Q-104, Q-105) posts through the existing device path: a sale line whose
 *   device sequence is above the count's mark for its device and install epoch and whose
 *   `occurred_at` is before the count's `counted_at` adjusts the latest such count of its product:
 *   a movement back against the count and a `COUNT_VARIANCE` (or, for a first count,
 *   `OPENING_BALANCE`) fact on the sale's document, and one `stock_count_adjustments` row.
 * - `devices.last_synced_at` is set to server time on every push (`POST /sync/documents`) and every
 *   `GET /sync/state` (Q-106).
 *
 * Filament (admin panel, owner and manager only, Q-093), resources named after what they post:
 * - `App\Filament\Resources\StockCounts\StockCountResource` (/admin/stock-counts), create page
 *   `App\Filament\Resources\StockCounts\Pages\CreateStockCount` (/admin/stock-counts/create);
 * - `App\Filament\Resources\OpeningStocks\OpeningStockResource` (/admin/opening-stocks), create page
 *   `App\Filament\Resources\OpeningStocks\Pages\CreateOpeningStock` (/admin/opening-stocks/create).
 * Each create page has a repeater `lines` of `product_id` and `counted_units`, takes `started_at`
 * as the server time the page was opened, and posts through CountPoster with kind `stock_count` or
 * `opening_stock`. Both show the number of uncounted products in the branch (activated there and not
 * counted) as the text "{N} uncounted product(s)" (Q-107). The stock count page names, by device
 * code, each device of the branch whose `last_synced_at` is before the count started, with the text
 * "not synced since the count started" (STK-10, Q-106).
 */
trait CountFixtures
{
    /**
     * Posts a count or opening stock as the user; returns its documents.id.
     *
     * @param  list<array{0: array, 1: int}>  $lines  [product (makeProduct), counted units]
     */
    protected function postCount(array $tenant, int $userId, string $kind, array $lines, ?DateTimeInterface $startedAt = null): int
    {
        $count = new StockCountData(
            kind: $kind,
            startedAt: $startedAt ?? now()->subMinutes(5),
            lines: array_map(fn (array $l) => new StockCountLineData(productId: $l[0]['product_id'], countedUnits: $l[1]), $lines),
        );

        return $this->asUser($tenant, $userId, fn (User $user) => app(CountPoster::class)->post($count, $user));
    }

    protected function stockCountOf(int $documentId): ?object
    {
        return $this->fixture()->selectOne('select * from stock_counts where document_id = ?', [$documentId]);
    }

    /** @return list<array{0: int, 1: int, 2: int, 3: bool}> [product_id, counted_units, ledger_units, first_count] by product */
    protected function countLinesOf(int $documentId): array
    {
        return array_map(fn ($r) => [(int) $r->product_id, (int) $r->counted_units, (int) $r->ledger_units, (bool) $r->first_count], $this->fixture()->select(
            'select l.* from stock_count_lines l
             join stock_counts c on c.tenant_id = l.tenant_id and c.id = l.stock_count_id
             where c.document_id = ? order by l.product_id',
            [$documentId],
        ));
    }

    /** @return list<array{0: int, 1: int, 2: int}> [device_id, install_epoch, posted_through_sequence] */
    protected function marksOf(int $documentId): array
    {
        return array_map(fn ($r) => [(int) $r->device_id, (int) $r->install_epoch, (int) $r->posted_through_sequence], $this->fixture()->select(
            'select m.* from stock_count_marks m
             join stock_counts c on c.tenant_id = m.tenant_id and c.id = m.stock_count_id
             where c.document_id = ? order by m.device_id, m.install_epoch',
            [$documentId],
        ));
    }

    /**
     * Every stock_count_adjustments row, as [count documents.id, product_id, sale documents.id,
     * line_id, |units|, |amount_paisa|]. The contract does not fix the sign of `units` and
     * `amount_paisa`; the movement and the posting fact carry it.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: string, 4: int, 5: int}>
     */
    protected function adjustments(): array
    {
        return array_map(fn ($r) => [(int) $r->count_document_id, (int) $r->product_id, (int) $r->sale_document_id, $r->line_id, abs((int) $r->units), abs((int) $r->amount_paisa)], $this->fixture()->select(
            'select c.document_id as count_document_id, a.* from stock_count_adjustments a
             join stock_counts c on c.tenant_id = a.tenant_id and c.id = a.stock_count_id
             order by a.sale_document_id, a.line_id',
        ));
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: int}> [line_id, product_id, category, amount_paisa] of a document's facts, sorted */
    protected function factsOf(int $documentId): array
    {
        $facts = array_map(fn ($r) => [$r->line_id, $r->product_id === null ? null : (int) $r->product_id, $r->category, (int) $r->amount_paisa], $this->fixture()->select(
            'select line_id, product_id, category, amount_paisa from posting_facts where document_id = ?',
            [$documentId],
        ));
        sort($facts);

        return $facts;
    }

    /**
     * A count document's facts without line_id (a count line has no uuid line; the contract leaves
     * posting_facts.line_id open for it).
     *
     * @return list<array{0: int, 1: string, 2: int}> [product_id, category, amount_paisa], sorted
     */
    protected function productFactsOf(int $documentId): array
    {
        $facts = array_map(fn (array $f) => [$f[1], $f[2], $f[3]], $this->factsOf($documentId));
        sort($facts);

        return $facts;
    }

    /** @return list<array{0: int, 1: int}> the document's saleable movements, sorted */
    protected function sortedMovementsOf(int $documentId): array
    {
        $movements = $this->movementsOf($documentId);
        sort($movements);

        return $movements;
    }

    protected function saleDocumentId(array $sale): int
    {
        return (int) $this->documentOf($sale['doc_id'])->id;
    }

    /** An occurred_at (and its business date) an hour after the current server time, by the device clock. */
    protected function anHourFromNow(): array
    {
        $at = now()->addHour()->setTimezone('Asia/Karachi');

        return ['occurred_at' => $at->format('Y-m-d\TH:i:sP'), 'business_date' => $at->format('Y-m-d')];
    }
}
