<?php

namespace App\Modules\Catalog;

use App\Modules\Tenancy\StoreProvisioning;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Netrex's catalog linking work (CAT-3; Q-211, Q-213, Q-215, Q-216; core-tables.md section 19h).
 * Runs as the owner role: concepts, products and the linking queue are not writable by the
 * application role. Every method is called by an operator command (Q-193) or the Netrex panel
 * (NetrexDesk, Q-253) as a staff member, whose ID is recorded on the queue row it closes. Concepts made here are typed by Netrex staff
 * from the pack label; the contracted pharmacist classifies them through Classification (CAT-2).
 */
final class Linking
{
    public function __construct(private readonly DatabaseManager $db, private readonly TenantTransaction $transaction) {}

    /** @throws InvalidArgumentException an exact duplicate (case ignored) */
    public function createConcept(string $ingredients, string $strength, string $form): int
    {
        [$ingredients, $strength, $form] = array_map('trim', [$ingredients, $strength, $form]);
        if ($ingredients === '' || $strength === '' || $form === '') {
            throw new InvalidArgumentException('Ingredients, strength and form are all needed.');
        }

        $db = $this->owner();

        return $db->transaction(function () use ($db, $ingredients, $strength, $form): int {
            $db->statement('lock table concepts in share row exclusive mode');
            $same = $db->selectOne(
                'select id from concepts where lower(ingredients) = lower(?) and lower(strength) = lower(?) and lower(form) = lower(?)',
                [$ingredients, $strength, $form],
            );
            if ($same !== null) {
                throw new InvalidArgumentException("Concept {$same->id} already has these ingredients, strength and form.");
            }

            return (int) $db->selectOne(
                'insert into concepts (ingredients, strength, form) values (?, ?, ?) returning id',
                [$ingredients, $strength, $form],
            )->id;
        });
    }

    /**
     * Sets the product's concept and closes its open queue row. Relinking is allowed and logged
     * with the concept before and after.
     *
     * @throws InvalidArgumentException an unknown product or concept, or the suspense product
     */
    public function link(int $productId, int $conceptId, int $staffUserId): void
    {
        $db = $this->owner();

        $before = $db->transaction(function () use ($db, $productId, $conceptId, $staffUserId) {
            $product = $db->selectOne('select concept_id, is_suspense from products where id = ? for update', [$productId]);
            if ($product === null) {
                throw new InvalidArgumentException("No product {$productId}.");
            }
            if ($product->is_suspense) {
                throw new InvalidArgumentException('The suspense product is never linked.');
            }
            if ($db->selectOne('select 1 as x from concepts where id = ?', [$conceptId]) === null) {
                throw new InvalidArgumentException("No concept {$conceptId}.");
            }

            $db->update('update products set concept_id = ? where id = ?', [$conceptId, $productId]);
            $db->update(
                "update catalog_link_queue set linked_at = now(), linked_by_staff_user_id = ?
                 where kind = 'product' and product_id = ? and linked_at is null",
                [$staffUserId, $productId],
            );

            return $product->concept_id === null ? null : (int) $product->concept_id;
        });

        Log::info('Operator command catalog:link', [
            'product_id' => $productId,
            'before_concept_id' => $before,
            'after_concept_id' => $conceptId,
            'staff_user_id' => $staffUserId,
        ]);
    }

    /**
     * Records the catalog product a provisional item is and closes its row. Posted sales and
     * suspense stock are never changed (Q-215).
     *
     * @throws InvalidArgumentException an unknown, closed or product row, or an unknown product
     */
    public function linkProvisional(int $rowId, int $productId, int $staffUserId): void
    {
        $db = $this->owner();

        $db->transaction(function () use ($db, $rowId, $productId, $staffUserId): void {
            $row = $db->selectOne('select kind, linked_at from catalog_link_queue where id = ? for update', [$rowId]);
            if ($row === null) {
                throw new InvalidArgumentException("No queue row {$rowId}.");
            }
            if ($row->kind !== 'provisional') {
                throw new InvalidArgumentException("Row {$rowId} is a product: link it with catalog:link.");
            }
            if ($row->linked_at !== null) {
                throw new InvalidArgumentException("Row {$rowId} is already linked.");
            }
            if ($db->selectOne('select 1 as x from products where id = ? and not is_suspense', [$productId]) === null) {
                throw new InvalidArgumentException("No catalog product {$productId}.");
            }

            $db->update(
                'update catalog_link_queue set product_id = ?, linked_at = now(), linked_by_staff_user_id = ? where id = ?',
                [$productId, $staffUserId, $rowId],
            );
        });

        Log::info('Operator command catalog:link-provisional', ['row_id' => $rowId, 'product_id' => $productId, 'staff_user_id' => $staffUserId]);
    }

