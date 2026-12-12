<?php

namespace App\Modules\Sync;

use App\Modules\Devices\RecoveryKeys;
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
 * cover the whole tenant (Q-066). pack_prices and deletions stay empty until the slices that
 * create their sources. cashiers are the users of the device's branch with a PIN (SYN-7, Q-079).
 * Every response also carries the tenant recovery public key (SYN-2, Q-047) and a fresh licence
 * lease and the key that verifies it (SYN-4, Q-078, Q-086).
 */
final class StateFeed
{
    public function __construct(
        private readonly RecoveryKeys $recoveryKeys,
        private readonly LeaseIssuer $leases,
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
     * @return array{cursor: string, full: bool, changes: array<string, list<array<string, mixed>>>, posted_through: list<array<string, int>>, recovery_public_key: string, lease_public_key: string, lease: array{bytes: string, signature: string}}
     */
    public function pull(TenantContext $device, ?string $cursor): array
    {
        $next = DB::selectOne('select pg_snapshot_xmin(pg_current_snapshot())::text as c')->c;

        return [
            'cursor' => $next,
            'full' => $cursor === null,
            'changes' => [
                'products' => $this->products($cursor),
                'packs' => $this->packs($cursor),
                'pack_prices' => [],
                'batches' => $this->batches($device->branchId, $cursor),
                'stock_snapshot' => $this->stock($device->branchId, $cursor),
                'credit_limits' => $this->creditLimits($cursor),
                'cashiers' => $this->cashiers($device->branchId, $cursor),
                'deletions' => [],
            ],
            'posted_through' => $this->postedThrough($device->branchId),
            'recovery_public_key' => Base64Url::encode($this->recoveryKeys->publicKeyFor($device->tenantId)),
            'lease_public_key' => Base64Url::encode($this->leases->publicKey()),
            'lease' => $this->leases->issue($device),
        ];
    }

    /**
     * capture_level and controlled come from the concept's classification under the rule version
     * in force; with no concept or no such classification, acknowledgement and not controlled
     * (Q-027, Q-055). A product is re-sent when it changed, when its concept's classification
     * under the version in force changed, and every product when any rule version changed.
     */
    private function products(?string $cursor): array
    {
        $sql = "with in_force as (
                    select id from rule_versions
                    where in_force_from is not null and in_force_from <= current_date
                    order by in_force_from desc limit 1
                )
                select p.id, p.brand_name as name, p.concept_id is not null as linked,
                       coalesce(c.capture_level, 'acknowledgement') as capture_level,
                       coalesce(c.controlled, false) as controlled
                from products p
                left join concept_classifications c
                    on c.concept_id = p.concept_id and c.rule_version_id = (select id from in_force)";
        $bindings = [];

        if ($cursor !== null) {
            $sql .= ' where p.change_xid >= ?::xid8
                         or c.change_xid >= ?::xid8
                         or exists (select 1 from rule_versions r where r.change_xid >= ?::xid8)';
            $bindings = [$cursor, $cursor, $cursor];
        }

        return array_map(fn (object $p) => [
            'id' => (int) $p->id,
            'name' => (string) $p->name,
            'linked' => (bool) $p->linked,
            'capture_level' => (string) $p->capture_level,
            'controlled' => (bool) $p->controlled,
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
        ], DB::select(
            "select id, product_id, gtin, pack_units, conversion_version, reference_mrp_paisa from packs {$where} order by id",
            $bindings,
        ));
    }

    /** presumed_gone (STK-2) and recalled (RX-5) are false until their sources exist. */
    private function batches(int $branchId, ?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'and');

        return array_map(fn (object $b) => [
            'batch_id' => (int) $b->id,
            'product_id' => (int) $b->product_id,
            'number' => (string) $b->number,
            'expiry' => (string) $b->expiry,
            'printed_mrp_paisa' => (int) $b->printed_mrp_paisa,
            'presumed_gone' => false,
            'recalled' => false,
        ], DB::select(
            "select id, product_id, number, to_char(expiry, 'YYYY-MM-DD') as expiry, printed_mrp_paisa
             from batches where branch_id = ? {$where} order by id",
            [$branchId, ...$bindings],
        ));
    }

    private function stock(int $branchId, ?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'and');

        return array_map(fn (object $s) => [
            'product_id' => (int) $s->product_id,
            'stock_state' => (string) $s->stock_state,
            'quantity_base_units' => (int) $s->quantity_base_units,
        ], DB::select(
            "select product_id, stock_state, quantity_base_units
             from stock_balances where branch_id = ? {$where} order by product_id, stock_state",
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
     * name is the email until users have a display name. Re-sent when the user row changed at or above the cursor
     * (users.change_xid, Q-079).
     */
    private function cashiers(int $branchId, ?string $cursor): array
    {
        [$where, $bindings] = $this->since($cursor, 'and');

        return array_map(fn (object $u) => [
            'user_id' => (int) $u->id,
            'name' => (string) $u->email,
            'role' => (string) $u->role,
            'pin_hash' => (string) $u->pin_hash,
        ], DB::select(
            "select id, email, role, pin_hash from users where branch_id = ? and pin_hash is not null {$where} order by id",
            [$branchId, ...$bindings],
        ));
    }

    /**
     * One mark per (device, install epoch) registered in the branch: the highest device sequence
     * posted, 0 if none (TXN-1, STK-10). Each device's documents post in sequence order.
     */
    private function postedThrough(int $branchId): array
    {
        return array_map(fn (object $m) => [
            'device_id' => (int) $m->device_id,
            'install_epoch' => (int) $m->install_epoch,
            'device_sequence' => (int) $m->device_sequence,
        ], DB::select(
            "select e.device_id, e.install_epoch,
                    coalesce((select max(i.device_sequence)
                              from inbox i
                              join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
                              where i.tenant_id = e.tenant_id and i.device_id = e.device_id
                                and i.install_epoch = e.install_epoch
                                and p.status in ('posted', 'posted_flagged')), 0) as device_sequence
             from device_epochs e
             where e.branch_id = ?
             order by e.device_id, e.install_epoch",
            [$branchId],
        ));
    }

    /** @return array{0: string, 1: list<string>} the change_xid condition and its binding */
    private function since(?string $cursor, string $keyword): array
    {
        return $cursor === null ? ['', []] : ["{$keyword} change_xid >= ?::xid8", [$cursor]];
    }
}
