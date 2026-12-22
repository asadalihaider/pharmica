<?php

namespace App\Modules\Posting;

use App\Modules\Catalog\Substitutions;
use App\Modules\Ledger\KhataLedger;
use App\Modules\Ledger\TenderLedger;
use App\Modules\Prescriptions\Capture;
use App\Modules\Returns\SaleBills;
use App\Modules\Stock\BatchFacts;
use App\Modules\Stock\CostLedger;
use App\Modules\Stock\CostState;
use App\Modules\Stock\CountAdjustments;
use App\Modules\Stock\RecalledBatches;
use App\Modules\Stock\StockLedger;
use App\Modules\Users\Approvals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Posts one decoded sale inside the caller's transaction (TXN-1, TXN-5; envelope.md section 6).
 * A decodable sale always posts, possibly with flags: unknown products and provisional items
 * move stock against the suspense product, and an unknown customer maps to the tenant's
 * suspense customer.
 *
 * Every sub-ledger is written in the same transaction (ACC-1): stock; one tender entry per
 * tender except udhaar (ACC-4); one khata entry per udhaar tender for the sale's customer,
 * flagged CREDIT_LIMIT_EXCEEDED when the balance after it is above the customer's limit; and a
 * CASH_ROUNDING posting fact when the bill was rounded. Tenders (udhaar included) that do not
 * add up to total_paisa are flagged TENDER_MISMATCH (Q-021, Q-065, Q-068).
 *
 * Each line posts a COGS fact at the cost when the sale posts, not when it happened (STK-3,
 * Q-097; no backfill of sales posted before slice 5a). An uncounted product costs at its last
 * receipt or activation trade price and, its quantity being unknown, is never flagged
 * NEGATIVE_STOCK (STK-7). A line whose product has no cost at all (the suspense product, or one
 * never received or activated in the branch) posts no COGS and is flagged NO_COST (Q-101).
 *
 * A line that happened before a count of its product but posts after it (a late bill) posts as
 * usual, then moves its units back against the latest such count (CountAdjustments; STK-10,
 * Q-098, Q-104, Q-105).
 *
 * A line of a counted product that leaves the branch's saleable stock below zero, line by line
 * in bill order, still posts and carries one line flag (STK-4, STK-5; Q-194, Q-198):
 * STOCK_OVERRIDE when its approval_ref (from schema version 2) is a stock_override approval this
 * device got and no other document used; else SELL_THROUGH when the sale was captured online while
 * the store's sell-through is on; else NEGATIVE_STOCK. Only saleable stock counts. An exchange's
 * new lines can only be NEGATIVE_STOCK.
 */