    /**
     * The open rows, oldest first, with times in Asia/Karachi.
     *
     * @return list<object{id: int, kind: string, source: string, product_id: ?int, item: string, store: ?string, requested_at: string, due_at: string}>
     */
    public function queue(): array
    {
        return $this->owner()->select(
            "select q.id, q.kind, q.source, q.product_id,
                    coalesce(p.brand_name || ' (' || p.manufacturer || ')', concat_ws(' ', q.scan_code, q.name)) as item,
                    t.slug as store,
                    to_char(q.requested_at at time zone 'Asia/Karachi', 'YYYY-MM-DD HH24:MI') as requested_at,
                    to_char(q.due_at at time zone 'Asia/Karachi', 'YYYY-MM-DD HH24:MI') as due_at
             from catalog_link_queue q
             left join products p on p.id = q.product_id
             left join tenants t on t.id = q.requested_tenant_id
             where q.linked_at is null
             order by q.requested_at, q.id",
        );
    }

    /**
     * Concepts whose ingredients, strength or form contain every word, for the panel's search.
     *
     * @return array<int, string> id => "ingredients strength form"
     */
    public function searchConcepts(string $text, int $limit = 50): array
    {
        return $this->search("select id, concat_ws(' ', ingredients, strength, form) as label from concepts", "concat_ws(' ', ingredients, strength, form)", $text, $limit);
    }

    /**
     * Catalog products by brand or manufacturer, never the suspense product.
     *
     * @return array<int, string> id => "brand (manufacturer)"
     */
    public function searchProducts(string $text, int $limit = 50): array
    {
        return $this->search("select id, brand_name || ' (' || manufacturer || ')' as label from products where not is_suspense", "brand_name || ' ' || manufacturer", $text, $limit);
    }

    /** @return array<int, string> */
    private function search(string $select, string $column, string $text, int $limit): array
    {
        $words = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $where = str_contains($select, ' where ') ? ' and ' : ' where ';
        $conditions = implode(' and ', ['true', ...array_fill(0, count($words), "{$column} ilike ? escape '\\'")]);
        $bindings = array_map(fn (string $w) => '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $w).'%', $words);

        $found = [];
        foreach ($this->owner()->select("{$select}{$where}{$conditions} order by lower({$column}), id limit ?", [...$bindings, $limit]) as $row) {
            $found[(int) $row->id] = "{$row->label} [{$row->id}]";
        }

        return $found;
    }

    /** The store's ID by slug, for the commands that name a store. */
    public function tenantId(string $slug): ?int
    {
        $row = $this->owner()->selectOne('select id from tenants where slug = ?', [$slug]);

        return $row === null ? null : (int) $row->id;
    }

    /**
     * The store's products activated in any branch with no concept: they must all be linked before
     * the store's first sale (Q-216).
     *
     * @return list<object{product_id: int, brand_name: string, manufacturer: string, branches: string}>
     */
    public function unlinked(int $tenantId): array
    {
        return $this->transaction->run(new TenantContext(tenantId: $tenantId, role: ''), fn () => DB::select(
            "select p.id as product_id, p.brand_name, p.manufacturer, string_agg(b.code, ', ' order by b.code) as branches
             from tenant_products tp
             join products p on p.id = tp.product_id
             join branches b on b.tenant_id = tp.tenant_id and b.id = tp.branch_id
             where tp.activated_at is not null and p.concept_id is null and not p.is_suspense
             group by p.id, p.brand_name, p.manufacturer
             order by p.brand_name, p.id",
        ));
    }

    private function owner(): Connection
    {
        return $this->db->connection(StoreProvisioning::CONNECTION);
    }
}
