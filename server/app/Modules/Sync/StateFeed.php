<?php

namespace App\Modules\Sync;

use App\Modules\Devices\RecoveryKeys;
use App\Modules\Stock\BatchFacts;
use App\Modules\Stock\RecalledBatches;
use App\Modules\Stock\ShelfEstimate;
use App\Modules\Tenancy\StoreBilling;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * GET /sync/state (SYN-5; sync-api.yaml StateResponse; core-tables.md "Change tracking for
 * /sync/state"; Q-050, Q-054, Q-055).
 *
 * The cursor is pg_snapshot_xmin(pg_current_snapshot()), taken first in the request's read
 * transaction. Every transaction not visible to that snapshot has an ID at or above it, so a
 * pull from that cursor returns any row such a transaction wrote, however late it commits;
 * duplicates are expected. Products and packs are the whole global catalog; batches and stock
 * are the device's branch only (row-level security limits them to the tenant); credit_limits
 * cover the whole tenant (Q-066), as do promo_codes (Q-129). pack_prices stays empty until the
 * slice that creates its source.
 * cashiers are the users of the device's branch with a PIN who are not disabled (SYN-7, Q-079,
 * Q-111); deletions carries only cashiers disabled or without a PIN since the cursor (Q-116).
 * Every response also carries the tenant recovery public key (SYN-2, Q-047) and a fresh licence
 * lease and the key that verifies it (SYN-4, Q-078, Q-086), and the store's bill discount limit
 * (PRM-2, Q-127, Q-132).
 * batches and shelf_mrps go only to a device whose latest call reported the `shelf-mrp`
 * capability, whole when it first reported it at or after the cursor; otherwise a batch and the
 * product's shelf_mrps item are re-sent when the product's lots, batches, saleable balance or
 * counted state changed, or a recall of it was recorded or withdrawn, since presumed_gone, recalled
 * and the shelf MRPs follow from them (Q-174 to Q-176, Q-222).
 * recalls is the whole list of numbers under a standing recall of the branch on every response, to
 * every device, on record or not (RX-5, SAF-1, Q-223).
 */
final class StateFeed
{
    public function __construct(
        private readonly RecoveryKeys $recoveryKeys,
        private readonly LeaseIssuer $leases,
        private readonly PostedThrough $postedThrough,
        private readonly ShelfEstimate $shelf,
        private readonly BatchFacts $batchFacts,
        private readonly RecalledBatches $recalled,
    ) {}

    private const CURSOR = '/^[0-9]{1,19}$/';

    /** Whether a cursor sent by a device is well formed. */
    public static function validCursor(mixed $cursor): bool
    {
        return is_string($cursor) && preg_match(self::CURSOR, $cursor) === 1;
    }

