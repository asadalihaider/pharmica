<?php

namespace Tests\Support;

use App\Modules\Stock\Data\PurchaseInvoiceData;
use App\Modules\Stock\Data\PurchaseLineData;
use App\Modules\Stock\Data\QuickReceiveData;
use App\Modules\Stock\Data\QuickReceiveLineData;
use App\Modules\Stock\Data\ReceivedBatchData;
use App\Modules\Stock\PurchasePoster;
use App\Modules\Stock\QuickReceivePoster;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Closure;

/**
 * Slice 5a (costing and purchases) helpers: cost state, back-office purchases and quick-receives,
 * and COGS on sales (STK-3, STK-6, STK-7 uncounted costing; core-tables.md sections 3, 16 and 17;
 * flags.md; docs/worked-examples/costing.md; Q-092 to Q-097). Use with SalesFixtures.
 *
 * The test-facing API the tests assume (plain services in server/app/Modules/Stock, Q-093):
 *
 * - `App\Modules\Stock\PurchasePoster::post(PurchaseInvoiceData $invoice, User $by): int` posts a
 *   supplier invoice at once and returns its `documents.id` (doc_type `purchase`, source
 *   `back_office`, `created_by_user_id` = $by). It runs inside the caller's tenant transaction (the
 *   back-office request's, TenantWebContext), joining it; tenant, legal entity and branch come from
 *   the user (TEN-3).
 * - `App\Modules\Stock\QuickReceivePoster::post(QuickReceiveData $receive, User $by): int`, the same
 *   for a quick-receive (doc_type `quick_receive`). The rate per pack is chosen by the poster: the
 *   last trade price (`tenant_products`), or the pack's `catalog_trade_price_paisa` for a product
 *   with no trade price in the branch (STK-6).
 * - DTOs in `App\Modules\Stock\Data`, readonly, built with named arguments:
 *   - `PurchaseInvoiceData(int $supplierId, string $invoiceNumber, string $invoiceDate (Y-m-d),
 *     array $lines (list<PurchaseLineData>), bool $reissueConfirmed = false, bool $warningsChecked = false)`;
 *   - `PurchaseLineData(int $productId, int $packId, int $billedPacks, int $bonusPacks, int $ratePaisa,
 *     int $discountPaisa, int $taxPaisa, ?int $quickReceiveLineId = null, array $batches = [])`,
 *     the columns of `supplier_invoice_lines`; `ratePaisa` is the billed rate per pack; `batches`
 *     (list<ReceivedBatchData>) splits billed plus bonus packs over batches (slice 13a, Q-175);
 *   - `ReceivedBatchData(int $packs, bool $notPrinted = false, ?string $number = null,
 *     ?string $expiryMonth = null (YYYY-MM), ?int $mrpPaisa = null (for the largest pack), bool $updateBatchMrp = false)`;
 *   - `QuickReceiveData(int $supplierId, array $lines (list<QuickReceiveLineData>), bool $warningsChecked = false)`;
 *   - `QuickReceiveLineData(int $productId, int $packId, int $packs, ?int $mrpPaisa = null,
 *     ?string $batchNumber = null, ?string $expiryMonth = null)`: MRP required, batch optional (Q-175).
 *   The helpers below default an invoice line to one "not printed" batch row and a quick-receive
 *   line to the largest pack's reference MRP, so earlier slices' tests keep their meaning.
 * - Refusals throw `App\Modules\Stock\Exceptions\ReceivingRefused` (a RuntimeException) with a public
 *   readonly string `$reason`: `duplicate_invoice` (Q-096), `short_of_quick_receive` (an invoice line
 *   with fewer units than the quick-receive line it settles, Q-095) or `quick_receive_line_settled`
 *   (the quick-receive line was already settled, Q-095). Nothing is written.
 * - A user who is not an owner or manager gets `Illuminate\Auth\Access\AuthorizationException`
 *   from either poster; nothing is written (STK-6, Q-093).
 * - `reissueConfirmed: true` records the acting manager or owner in
 *   `supplier_invoices.reissue_confirmed_by_user_id` (Q-096).
 * - `php artisan stock:flag-unmatched-quick-receives`, scheduled hourly in routes/console.php, raises
 *   `QUICK_RECEIVE_UNMATCHED` (document level, on the quick-receive's document) once for each
 *   quick-receive whose lines no invoice line settles 48 hours after `received_at`, and sets
 *   `quick_receives.unmatched_flagged_at`, for every tenant (Q-095).
 *
 * Filament (admin panel, owner and manager only, Q-093), resources named after their tables so
 * Filament's default slugs apply:
 * - `App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource` (/admin/supplier-invoices),
 *   create page `App\Filament\Resources\SupplierInvoices\Pages\CreateSupplierInvoice` with form
 *   fields `supplier_id`, `invoice_number`, `invoice_date`, `reissue_confirmed` and a repeater
 *   `lines` of `product_id`, `pack_id`, `billed_packs`, `bonus_packs`, `rate_paisa`,
 *   `discount_paisa`, `tax_paisa`, `quick_receive_line_id` (amounts in paisa, as stored);
 * - `App\Filament\Resources\QuickReceives\QuickReceiveResource` (/admin/quick-receives), create page
 *   `App\Filament\Resources\QuickReceives\Pages\CreateQuickReceive` with `supplier_id` and a repeater
 *   `lines` of `product_id`, `pack_id`, `packs`;
 * - `App\Filament\Resources\Suppliers\SupplierResource` (/admin/suppliers).
 *
 * Cost state set up directly (counted stock comes with slice 5b's counts and opening stock): a
 * saleable `stock_balances` row and a `product_costs` row with `counted` true. The quantity is the
 * balance, the value `product_costs.value_paisa` (Q-092).
 */