final class SalePoster
{
    public function __construct(
        private readonly PostingRecorder $recorder,
        private readonly StockLedger $ledger,
        private readonly TenderLedger $tenders,
        private readonly KhataLedger $khata,
        private readonly CostLedger $costs,
        private readonly CountAdjustments $counts,
        private readonly CustomerResolver $customers,
        private readonly SaleBills $bills,
        private readonly Approvals $approvals,
        private readonly BatchFacts $batchFacts,
        private readonly RecalledBatches $recalled,
        private readonly Capture $capture,
        private readonly Substitutions $substitutions,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, device_id, clear-text fields)
     * @param  object  $document  the decoded sale
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $streamFlags  SEQUENCE_GAP and SEQUENCE_FORK from the device stream (Q-035, Q-080)
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, object $document, array $streamFlags): string
    {
        $flags = $streamFlags;
        $body = $document->body;

        // The sale's customer goes on its documents row for the web's last bill (Q-158).
        $customer = $this->customerFor($db, $row, $body->customer ?? null, $flags);
        $documentRow = $this->recorder->createDocument($db, $row, $document, $customer === null ? null : (int) $customer->id);

        $sellThrough = ! $document->captured_offline
            && (bool) $db->selectOne('select sell_through from tenants where id = ?', [$row->tenant_id])->sell_through;
        // Only schema version 2 and later carry an approval's UUID in approval_ref (Q-198).
        $override = fn (object $line): bool => $document->schema_version >= 2 && is_string($line->approval_ref ?? null)
            && $this->approvals->useStockOverride($db, $row, $line->approval_ref, (int) $documentRow->id);
        $billLines = $this->postLines($db, $row, $documentRow, $body->lines, $flags, $sellThrough, $override);
        $this->flagCatalog($db, $row, $body, $flags);
        $this->flagBatches($db, $row, $document, $billLines, $flags);
        $this->substitutions->record($db, $row, $document, $documentRow, $body->lines, $billLines, $flags);

        $tendered = 0;
        $entries = [];
        $udhaar = [];
        foreach ($body->tenders as $tender) {
            $tendered += (int) $tender->amount_paisa;

            if ($tender->method === 'udhaar') {
                $udhaar[] = (int) $tender->amount_paisa;
            } else {
                $entries[] = ['method' => $tender->method, 'amount_paisa' => (int) $tender->amount_paisa, 'reference' => $tender->reference ?? null];
            }
        }

        $this->tenders->record($db, $row, $documentRow, (int) $row->device_id, $document->shift_id, $entries);

        // The schema requires a customer with any udhaar tender (Q-021).
        if ($udhaar !== [] && $customer !== null) {
            $balance = $this->khata->record($db, $row, $documentRow, $customer, $udhaar);

            if ($balance > (int) $customer->credit_limit_paisa) {
                $flags[] = [null, 'CREDIT_LIMIT_EXCEEDED', [
                    'customer_id' => (int) $customer->id,
                    'balance_paisa' => $balance,
                    'credit_limit_paisa' => (int) $customer->credit_limit_paisa,
                ]];
            }
        }

        if ($tendered !== (int) $body->total_paisa) {
            $flags[] = [null, 'TENDER_MISMATCH', ['tendered_paisa' => $tendered, 'total_paisa' => (int) $body->total_paisa]];
        }

        $rounding = (int) $body->cash_rounding_paisa;
        if ($rounding !== 0) {
            $db->insert(
                "insert into posting_facts (tenant_id, legal_entity_id, branch_id, document_id, line_id, product_id, category, amount_paisa)
                 values (?, ?, ?, ?, null, null, 'CASH_ROUNDING', ?)",
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $rounding],
            );
        }

        // The bill and its lines, so any counter can return against it (RET-1, Q-162).
        $this->bills->record($db, $row, $document, $documentRow, $customer === null ? null : (int) $customer->id,
            (int) $body->total_paisa, array_sum($udhaar), $billLines);

        return $this->recorder->finish($db, $row, $documentRow, $flags);
    }

    /**
     * Posts sale lines (of a sale, or the new lines of an exchange; RET-1): stock out of saleable,
     * COGS at the cost when they post, and late-bill count adjustments (STK-3, STK-7, STK-10).
     *
     * @param  list<object>  $lines  sale.schema.json lines
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     * @param  bool  $sellThrough  a line beyond stock is SELL_THROUGH, not NEGATIVE_STOCK
     * @param  (callable(object): bool)|null  $override  whether a line beyond stock has a valid stock override
     * @return list<array{line_id: string, product_id: int, batch_id: ?int, pack_units: int, quantity_base_units: int, paid_paisa: int, cost_paisa: int}>
     */
    public function postLines(Connection $db, object $row, object $documentRow, array $lines, array &$flags, bool $sellThrough = false, ?callable $override = null): array
    {
        $movements = [];
        foreach ($lines as $line) {
            $productId = $this->productFor($db, $line, $flags);
            $movements[] = [
                'product_id' => $productId,
                'batch_id' => $this->batchFor($db, $row, $line, $productId),
                'stock_state' => 'saleable',
                'quantity_base_units' => -(int) $line->quantity_base_units,
                'source_line_id' => $line->line_id,
            ];
        }

        // Cost state locked in sorted product order before the balances (STK-9), COGS line by line.
        $states = $this->costs->lock($db, $row, array_column($movements, 'product_id'));
        $cogs = [];
        foreach ($movements as $m) {
            $amount = $this->costs->issue($states[$m['product_id']], -$m['quantity_base_units']);
            $cogs[] = [$m['source_line_id'], $m['product_id'], $amount];

            if ($amount === null) {
                $flags[] = [$m['source_line_id'], 'NO_COST', ['product_id' => $m['product_id']]];
            }
        }

        // A line that happened before a count but posts after it moves back against that count
        // (STK-10, Q-098, Q-104, Q-105), read under the product locks.
        $sold = array_map(fn (array $m, array $c) => [$c[0], $c[1], -$m['quantity_base_units'], $c[2]], $movements, $cogs);
        $adjustments = $this->counts->adjust($db, $row, $documentRow, $states, $sold);

        // Read under the cost locks, before this sale's movements (STK-9).
        $missing = $this->flagBeyondStock($db, $row, $lines, $movements, $states, array_column(array_column($adjustments, 'fact'), 0), $flags, $sellThrough, $override);
        foreach ($missing as $i => $units) {
            $movements[$i]['missing_base_units'] = $units;
        }

        foreach ($adjustments as $adjustment) {
            $movements[] = $adjustment['movement'];
        }

        $this->flagRegister($this->ledger->record($db, $row, $documentRow, $movements), $flags);

        foreach ($states as $state) {
            $this->costs->save($db, $row, $state);
        }
        foreach ($cogs as [$lineId, $productId, $amount]) {
            $this->costs->fact($db, $row, $documentRow->id, $lineId, $productId, 'COGS', $amount ?? 0);
        }
        foreach ($adjustments as $adjustment) {
            [$lineId, $productId, $category, $amount] = $adjustment['fact'];
            $this->costs->fact($db, $row, $documentRow->id, $lineId, $productId, $category, $amount);
        }

        $billLines = [];
        foreach ($lines as $i => $line) {
            $billLines[] = [
                'line_id' => $line->line_id,
                'product_id' => $movements[$i]['product_id'],
                'batch_id' => $movements[$i]['batch_id'],
                'pack_units' => (int) $line->pack_units,
                'quantity_base_units' => (int) $line->quantity_base_units,
                'paid_paisa' => (int) $line->line_amount_paisa - (int) $line->discount_paisa,
                'cost_paisa' => $cogs[$i][2] ?? 0,
            ];
        }

        // What the counter captured for each line, and the prescriptions (RX-1, RX-4).
        $this->capture->record($db, $documentRow, $lines, $billLines, $flags);

        return $billLines;
    }

    /**
     * The products the lines post against, as postLines resolves them.
     *
     * @param  list<object>  $lines
     * @return list<int>
     */
    public function productsOf(Connection $db, array $lines): array
    {
        $ignored = [];

        return array_map(fn (object $line) => (int) $this->productFor($db, $line, $ignored), $lines);
    }

    /**
     * Flags each line of a counted product that leaves saleable stock below zero (STK-4, STK-5).
     * A late-bill line moved back against a count (STK-10) does not lower the stock: not flagged.
     *
     * @param  list<object>  $lines
     * @param  list<array{product_id: int, quantity_base_units: int, source_line_id: string}>  $movements  one per line, in order
     * @param  array<int, CostState>  $states
     * @param  list<string>  $adjustedLineIds
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     * @return array<int, int> line index => its units the stock did not show (SAF-4, Q-244)
     */
    private function flagBeyondStock(Connection $db, object $row, array $lines, array $movements, array $states, array $adjustedLineIds, array &$flags, bool $sellThrough, ?callable $override): array
    {
        $counted = array_keys(array_filter($states, fn (CostState $state) => $state->counted));
        if ($counted === []) {
            return []; // an uncounted product's quantity is unknown (STK-7)
        }

        $onHand = array_fill_keys($counted, 0);
        foreach ($db->select(
            "select product_id, quantity_base_units from stock_balances
             where branch_id = ? and stock_state = 'saleable' and product_id = any(?::bigint[])",
            [$row->branch_id, '{'.implode(',', $counted).'}'],
        ) as $balance) {
            $onHand[(int) $balance->product_id] = (int) $balance->quantity_base_units;
        }

        $missing = [];
        foreach ($movements as $i => $m) {
            if (! isset($onHand[$m['product_id']]) || in_array($m['source_line_id'], $adjustedLineIds, true)) {
                continue;
            }

            $onHand[$m['product_id']] += $m['quantity_base_units'];
            if ($onHand[$m['product_id']] >= 0) {
                continue;
            }

            $code = match (true) {
                $override !== null && $override($lines[$i]) => 'STOCK_OVERRIDE',
                $sellThrough => 'SELL_THROUGH',
                default => 'NEGATIVE_STOCK',
            };
            $flags[] = [$m['source_line_id'], $code, ['product_id' => $m['product_id'], 'saleable_after_base_units' => $onHand[$m['product_id']]]];
            $missing[$i] = min(-$m['quantity_base_units'], -$onHand[$m['product_id']]);
        }

        return $missing;
    }

    /**
     * Flags the sale lines of controlled products from their register entries (SAF-4; Q-243,
     * Q-244, Q-247; flags.md). A late bill's count correction is entered too, but flagged once.
     *
     * @param  list<object>  $entries  Register::record
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    private function flagRegister(array $entries, array &$flags): void
    {
        $seen = [];
        foreach ($entries as $e) {
            if ($e->r_kind === 'discrepancy') {
                $flags[] = [$e->r_line_id, 'REGISTER_DISCREPANCY', ['number' => (int) $e->r_number, 'missing_base_units' => (int) $e->r_missing_base_units]];

                continue;
            }
            if (isset($seen[$e->r_line_id])) {
                continue;
            }
            $seen[$e->r_line_id] = true;
            foreach (['LATE_REGISTER_ENTRY' => $e->r_late, 'REGISTER_REISSUED' => $e->r_reissued] as $code => $raised) {
                if ($raised) {
                    $flags[] = [$e->r_line_id, $code, ['number' => (int) $e->r_number]];
                }
            }
        }
    }

    /**
     * The sale's customer: an existing customer; the tenant's suspense customer for an unknown
     * one, flagged UNKNOWN_CUSTOMER (TXN-1); or a customer created offline (offlineCustomer: by
     * client_uuid, else by phone, else created; Q-069, Q-128). Null when the sale names no customer.
     *
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     * @return object|null id, legal_entity_id, branch_id, credit_limit_paisa
     */
    private function customerFor(Connection $db, object $row, ?object $customer, array &$flags): ?object
    {
        if ($customer === null) {
            return null;
        }

        if ($customer->kind === 'new') {
            return $this->offlineCustomer($db, $row, $customer);
        }

        return $this->customers->existing($db, $row, (int) $customer->customer_id, $flags);
    }

    /**
     * A customer created offline, in order: the row with the document's client_uuid, else the
     * tenant's customer with the same phone (digits only), else a new row with the document's
     * name, its phone as digits (null when it has none), the document's legal entity and branch
     * and a limit of 0. An existing row's name and phone are never updated (Q-069, Q-128, Q-150).
     * The insert does nothing on either unique index, so a concurrent posting creates one row.
     *
     * @return object id, legal_entity_id, branch_id, credit_limit_paisa
     */
    private function offlineCustomer(Connection $db, object $row, object $customer): object
    {
        $phone = preg_replace('/[^0-9]/', '', (string) $customer->phone);
        $phone = $phone === '' ? null : $phone;

        $find = fn (): ?object => $db->selectOne(
            'select id, legal_entity_id, branch_id, credit_limit_paisa from customers where client_uuid = ?',
            [$customer->client_uuid],
        ) ?? ($phone === null ? null : $db->selectOne(
            'select id, legal_entity_id, branch_id, credit_limit_paisa from customers where phone = ?',
            [$phone],
        ));

        $found = $find();
        if ($found !== null) {
            return $found;
        }

        $db->insert(
            'insert into customers (tenant_id, legal_entity_id, branch_id, client_uuid, name, phone, credit_limit_paisa, is_suspense)
             values (?, ?, ?, ?, ?, ?, 0, false)
             on conflict do nothing',
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $customer->client_uuid, $customer->name, $phone],
        );

        return $find();
    }

    /**
     * A known product posts as itself. An unknown product posts against the suspense product
     * with UNKNOWN_PRODUCT (TXN-1). A provisional item posts against the suspense product (Q-038),
     * flagged by flagCatalog (CAT-3).
     *
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    private function productFor(Connection $db, object $line, array &$flags): int
    {
        if ($line->item->kind === 'product') {
            $productId = (int) $line->item->product_id;

            if ($this->exists($db, 'products', $productId)) {
                return $productId;
            }

            $flags[] = [$line->line_id, 'UNKNOWN_PRODUCT', ['product_id' => $productId]];
        }

        return $db->selectOne('select id from products where is_suspense')->id;
    }

    /**
     * Catalog flags on a sale's lines (CAT-3; Q-214, Q-215; flags.md). A line of a catalog product
     * with no concept is UNLINKED_PRODUCT. A provisional line is PROVISIONAL_ITEM, and also
     * PROVISIONAL_NAME_ONLY without a scan code; it still posts against the suspense product as
     * sent, even when its scan code now names a catalog pack (`matches_product_id`). Each
     * provisional item joins the linking queue, once per open scan code or store and name.
     *
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    private function flagCatalog(Connection $db, object $row, object $body, array &$flags): void
    {
        foreach ($body->lines as $line) {
            if ($line->item->kind === 'product') {
                $product = $db->selectOne('select concept_id, is_suspense from products where id = ?', [(int) $line->item->product_id]);

                if ($product !== null && $product->concept_id === null && ! $product->is_suspense) {
                    $flags[] = [$line->line_id, 'UNLINKED_PRODUCT', ['product_id' => (int) $line->item->product_id]];
                }

                continue;
            }

            $scanCode = isset($line->item->scan_code) ? (string) $line->item->scan_code : null;
            $name = isset($line->item->name) ? (string) $line->item->name : null;
            $matches = $scanCode === null ? null : $db->selectOne(
                'select k.product_id from packs k join products p on p.id = k.product_id
                 where k.gtin = ? and not p.is_suspense order by k.id limit 1',
                [$scanCode],
            )?->product_id;

            $flags[] = [$line->line_id, 'PROVISIONAL_ITEM', [
                'client_uuid' => (string) $line->item->client_uuid,
                'scan_code' => $scanCode,
                'name' => $name,
                'quantity_base_units' => (int) $line->quantity_base_units,
                'pack_mrp_paisa' => (int) $line->pack_mrp_paisa,
                'matches_product_id' => $matches === null ? null : (int) $matches,
            ]];
            if ($scanCode === null) {
                $flags[] = [$line->line_id, 'PROVISIONAL_NAME_ONLY', ['name' => $name]];
            }

            $db->statement(
                'select queue_provisional_item(?, ?, ?::uuid, ?, ?)',
                [$row->branch_id, (int) $body->cashier_user_id, (string) $line->item->client_uuid, $scanCode, $name],
            );
        }
    }

    /**
     * The batch is recorded only when the line names this branch's batch of the same product, by
     * id, or by the number and expiry read from a scan (STK-2, Q-203).
     */
    private function batchFor(Connection $db, object $row, object $line, int $productId): ?int
    {
        $batchId = $line->batch->batch_id ?? null;

        if ($batchId === null && isset($line->batch->number, $line->batch->expiry)) {
            return $db->selectOne(
                'select id from batches where product_id = ? and branch_id = ? and number = ? and expiry = ?::date',
                [$productId, $row->branch_id, (string) $line->batch->number, (string) $line->batch->expiry],
            )?->id;
        }
        if ($batchId === null) {
            return null;
        }

        $batch = $db->selectOne(
            'select id from batches where id = ? and product_id = ? and branch_id = ?',
            [(int) $batchId, $productId, $row->branch_id],
        );

        return $batch?->id;
    }

    /**
     * Expiry and recall flags on a sale's lines (SAF-1, Q-190, Q-202, Q-224; flags.md), against the sale's date in
     * Asia/Karachi. A line naming a batch that expired before that date is
     * EXPIRED_BATCH_SOLD_OFFLINE (a scanned batch the server does not know uses its scanned expiry).
     * A line without a batch, for a product that had a batch in the store at the sale, not confirmed
     * gone, recalled by then, expired or within the store's margin on that date, is
     * BATCH_NOT_CONFIRMED. A line naming a batch, by id or scanned number, that a recall covered when
     * it sold is RECALLED_BATCH_SOLD_OFFLINE. All post.
     *
     * @param  list<array{line_id: string, product_id: int, batch_id: ?int}>  $billLines
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    private function flagBatches(Connection $db, object $row, object $document, array $billLines, array &$flags): void
    {
        $occurred = CarbonImmutable::parse($document->occurred_at);
        $date = $occurred->setTimezone('Asia/Karachi')->toDateString();
        $margin = (int) $db->selectOne('select expiry_margin_days from tenants where id = ?', [$row->tenant_id])->expiry_margin_days;
        $soon = CarbonImmutable::parse($date)->addDays($margin)->toDateString();

        $byLine = [];
        foreach ($document->body->lines as $line) {
            $byLine[$line->line_id] = $line;
        }
        $productIds = array_values(array_unique(array_map(fn ($l) => $l['product_id'], $billLines)));
        $facts = $this->batchFacts->forBranch((int) $row->branch_id, $productIds);
        $recalled = $this->recalled->at((int) $row->branch_id, $productIds, $occurred);
        $recallOf = fn (int $productId, ?string $number): ?object => $number === null ? null : ($recalled[$productId][RecalledBatches::key($number)] ?? null);

        foreach ($billLines as $billLine) {
            $line = $byLine[$billLine['line_id']] ?? null;
            if ($line === null) {
                continue;
            }
            $number = $billLine['batch_id'] !== null
                ? ($facts[$billLine['batch_id']]->number ?? null)
                : (isset($line->batch->number) ? (string) $line->batch->number : null);
            $recall = $recallOf($billLine['product_id'], $number);
            if ($recall !== null) {
                $flags[] = [$billLine['line_id'], 'RECALLED_BATCH_SOLD_OFFLINE', ['recall_id' => $recall->recall_id, 'number' => $recall->number]];
            }

            $expiry = $billLine['batch_id'] !== null
                ? ($facts[$billLine['batch_id']]->expiry ?? null)
                : (isset($line->batch->number, $line->batch->expiry) ? (string) $line->batch->expiry : null);

            if ($expiry !== null) {
                if ($expiry < $date) {
                    $flags[] = [$billLine['line_id'], 'EXPIRED_BATCH_SOLD_OFFLINE', ['batch_id' => $billLine['batch_id'], 'expiry' => $expiry]];
                }

                continue;
            }
            if (isset($line->batch)) {
                continue;
            }

            $asking = [];
            foreach ($facts as $batchId => $f) {
                if ($f->product_id === $billLine['product_id'] && ! $f->confirmed_gone
                    && ($f->expiry <= $soon || $recallOf($f->product_id, $f->number) !== null)
                    && $f->first_at !== null && $f->first_at <= $occurred->getTimestamp()) {
                    $asking[] = $batchId;
                }
            }
            if ($asking !== []) {
                $flags[] = [$billLine['line_id'], 'BATCH_NOT_CONFIRMED', ['batch_ids' => $asking]];
            }
        }
    }

    private function exists(Connection $db, string $table, int $id): bool
    {
        return $db->selectOne("select exists (select 1 from {$table} where id = ?) as e", [$id])->e;
    }
}