    /**
     * Must run inside the device's tenant transaction.
     *
     * @return array{cursor: string, full: bool, changes: array<string, list<array<string, mixed>>>, posted_through: list<array<string, int>>, recovery_public_key: string, lease_public_key: string, max_discount_percent: int, store_name: string, offline_refund_cap_paisa: int, return_window_days: int, branch_code: string, sell_through: bool, expiry_margin_days: int, recalls: list<array{recall_id: int, product_id: int, number: string, to_pull: bool}>, lease: array{bytes: string, signature: string}, store_unpaid: bool}
     */
    public function pull(TenantContext $device, ?string $cursor): array
    {
        $next = DB::selectOne('select pg_snapshot_xmin(pg_current_snapshot())::text as c')->c;
        $recalls = $this->recalled->standing($device->branchId);
        [$batches, $shelfMrps] = $this->shelfState($device, $cursor, $recalls);

        return [
            'cursor' => $next,
            'full' => $cursor === null,
            'changes' => [
                'products' => $this->products($device->branchId, $cursor),
                'packs' => $this->packs($cursor),
                'pack_prices' => [],
                'batches' => $batches,
                'stock_snapshot' => $this->stock($device->branchId, $cursor),
                'shelf_mrps' => $shelfMrps,
                'credit_limits' => $this->creditLimits($cursor),
                'cashiers' => $this->cashiers($device->branchId, $cursor),
                'promo_codes' => $this->promoCodes($cursor),
                'prescribers' => $this->prescribers($cursor),
                'bills' => $this->bills($device->branchId, $cursor),
                'deletions' => $this->cashierDeletions($device->branchId, $cursor),
            ],
            'posted_through' => $this->postedThrough->marks($device->branchId),
            'recovery_public_key' => Base64Url::encode($this->recoveryKeys->publicKeyFor($device->tenantId)),
            'lease_public_key' => Base64Url::encode($this->leases->publicKey()),
            'max_discount_percent' => (int) DB::selectOne('select max_discount_percent from tenants where id = ?', [$device->tenantId])->max_discount_percent,
            // The store's name for the counter's top bar and lock screen (Q-146).
            'store_name' => (string) DB::selectOne('select name from tenants where id = ?', [$device->tenantId])->name,
            // The most a counter refunds in cash per shift while offline (RET-1, Q-162).
            'offline_refund_cap_paisa' => (int) DB::selectOne('select offline_refund_cap_paisa from tenants where id = ?', [$device->tenantId])->offline_refund_cap_paisa,
            // How many days after a sale a return is accepted (RET-1, Q-163).
            'return_window_days' => (int) DB::selectOne('select return_window_days from tenants where id = ?', [$device->tenantId])->return_window_days,
            // The branch part of receipt numbers, renamed by the owner (SYN-3, Q-164).
            'branch_code' => (string) DB::selectOne('select code from branches where id = ?', [$device->branchId])->code,
            // Whether an online counter may sell a counted product beyond stock (STK-5, Q-194).
            'sell_through' => (bool) DB::selectOne('select sell_through from tenants where id = ?', [$device->tenantId])->sell_through,
            // The store's expiry margin for the counter's batch question (SAF-1, Q-190, Q-200).
            'expiry_margin_days' => (int) DB::selectOne('select expiry_margin_days from tenants where id = ?', [$device->tenantId])->expiry_margin_days,
            // Batch numbers never sold, and which of them the shelf is still to be checked for (RX-5, SAF-1).
            'recalls' => array_map(fn (object $r) => [
                'recall_id' => $r->recall_id, 'product_id' => $r->product_id, 'number' => $r->number, 'to_pull' => $r->to_pull,
            ], $recalls),
            'lease' => $this->leases->issue($device),
            // While true the counter refuses new sales and pay-outs (PRM-6, Q-219).
            'store_unpaid' => app(StoreBilling::class)->unpaid($device->tenantId),
        ];
    }

    /**
     * capture_level and controlled come from the concept's classification under the rule version
     * in force; with no concept or no such classification, acknowledgement and not controlled
     * (Q-027, Q-055). A product is re-sent when it changed, when its concept's classification
     * under the version in force changed, and every product when any rule version changed.
     */
    private function products(int $branchId, ?string $cursor): array
    {
        $sql = "with in_force as (
                    select id from rule_versions
                    where in_force_from is not null and in_force_from <= current_date
                    order by in_force_from desc limit 1
                )
                select p.id, p.brand_name as name, p.concept_id is not null as linked,
                       coalesce(c.capture_level, 'acknowledgement') as capture_level,
                       coalesce(c.controlled, false) as controlled,
                       k.form, k.ingredients, k.strength,
                       case when c.concept_id is not null then k.id end as substitute_concept_id,
                       to_char(t.pinned_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') as pinned_at
                from products p
                left join concepts k on k.id = p.concept_id
                left join tenant_products t on t.product_id = p.id and t.branch_id = ?
                left join concept_classifications c
                    on c.concept_id = p.concept_id and c.rule_version_id = (select id from in_force)";
        $bindings = [$branchId];

        if ($cursor !== null) {
            $sql .= ' where p.change_xid >= ?::xid8
                         or c.change_xid >= ?::xid8
                         or t.change_xid >= ?::xid8
                         or exists (select 1 from rule_versions r where r.change_xid >= ?::xid8)';
            $bindings = [$branchId, $cursor, $cursor, $cursor, $cursor];
        }

        return array_map(fn (object $p) => [
            'id' => (int) $p->id,
            'name' => (string) $p->name,
            'linked' => (bool) $p->linked,
            'capture_level' => (string) $p->capture_level,
            'controlled' => (bool) $p->controlled,
            'form' => $p->form,
            // For salt search, and which products may stand in for one another (SAF-3, Q-249, Q-250).
            'ingredients' => $p->ingredients,
            'strength' => $p->strength,
            'substitute_concept_id' => $p->substitute_concept_id === null ? null : (int) $p->substitute_concept_id,
            'pinned_at' => $p->pinned_at,
        ], DB::select($sql.' order by p.id', $bindings));
    }