trait CostingFixtures
{
    /** Activates a product in the tenant's branch with a trade price for one pack (STK-7, Q-093). */
    protected function activate(array $tenant, int $productId, int $tradePricePaisa, int $tradePriceUnits): void
    {
        $this->fixture()->insert(
            'insert into tenant_products (tenant_id, legal_entity_id, branch_id, product_id, activated_at, trade_price_paisa, trade_price_units)
             values (?, ?, ?, ?, now(), ?, ?)',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $productId, $tradePricePaisa, $tradePriceUnits],
        );
    }

    /** A counted product's cost state: Q on hand, V in paisa; the rate defaults to (V, Q) when Q > 0. */
    protected function counted(array $tenant, int $productId, int $q, int $v, ?int $rateAmount = null, ?int $rateUnits = null): void
    {
        if ($rateAmount === null && $q > 0) {
            [$rateAmount, $rateUnits] = [$v, $q];
        }

        $this->fixture()->insert(
            "insert into stock_balances (tenant_id, legal_entity_id, branch_id, product_id, stock_state, quantity_base_units)
             values (?, ?, ?, ?, 'saleable', ?)",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $productId, $q],
        );
        $this->fixture()->insert(
            'insert into product_costs (tenant_id, legal_entity_id, branch_id, product_id, counted, value_paisa, rate_amount_paisa, rate_units, change_xid)
             values (?, ?, ?, ?, true, ?, ?, ?, pg_current_xact_id())',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $productId, $v, $rateAmount, $rateUnits],
        );
    }

    protected function makeSupplier(array $tenant, string $name = 'Muller & Phipps'): int
    {
        return $this->fixture()->selectOne(
            'insert into suppliers (tenant_id, legal_entity_id, branch_id, name) values (?, ?, ?, ?) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $name],
        )->id;
    }

    protected function setTaxProfile(array $tenant, string $profile): void
    {
        $this->fixture()->update('update tenants set tax_profile = ? where id = ?', [$profile, $tenant['tenant_id']]);
    }

    /**
     * Runs the callback as a logged-in back-office user, the way TenantWebContext runs a request:
     * one tenant transaction for the tenant, the user loaded under row-level security and bound.
     *
     * @template T
     *
     * @param  Closure(User): T  $callback
     * @return T
     */
    protected function asUser(array $tenant, int $userId, Closure $callback): mixed
    {
        $transaction = app(TenantTransaction::class);

        return $transaction->run(new TenantContext(tenantId: $tenant['tenant_id'], role: ''), function () use ($transaction, $userId, $callback) {
            $user = User::query()->findOrFail($userId);
            $transaction->bindUser($user);

            return $callback($user);
        });
    }

