<?php

namespace Tests\Support;

use Illuminate\Support\Str;

/**
 * Slice 18 (CAT-3; Q-211 to Q-215; core-tables.md section 19h `catalog_link_queue`; flags.md).
 *
 * Operator commands, each with `--staff` (Q-193): `concepts:create {ingredients} {strength} {form}`
 * prints "Concept <id>"; `catalog:link {product} {concept}`; `catalog:link-provisional {row}
 * {product}`; `catalog:queue` lists open rows oldest first; `catalog:unlinked --tenant=<slug>` lists
 * the store's activated products with no concept.
 */
trait CatalogFixtures
{
    protected function makeConcept(string $ingredients = 'paracetamol', string $strength = '500mg', string $form = 'tablet'): int
    {
        return (int) $this->fixture()->selectOne(
            'insert into concepts (ingredients, strength, form) values (?, ?, ?) returning id',
            [$ingredients, $strength, $form],
        )->id;
    }

    /** @return array{0: int, 1: string} */
    protected function operator(string $command, array $arguments = [], bool $staff = true): array
    {
        if ($staff) {
            $arguments['--staff'] = $this->operatorStaff();
        }

        return $this->runCommand($command, $arguments);
    }

    protected function staffUserId(): int
    {
        return (int) $this->fixture()->selectOne('select id from staff_users where email = ?', [$this->operatorStaff()])->id;
    }

    /** @return list<object> every queue row, by id */
    protected function queueRows(): array
    {
        return $this->fixture()->select('select * from catalog_link_queue order by id');
    }

    protected function conceptOf(int $productId): ?int
    {
        $id = $this->fixture()->selectOne('select concept_id from products where id = ?', [$productId])->concept_id;

        return $id === null ? null : (int) $id;
    }

    /** A provisional sale line (sale.schema.json provisional_item): pack_units 1 at the MRP entered. */
    protected function provisionalLine(?string $scanCode, ?string $name, int $quantity = 1, int $mrpPaisa = 25000): array
    {
        $item = ['kind' => 'provisional', 'client_uuid' => (string) Str::uuid7()];
        if ($scanCode !== null) {
            $item['scan_code'] = $scanCode;
        }
        if ($name !== null) {
            $item['name'] = $name;
        }

        return $this->saleLine(0, 0, $quantity, [
            'item' => $item,
            'pack_units' => 1,
            'pack_mrp_paisa' => $mrpPaisa,
            'pack_price_paisa' => $mrpPaisa,
            'line_amount_paisa' => $quantity * $mrpPaisa,
        ]);
    }

    /** @return list<object> line_id, code and decoded details of the document's flags, by id */
    protected function flagRowsOf(string $docId): array
    {
        return array_map(function ($r) {
            $r->details = $r->details === null ? null : json_decode($r->details, true);

            return $r;
        }, $this->fixture()->select(
            'select f.line_id, f.code, f.details from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? order by f.id',
            [$docId],
        ));
    }
}