    private function packs(?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'where');

        return array_map(fn (object $p) => [
            'id' => (int) $p->id,
            'product_id' => (int) $p->product_id,
            'gtin' => $p->gtin,
            'pack_units' => (int) $p->pack_units,
            'conversion_version' => (int) $p->conversion_version,
            'reference_mrp_paisa' => (int) $p->reference_mrp_paisa,
            // The catalogue pack name ("Strip", "Box"); null shows "Pack of N" (CAT-1, Q-147).
            'pack_name' => $p->pack_name,
        ], DB::select(
            "select id, product_id, gtin, pack_units, conversion_version, reference_mrp_paisa, pack_name from packs {$where} order by id",
            $bindings,
        ));
    }

    /**
     * batches and shelf_mrps for the device (Q-176): empty without the price fix; whole when the
     * fix was first reported at or after the cursor; otherwise those of products whose lots,
     * batches, saleable balance, counted state or recalls changed. recalled: a standing recall
     * names the batch's number, whatever its expiry (RX-5, Q-222).
     *
     * @param  list<object>  $recalls  RecalledBatches::standing
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function shelfState(TenantContext $device, ?string $cursor, array $recalls): array
    {
        $since = DB::selectOne('select shelf_mrp_since_xid::text as x from devices where id = ?', [$device->deviceId])?->x;
        if ($since === null) {
            return [[], []];
        }

        $whole = $cursor === null || DB::selectOne('select ?::xid8 >= ?::xid8 as w', [$since, $cursor])->w;
        $branchId = $device->branchId;
        $products = $whole ? null : array_map(fn ($r) => (int) $r->product_id, DB::select(
            "select product_id from receipt_lots where branch_id = ? and change_xid >= ?::xid8
             union select product_id from batches where branch_id = ? and change_xid >= ?::xid8
             union select product_id from stock_balances where branch_id = ? and stock_state = 'saleable' and change_xid >= ?::xid8
             union select product_id from product_costs where branch_id = ? and change_xid >= ?::xid8
             union select product_id from stock_marks where branch_id = ? and change_xid >= ?::xid8
             union select product_id from recalls where branch_id = ? and change_xid >= ?::xid8",
            [$branchId, $cursor, $branchId, $cursor, $branchId, $cursor, $branchId, $cursor, $branchId, $cursor, $branchId, $cursor],
        ));

        $estimate = $this->shelf->forProducts($branchId, $products);
        $facts = $this->batchFacts->forBranch($branchId, $products);

        $recalled = [];
        foreach ($recalls as $r) {
            $recalled[$r->product_id][$r->number_key] = true;
        }

        $batchFilter = $products === null ? '' : ' and (product_id = any(?::bigint[]))';
        $batchBindings = $products === null ? [$branchId] : [$branchId, '{'.implode(',', $products).'}'];
        $batches = array_map(fn (object $b) => [
            'batch_id' => (int) $b->id,
            'product_id' => (int) $b->product_id,
            'number' => (string) $b->number,
            'expiry' => (string) $b->expiry,
            'printed_mrp_paisa' => (int) $b->printed_mrp_paisa,
            'presumed_gone' => $estimate[(int) $b->product_id]['batches'][(int) $b->id] ?? false,
            // A known fact, not the estimate: the counter's expiry question skips only these (Q-201).
            'confirmed_gone' => $facts[(int) $b->id]->confirmed_gone ?? false,
            'recalled' => isset($recalled[(int) $b->product_id][RecalledBatches::key((string) $b->number)]),
        ], DB::select(
            "select id, product_id, number, to_char(expiry, 'YYYY-MM-DD') as expiry, printed_mrp_paisa
             from batches where branch_id = ?{$batchFilter} order by id",
            $batchBindings,
        ));

        ksort($estimate);
        $shelfMrps = [];
        foreach ($estimate as $productId => $e) {
            $shelfMrps[] = ['product_id' => $productId, 'lowest_mrp_paisa' => $e['lowest_mrp_paisa'], 'reference_counts' => $e['reference_counts']];
        }

        return [$batches, $shelfMrps];
    }

    private function stock(int $branchId, ?string $cursor): array
    {
        // A balance is re-sent when it or its product's counted state changed (STK-5, STK-7).
        $where = $cursor === null ? '' : 'and (s.change_xid >= ?::xid8 or c.change_xid >= ?::xid8)';
        $bindings = $cursor === null ? [] : [$cursor, $cursor];

        return array_map(fn (object $s) => [
            'product_id' => (int) $s->product_id,
            'stock_state' => (string) $s->stock_state,
            'quantity_base_units' => (int) $s->quantity_base_units,
            'counted' => (bool) $s->counted,
        ], DB::select(
            "select s.product_id, s.stock_state, s.quantity_base_units, coalesce(c.counted, false) as counted
             from stock_balances s
             left join product_costs c on c.tenant_id = s.tenant_id and c.branch_id = s.branch_id and c.product_id = s.product_id
             where s.branch_id = ? {$where} order by s.product_id, s.stock_state",
            [$branchId, ...$bindings],
        ));
    }

    /**
     * Every customer of the tenant except the suspense customer, with its name, phone and the
     * client_uuid it was created offline with (null otherwise; Q-074, Q-075), its limit and khata
     * balance (0 with no entries). A customer is re-sent when its own row or its khata_balances
     * row changed at or above the cursor (SYN-1, ACC-1, Q-066).
     */
    private function creditLimits(?string $cursor): array
    {
        $sql = 'select c.id, c.name, c.phone, c.client_uuid, c.credit_limit_paisa, coalesce(b.balance_paisa, 0) as balance_paisa
                from customers c
                left join khata_balances b on b.tenant_id = c.tenant_id and b.customer_id = c.id
                where not c.is_suspense';
        $bindings = [];

        if ($cursor !== null) {
            $sql .= ' and (c.change_xid >= ?::xid8 or b.change_xid >= ?::xid8)';
            $bindings = [$cursor, $cursor];
        }

        return array_map(fn (object $c) => [
            'customer_id' => (int) $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'client_uuid' => $c->client_uuid,
            'limit_paisa' => (int) $c->credit_limit_paisa,
            'balance_paisa' => (int) $c->balance_paisa,
        ], DB::select($sql.' order by c.id', $bindings));
    }

    /**
     * Users of the device's branch (their home branch) with a PIN set, with their role (Q-088):
     * name is users.name, or the email while it is null, and photo the stored image bytes as
     * base64url, or null (PRM-1, Q-131). Re-sent when the user row changed at or above the cursor
     * (users.change_xid, Q-079).
     */
    private function cashiers(int $branchId, ?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'and');

        return array_map(fn (object $u) => self::cashierItem($u), DB::select(
            "select id, email, name, role, pin_hash, encode(photo, 'base64') as photo from users
             where branch_id = ? and pin_hash is not null and disabled_at is null and role <> 'support' {$where} order by id",
            [$branchId, ...$bindings],
        ));
    }

    /**
     * One sync-api.yaml CashierItem from a users row selected with id, email, name, role,
     * pin_hash and photo as encode(photo, 'base64').
     *
     * @return array{user_id: int, name: string, role: string, pin_hash: string, photo: ?string}
     */
    public static function cashierItem(object $u): array
    {
        return [
            'user_id' => (int) $u->id,
            'name' => (string) ($u->name ?? $u->email),
            'role' => (string) $u->role,
            'pin_hash' => (string) $u->pin_hash,
            'photo' => $u->photo === null ? null : Base64Url::encode((string) base64_decode(str_replace("\n", '', (string) $u->photo), true)),
        ];
    }

    /**
     * Every promo code of the tenant, active or not, so the counter applies them offline; re-sent
     * when the row changed at or above the cursor, never deleted (PRM-2, Q-129).
     */
    private function promoCodes(?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'where');

        return array_map(fn (object $p) => [
            'id' => (int) $p->id,
            'code' => (string) $p->code,
            'percent_off' => (int) $p->percent_off,
            'cap_paisa' => (int) $p->cap_paisa,
            'valid_from' => (string) $p->valid_from,
            'valid_to' => (string) $p->valid_to,
            'active' => (bool) $p->active,
        ], DB::select(
            "select id, code, percent_off, cap_paisa, to_char(valid_from, 'YYYY-MM-DD') as valid_from,
                    to_char(valid_to, 'YYYY-MM-DD') as valid_to, active
             from promo_codes {$where} order by id",
            $bindings,
        ));
    }

    /**
     * Every prescriber of the tenant, re-sent when the row changed (RX-4, Q-237). Patients are never
     * sent, and row-level security hides them from a device (SAF-5, PRM-5).
     */
    private function prescribers(?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'where');

        return array_map(fn (object $p) => [
            'id' => (int) $p->id,
            'name' => (string) $p->name,
            'registration_number' => (string) $p->registration_number,
        ], DB::select("select id, name, registration_number from prescribers {$where} order by id", $bindings));
    }

    /**
     * Users of the device's branch changed since the cursor who are now disabled or have no PIN: the
     * device removes them and their PIN hash (sync-api.yaml DeletionItem `cashier`, Q-116). Worked out
     * from users.change_xid, with no deletions table. A full pull sends none: it replaces the list.
     *
     * @return list<array{entity: string, id: int}>
     */
    private function cashierDeletions(int $branchId, ?string $cursor): array
    {
        if ($cursor === null) {
            return [];
        }

        return array_map(fn (object $u) => ['entity' => 'cashier', 'id' => (int) $u->id], DB::select(
            'select id from users
             where branch_id = ? and change_xid >= ?::xid8 and (pin_hash is null or disabled_at is not null)
             order by id',
            [$branchId, $cursor],
        ));
    }

    /** @return array{0: string, 1: list<string>} the change_xid condition and its binding */
    /**
     * The branch's bills that happened in the last 90 days, each whole with its lines: on a full
     * pull all of them, then those whose bill or any line changed since the cursor (RET-1, Q-162;
     * sync-api.yaml BillItem). A line of an item not in the catalog is marked `provisional` (CAT-3,
     * Q-241).
     *
     * @return list<array<string, mixed>>
     */
    private function bills(int $branchId, ?string $cursor): array
    {
        $changed = $cursor === null ? '' : 'and (b.change_xid >= ?::xid8 or exists (
            select 1 from sale_lines c where c.tenant_id = b.tenant_id and c.sale_bill_id = b.id and c.change_xid >= ?::xid8))';
        $bills = DB::select(
            "select b.id, b.doc_id, b.device_id, b.receipt_number, b.occurred_at, b.customer_id, b.total_paisa, b.udhaar_paisa, b.voided
             from sale_bills b
             where b.branch_id = ? and b.occurred_at >= now() - interval '90 days' {$changed}
             order by b.occurred_at, b.id",
            $cursor === null ? [$branchId] : [$branchId, $cursor, $cursor],
        );

        if ($bills === []) {
            return [];
        }

        $lines = [];
        foreach (DB::select(
            "select l.sale_bill_id, l.line_id, l.product_id, l.pack_units, l.quantity_base_units, l.paid_paisa, l.returned_base_units,
                    (b.document_id, l.line_id) in (
                        select f.document_id, f.line_id from document_flags f where f.code = 'PROVISIONAL_ITEM'
                    ) as provisional
             from sale_lines l join sale_bills b on b.tenant_id = l.tenant_id and b.id = l.sale_bill_id
             where l.sale_bill_id = any (?::bigint[]) order by l.line_id",
            ['{'.implode(',', array_map(fn (object $b) => (int) $b->id, $bills)).'}'],
        ) as $l) {
            $lines[(int) $l->sale_bill_id][] = [
                'line_id' => (string) $l->line_id,
                'product_id' => (int) $l->product_id,
                'pack_units' => (int) $l->pack_units,
                'quantity_base_units' => (int) $l->quantity_base_units,
                'paid_paisa' => (int) $l->paid_paisa,
                'returned_base_units' => (int) $l->returned_base_units,
                'provisional' => (bool) $l->provisional,
            ];
        }

        return array_map(fn (object $b) => [
            'doc_id' => (string) $b->doc_id,
            'device_id' => (int) $b->device_id,
            'receipt_number' => (string) $b->receipt_number,
            'occurred_at' => (new \DateTimeImmutable($b->occurred_at))->format('Y-m-d\TH:i:sP'),
            'customer_id' => $b->customer_id === null ? null : (int) $b->customer_id,
            'total_paisa' => (int) $b->total_paisa,
            'udhaar_paisa' => (int) $b->udhaar_paisa,
            'voided' => (bool) $b->voided,
            'lines' => $lines[(int) $b->id] ?? [],
        ], $bills);
    }

    private function since(?string $cursor, string $keyword): array
    {
        return $cursor === null ? ['', []] : ["{$keyword} change_xid >= ?::xid8", [$cursor]];
    }
}