    /** Posts a supplier invoice as the user; returns its documents.id. */
    protected function postPurchase(array $tenant, int $userId, PurchaseInvoiceData $invoice): int
    {
        return $this->asUser($tenant, $userId, fn (User $user) => app(PurchasePoster::class)->post($invoice, $user));
    }

    /** Posts a quick-receive as the user; returns its documents.id. */
    protected function postQuickReceive(array $tenant, int $userId, QuickReceiveData $receive): int
    {
        return $this->asUser($tenant, $userId, fn (User $user) => app(QuickReceivePoster::class)->post($receive, $user));
    }

    /** @param list<PurchaseLineData> $lines */
    protected function invoice(int $supplierId, array $lines, string $number = 'INV-1001', string $date = '2026-12-10', bool $reissue = false, bool $warningsChecked = false): PurchaseInvoiceData
    {
        return new PurchaseInvoiceData(
            supplierId: $supplierId,
            invoiceNumber: $number,
            invoiceDate: $date,
            lines: $lines,
            reissueConfirmed: $reissue,
            warningsChecked: $warningsChecked,
        );
    }

    /** An invoice line for a product made by makeProduct (its pack). */
    /**
     * An invoice line for a product made by makeProduct (its pack). Without $batches, one "not
     * printed" batch row covers billed plus bonus packs (Q-175).
     *
     * @param  list<ReceivedBatchData>|null  $batches
     */
    protected function invoiceLine(array $product, int $billedPacks, int $ratePaisa, int $bonusPacks = 0, int $discountPaisa = 0, int $taxPaisa = 0, ?int $quickReceiveLineId = null, ?array $batches = null): PurchaseLineData
    {
        return new PurchaseLineData(
            productId: $product['product_id'],
            packId: $product['pack_id'],
            billedPacks: $billedPacks,
            bonusPacks: $bonusPacks,
            ratePaisa: $ratePaisa,
            discountPaisa: $discountPaisa,
            taxPaisa: $taxPaisa,
            quickReceiveLineId: $quickReceiveLineId,
            batches: $batches ?? [new ReceivedBatchData(packs: $billedPacks + $bonusPacks, notPrinted: true)],
        );
    }

    /** A batch row of an invoice line (Q-175): a printed batch, MRP for the largest pack. */
    protected function batchRow(int $packs, string $number, string $expiryMonth, int $mrpPaisa, bool $updateBatchMrp = false): ReceivedBatchData
    {
        return new ReceivedBatchData(packs: $packs, number: $number, expiryMonth: $expiryMonth, mrpPaisa: $mrpPaisa, updateBatchMrp: $updateBatchMrp);
    }

    /** The reference MRP of the product's largest pack (Q-061). */
    protected function largestPackMrp(array $product): int
    {
        return (int) $this->fixture()->selectOne(
            'select reference_mrp_paisa from packs where product_id = ? order by pack_units desc, id limit 1',
            [$product['product_id']],
        )->reference_mrp_paisa;
    }

    /** @param list<QuickReceiveLineData> $lines */
    protected function quickReceive(int $supplierId, array $lines, bool $warningsChecked = false): QuickReceiveData
    {
        return new QuickReceiveData(supplierId: $supplierId, lines: $lines, warningsChecked: $warningsChecked);
    }

    /** A quick-receive line; MRP defaults to the largest pack's reference MRP (Q-175). */
    protected function quickReceiveLine(array $product, int $packs, ?int $mrpPaisa = null, ?string $batchNumber = null, ?string $expiryMonth = null): QuickReceiveLineData
    {
        return new QuickReceiveLineData(
            productId: $product['product_id'],
            packId: $product['pack_id'],
            packs: $packs,
            mrpPaisa: $mrpPaisa ?? $this->largestPackMrp($product),
            batchNumber: $batchNumber,
            expiryMonth: $expiryMonth,
        );
    }

    /** The quick_receives row of a quick-receive document. */
    protected function quickReceiveOf(int $documentId): ?object
    {
        return $this->fixture()->selectOne('select * from quick_receives where document_id = ?', [$documentId]);
    }

    /** @return list<object> quick_receive_lines rows of a quick-receive document, in id order */
    protected function quickReceiveLinesOf(int $documentId): array
    {
        return $this->fixture()->select(
            'select l.* from quick_receive_lines l
             join quick_receives q on q.tenant_id = l.tenant_id and q.id = l.quick_receive_id
             where q.document_id = ? order by l.id',
            [$documentId],
        );
    }

    /** @return list<int> posting-fact amounts of a document (any source) in one category, in insert order */
    protected function factAmounts(int $documentId, string $category): array
    {
        return array_map(fn ($r) => (int) $r->amount_paisa, $this->fixture()->select(
            'select amount_paisa from posting_facts where document_id = ? and category = ? order by id',
            [$documentId, $category],
        ));
    }

    /** @return list<string> categories of every posting fact of a document, in insert order */
    protected function factCategories(int $documentId): array
    {
        return array_map(fn ($r) => $r->category, $this->fixture()->select(
            'select category from posting_facts where document_id = ? order by id',
            [$documentId],
        ));
    }

    /** @return list<array{0: int, 1: int}> [product_id, quantity_base_units] of the document's saleable movements */
    protected function movementsOf(int $documentId): array
    {
        return array_map(fn ($r) => [(int) $r->product_id, (int) $r->quantity_base_units], $this->fixture()->select(
            "select product_id, quantity_base_units from stock_movements where document_id = ? and stock_state = 'saleable' order by id",
            [$documentId],
        ));
    }

    /** @return list<string> flag codes on a document by documents.id */
    protected function flagsOfDocument(int $documentId): array
    {
        return array_map(fn ($r) => $r->code, $this->fixture()->select(
            'select code from document_flags where document_id = ? order by id',
            [$documentId],
        ));
    }

    protected function costRow(array $tenant, int $productId): ?object
    {
        return $this->fixture()->selectOne(
            'select * from product_costs where tenant_id = ? and branch_id = ? and product_id = ?',
            [$tenant['tenant_id'], $tenant['branch_id'], $productId],
        );
    }

    /**
     * Asserts the cost state: Q (saleable balance), V (product_costs.value_paisa) and, when given,
     * the rate pair (rate_amount_paisa, rate_units).
     *
     * @param  array{0: int, 1: int}|null  $rate
     */
    protected function assertCostState(array $tenant, int $productId, int $q, int $v, ?array $rate = null, string $message = ''): void
    {
        $this->assertSame($q, $this->balance($tenant, $productId), trim("{$message} Q"));
        $row = $this->costRow($tenant, $productId);
        $this->assertNotNull($row, trim("{$message} product_costs row"));
        $this->assertSame($v, (int) $row->value_paisa, trim("{$message} V"));
        if ($rate !== null) {
            $this->assertSame($rate, [(int) $row->rate_amount_paisa, (int) $row->rate_units], trim("{$message} rate"));
        }
    }

    /**
     * Sends and posts a one-line sale of $quantity base units through the device path; returns the
     * sale document (its doc_id is the key for postingOf, documentOf and cogsOf).
     */
    protected function sell(array $device, int $sequence, array $product, int $quantity, bool $offline = false, array $envelope = []): array
    {
        $line = $this->saleLine($product['product_id'], $product['pack_id'], $quantity, ['pack_units' => 20]);
        $sale = $this->sale($device, $sequence, [$line], array_replace(['captured_offline' => $offline], $envelope));

        $this->sendSale($device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertContains($this->postingOf($sale['doc_id'])?->status, ['posted', 'posted_flagged'], "sale {$sequence} posted");

        return $sale;
    }

    /** @return list<int> COGS amounts of a sale, in insert order */
    protected function cogsOf(array $sale): array
    {
        return $this->factAmounts((int) $this->documentOf($sale['doc_id'])->id, 'COGS');
    }
}
