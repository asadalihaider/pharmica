<?php

namespace Tests\Feature\Setup;

use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Slice 10: promo codes (PRM-2; Q-129, Q-150; core-tables.md section 19 `promo_codes`;
 * sync-api.yaml StateChanges.promo_codes and PromoCodeItem; sale.schema.json `promo_code`).
 *
 * Table: tenancy columns, `id`, `code` (`^[A-Z0-9]{1,20}$`, unique per tenant), `percent_off`
 * (1 to 100), `cap_paisa` (> 0), `valid_from` and `valid_to` (dates, `valid_to >= valid_from`),
 * `active` (default true), `created_at`, `updated_at`, `change_xid`; row-level security by tenant.
 * The application role has SELECT, INSERT and column UPDATE (percent_off, cap_paisa, valid_from,
 * valid_to, active, updated_at) and no DELETE: `code` never changes and a code is never deleted;
 * it is retired by setting `active` false.
 *
 * Back-office surface chosen for these tests (Filament, like the other resources):
 * `App\Filament\Resources\PromoCodes\PromoCodeResource` at /admin/promo-codes, owner and manager
 * only (cashiers and QPs refused by the pages themselves), with
 * - list page `Pages\ListPromoCodes` showing the tenant's codes;
 * - create page `Pages\CreatePromoCode` (/admin/promo-codes/create), form fields `code`,
 *   `percent_off` (whole percent), `cap_rupees` (the cap in whole rupees, stored as paisa),
 *   `valid_from`, `valid_to` (Y-m-d), `active`, saved by `create`;
 * - edit page `Pages\EditPromoCode` (/admin/promo-codes/{id}/edit), the same fields except that
 *   `code` cannot be changed, saved by `save`; no delete action anywhere.
 *
 * A sale's `promo_code` is the code text as applied on the counter; the server posts the sale as
 * sent, with no flag, whatever the code's state at posting (Q-150).
 */
class PromoCodesTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private int $manager;

    private int $cashier;

    private int $qp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->cashier = $this->makeUser($this->acme, 'cashier');
        $this->qp = $this->makeUser($this->acme, 'qp');
    }

    /** A promo code row written by the fixture connection; returns promo_codes.id. */
    private function promo(array $tenant, string $code, int $percent = 10, int $capPaisa = 10_000, string $from = '2026-12-01', string $to = '2026-12-31', bool $active = true): int
    {
        return $this->fixture()->selectOne(
            'insert into promo_codes (tenant_id, legal_entity_id, branch_id, code, percent_off, cap_paisa, valid_from, valid_to, active, created_at, updated_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, now(), now()) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $code, $percent, $capPaisa, $from, $to, $active],
        )->id;
    }

    private function promoRow(int $id): ?object
    {
        return $this->fixture()->selectOne('select * from promo_codes where id = ?', [$id]);
    }

    /** Runs SQL as the application role in the tenant; returns the error SQLSTATE, or null when it ran. */
    private function appRoleError(array $tenant, int $userId, string $sql, array $bindings = []): ?string
    {
        try {
            $this->asUser($tenant, $userId, fn () => DB::statement($sql, $bindings));

            return null;
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    }

    private function createOnScreen(int $userId, array $data): mixed
    {
        return $this->onPanel($this->acme, $userId, fn () => Livewire::test(CreatePromoCode::class)
            ->fillForm($data)
            ->call('create'));
    }

    private function editOnScreen(int $userId, int $id, array $data): mixed
    {
        return $this->onPanel($this->acme, $userId, fn () => Livewire::test(EditPromoCode::class, ['record' => $id])
            ->fillForm($data)
            ->call('save'));
    }

    private static function pilot(array $overrides = []): array
    {
        return array_replace([
            'code' => 'PILOT10',
            'percent_off' => 10,
            'cap_rupees' => 100,
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'active' => true,
        ], $overrides);
    }

    /** @return array<string, array<string, mixed>> the state's PromoCodeItems by code; each has exactly the contract keys */
    private function promoItems(TestResponse $response): array
    {
        $this->assertArrayHasKey('promo_codes', $response->json('changes'), 'StateChanges carries promo_codes');
        $items = [];
        foreach ($response->json('changes.promo_codes') as $item) {
            $keys = array_keys($item);
            sort($keys);
            $this->assertSame(['active', 'cap_paisa', 'code', 'id', 'percent_off', 'valid_from', 'valid_to'], $keys);
            $items[$item['code']] = $item;
        }
        ksort($items);

        return $items;
    }

    private static function sortedKeys(array $item): array
    {
        ksort($item);

        return $item;
    }

    public function test_PRM_2_promo_code_table_owner_and_manager_only(): void
    {
        $bravo = $this->makeTenant('bravo');
        $bravoOwner = $this->makeUser($bravo, 'owner');
        $acmeCode = $this->promo($this->acme, 'ACME10');
        $this->promo($bravo, 'BRAVO10');

        // The screens: owner and manager in, cashier and QP refused by the pages themselves.
        foreach (['/admin/promo-codes', '/admin/promo-codes/create', "/admin/promo-codes/{$acmeCode}/edit"] as $path) {
            foreach ([[$this->owner, 200], [$this->manager, 200], [$this->cashier, 403], [$this->qp, 403]] as [$userId, $status]) {
                $this->assertSame($status, $this->statusFor($this->acme, $userId, $path), "{$path} for user {$userId}");
            }
        }
        foreach ([$this->cashier, $this->qp] as $userId) {
            $this->onPanel($this->acme, $userId, fn () => Livewire::test(ListPromoCodes::class)->assertForbidden());
            $this->onPanel($this->acme, $userId, fn () => Livewire::test(CreatePromoCode::class)->assertForbidden());
            try {
                $this->createOnScreen($userId, self::pilot(['code' => 'CASHIER5']));
            } catch (Throwable) {
                // Refused in any way is fine; nothing may be written.
            }
        }
        $this->assertFalse($this->fixture()->table('promo_codes')->where('code', 'CASHIER5')->exists());

        // Row-level security: each store sees and writes only its own codes.
        $this->assertStringContainsString('ACME10', $this->pageText($this->acme, $this->owner, '/admin/promo-codes'));
        $this->assertStringNotContainsString('BRAVO10', $this->pageText($this->acme, $this->owner, '/admin/promo-codes'));
        $this->assertStringContainsString('BRAVO10', $this->pageText($bravo, $bravoOwner, '/admin/promo-codes'));
        $seen = $this->asUser($this->acme, $this->owner, fn () => DB::table('promo_codes')->pluck('code')->all());
        $this->assertSame(['ACME10'], $seen);
        $this->assertNotNull($this->appRoleError(
            $this->acme,
            $this->owner,
            "insert into promo_codes (tenant_id, legal_entity_id, branch_id, code, percent_off, cap_paisa, valid_from, valid_to, active, created_at, updated_at)
             values (?, ?, ?, 'SNEAKY', 10, 100, '2026-12-01', '2026-12-31', true, now(), now())",
            [$bravo['tenant_id'], $bravo['legal_entity_id'], $bravo['branch_id']],
        ), 'a row for another tenant is refused');
        $this->assertFalse($this->fixture()->table('promo_codes')->where('code', 'SNEAKY')->exists());

        // A code is unique within a store, not across stores.
        $this->createOnScreen($this->owner, self::pilot(['code' => 'BRAVO10']))->assertHasNoFormErrors();
        $this->createOnScreen($this->manager, self::pilot(['code' => 'ACME10']))->assertHasFormErrors(['code']);
        $this->assertSame(1, $this->fixture()->table('promo_codes')->where('tenant_id', $this->acme['tenant_id'])->where('code', 'ACME10')->count());
    }

    public function test_PRM_2_promo_code_text_never_changes_and_is_never_deleted(): void
    {
        $id = $this->promo($this->acme, 'PILOT10');

        // The application role may not change the code or delete a row (SQLSTATE 42501).
        $this->assertSame('42501', $this->appRoleError($this->acme, $this->owner, "update promo_codes set code = 'OTHER10' where id = ?", [$id]));
        $this->assertSame('42501', $this->appRoleError($this->acme, $this->owner, 'delete from promo_codes where id = ?', [$id]));
        // It may retire it.
        $this->assertNull($this->appRoleError($this->acme, $this->owner, 'update promo_codes set active = false, updated_at = now() where id = ?', [$id]));
        $this->assertFalse($this->promoRow($id)->active);

        // The edit screen keeps the code whatever is typed, and changes the rest.
        $this->editOnScreen($this->manager, $id, [
            'code' => 'OTHER10', 'percent_off' => 15, 'cap_rupees' => 150, 'valid_from' => '2026-12-05', 'valid_to' => '2027-01-31', 'active' => true,
        ])->assertHasNoFormErrors();
        $row = $this->promoRow($id);
        $this->assertSame(['PILOT10', 15, 15_000, '2026-12-05', '2027-01-31', true], [$row->code, $row->percent_off, $row->cap_paisa, $row->valid_from, $row->valid_to, $row->active]);

        // No delete action on the list or the edit page.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ListPromoCodes::class)
            ->assertTableActionDoesNotExist('delete')
            ->assertTableBulkActionDoesNotExist('delete'));
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditPromoCode::class, ['record' => $id])
            ->assertActionDoesNotExist('delete'));
        $this->assertSame(1, $this->fixture()->table('promo_codes')->count());
    }

    public function test_PRM_2_promo_code_format_and_positive_cap_enforced(): void
    {
        $row = fn (string $code, int $percent, int $cap, string $from = '2026-12-01', string $to = '2026-12-31') => $this->appRoleError(
            $this->acme,
            $this->owner,
            'insert into promo_codes (tenant_id, legal_entity_id, branch_id, code, percent_off, cap_paisa, valid_from, valid_to, active, created_at, updated_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, true, now(), now())',
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $code, $percent, $cap, $from, $to],
        );

        // The table refuses a bad code, percent, cap or date range (check violation 23514).
        foreach ([
            'lower case' => ['pilot10', 10, 100],
            'a space' => ['PILOT 10', 10, 100],
            'a dash' => ['EID-10', 10, 100],
            'empty' => ['', 10, 100],
            '21 characters' => [str_repeat('A', 21), 10, 100],
            '0 percent' => ['ZERO', 0, 100],
            '101 percent' => ['MORE', 101, 100],
            'cap 0' => ['NOCAP', 10, 0],
            'negative cap' => ['NEGCAP', 10, -100],
            'ends before it starts' => ['BACKWARD', 10, 100, '2026-12-31', '2026-12-01'],
        ] as $why => $args) {
            $this->assertSame('23514', $row(...$args), $why);
        }
        $this->assertSame(0, $this->fixture()->table('promo_codes')->count());

        // The edges are accepted: 20 characters, 1 and 100 percent, a cap of 1 paisa, one day.
        $this->assertNull($row(str_repeat('Z', 20), 1, 1, '2026-12-14', '2026-12-14'));
        $this->assertNull($row('ALL100', 100, 1));

        // The screen refuses the same, with an error on the field, and writes nothing.
        foreach ([
            ['code', ['code' => 'pilot 10']],
            ['code', ['code' => str_repeat('B', 21)]],
            ['percent_off', ['percent_off' => 0]],
            ['percent_off', ['percent_off' => 101]],
            ['percent_off', ['percent_off' => '12.5']],
            ['cap_rupees', ['cap_rupees' => 0]],
            ['cap_rupees', ['cap_rupees' => -5]],
            ['cap_rupees', ['cap_rupees' => '']],
            ['cap_rupees', ['cap_rupees' => 100_001]], // Rs 100,000 is the most, against a slip of the keyboard
            ['valid_to', ['valid_from' => '2026-12-31', 'valid_to' => '2026-12-01']],
        ] as [$field, $bad]) {
            $this->createOnScreen($this->owner, self::pilot($bad))->assertHasFormErrors([$field]);
        }
        $this->assertFalse($this->fixture()->table('promo_codes')->where('code', 'PILOT10')->exists());
    }

    public function test_PRM_2_back_office_promo_screen_creates_and_edits_codes(): void
    {
        // The owner creates one; the cap is typed in rupees and stored in paisa.
        $this->createOnScreen($this->owner, self::pilot())->assertHasNoFormErrors();
        $pilot = $this->fixture()->selectOne("select * from promo_codes where code = 'PILOT10'");
        $this->assertNotNull($pilot);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], 10, 10_000, '2026-12-01', '2026-12-31', true],
            [$pilot->tenant_id, $pilot->legal_entity_id, $pilot->branch_id, $pilot->percent_off, $pilot->cap_paisa, $pilot->valid_from, $pilot->valid_to, $pilot->active],
        );

        // A manager creates one too, inactive from the start.
        $this->createOnScreen($this->manager, self::pilot(['code' => 'EID25', 'percent_off' => 25, 'cap_rupees' => 500, 'valid_from' => '2027-03-29', 'valid_to' => '2027-04-02', 'active' => false]))
            ->assertHasNoFormErrors();
        $eid = $this->fixture()->selectOne("select * from promo_codes where code = 'EID25'");
        $this->assertSame([25, 50_000, '2027-03-29', '2027-04-02', false], [$eid->percent_off, $eid->cap_paisa, $eid->valid_from, $eid->valid_to, $eid->active]);

        // Both show on the list, with what the owner needs to see.
        $text = $this->pageText($this->acme, $this->manager, '/admin/promo-codes');
        $this->assertStringContainsString('PILOT10', $text);
        $this->assertStringContainsString('EID25', $text);

        // The edit screen opens with the cap in rupees, and saves changes to every field but the code.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditPromoCode::class, ['record' => $pilot->id])
            ->assertFormSet(['code' => 'PILOT10', 'percent_off' => 10, 'cap_rupees' => 100, 'valid_from' => '2026-12-01', 'valid_to' => '2026-12-31', 'active' => true]));
        $this->editOnScreen($this->manager, $pilot->id, self::pilot(['percent_off' => 12, 'cap_rupees' => 250, 'valid_to' => '2027-01-15', 'active' => false]))
            ->assertHasNoFormErrors();
        $after = $this->promoRow($pilot->id);
        $this->assertSame([12, 25_000, '2026-12-01', '2027-01-15', false], [$after->percent_off, $after->cap_paisa, $after->valid_from, $after->valid_to, $after->active]);

        // And back on.
        $this->editOnScreen($this->owner, $pilot->id, self::pilot(['percent_off' => 12, 'cap_rupees' => 250, 'valid_to' => '2027-01-15', 'active' => true]))
            ->assertHasNoFormErrors();
        $this->assertTrue($this->promoRow($pilot->id)->active);
        $this->assertSame(2, $this->fixture()->table('promo_codes')->count());
    }

    public function test_PRM_2_sync_state_sends_promo_codes_active_or_not(): void
    {
        $bravo = $this->makeTenant('bravo');
        $pilot = $this->promo($this->acme, 'PILOT10', 10, 10_000, '2026-12-01', '2026-12-31', true);
        $old = $this->promo($this->acme, 'OLD5', 5, 2_500, '2026-01-01', '2026-01-31', false);
        $this->promo($bravo, 'BRAVO10');
        $device = $this->makeDevice($this->acme, 'W1');

        // A full pull sends every code of the store, active or not, and no other store's.
        $full = $this->state($device)->assertOk();
        $this->assertTrue($full->json('full'));
        $this->assertSame([
            'OLD5' => self::sortedKeys(['id' => $old, 'code' => 'OLD5', 'percent_off' => 5, 'cap_paisa' => 2_500, 'valid_from' => '2026-01-01', 'valid_to' => '2026-01-31', 'active' => false]),
            'PILOT10' => self::sortedKeys(['id' => $pilot, 'code' => 'PILOT10', 'percent_off' => 10, 'cap_paisa' => 10_000, 'valid_from' => '2026-12-01', 'valid_to' => '2026-12-31', 'active' => true]),
        ], array_map(fn (array $item) => self::sortedKeys($item), $this->promoItems($full)));
        foreach ($this->promoItems($full) as $item) {
            $this->assertIsInt($item['id']);
            $this->assertIsInt($item['percent_off']);
            $this->assertIsInt($item['cap_paisa']);
            $this->assertIsBool($item['active']);
        }

        // Nothing changed: an incremental pull sends none.
        $quiet = $this->state($device, $full->json('cursor'))->assertOk();
        $this->assertFalse($quiet->json('full'));
        $this->assertSame([], $this->promoItems($quiet));

        // Retired on the screen: re-sent with active false, never as a deletion.
        $this->editOnScreen($this->owner, $pilot, self::pilot(['active' => false]))->assertHasNoFormErrors();
        $retired = $this->state($device, $quiet->json('cursor'))->assertOk();
        $this->assertSame(['PILOT10'], array_keys($this->promoItems($retired)));
        $this->assertFalse($this->promoItems($retired)['PILOT10']['active']);
        $this->assertSame([], array_values(array_filter(
            $retired->json('changes.deletions') ?? [],
            fn ($d) => ($d['entity'] ?? null) === 'promo_code',
        )));

        // A new code arrives in the next pull.
        $this->createOnScreen($this->manager, self::pilot(['code' => 'NEW20', 'percent_off' => 20]))->assertHasNoFormErrors();
        $added = $this->state($device, $retired->json('cursor'))->assertOk();
        $this->assertSame(['NEW20'], array_keys($this->promoItems($added)));
        $this->assertSame([20, 10_000, true], [
            $this->promoItems($added)['NEW20']['percent_off'], $this->promoItems($added)['NEW20']['cap_paisa'], $this->promoItems($added)['NEW20']['active'],
        ]);

        // Bravo's devices get only Bravo's codes.
        $this->assertSame(['BRAVO10'], array_keys($this->promoItems($this->state($this->makeDevice($bravo, 'W1'))->assertOk())));
    }

    public function test_PRM_2_sale_with_promo_code_posts_as_sent(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);
        $this->promo($this->acme, 'PILOT10', 10, 10_000, '2026-12-01', '2026-12-31', true);
        $this->promo($this->acme, 'OFF5', 5, 1_000, '2026-12-01', '2026-12-31', false);
        $this->promo($this->acme, 'NOV10', 10, 1_000, '2026-11-01', '2026-11-30', true);

        // Rs 10.00 with 10% off as a promo: Rs 1.00 spread in the lines' discount_paisa (Q-127).
        $line = fn () => $this->saleLine($product['product_id'], $product['pack_id'], 10, ['discount_paisa' => 100]);
        $sequence = 0;
        foreach (['PILOT10' => 'active and in date', 'OFF5' => 'inactive', 'NOV10' => 'out of date on 2026-12-10', 'NOSUCH' => 'unknown'] as $code => $why) {
            $sale = $this->sale($device, ++$sequence, [$line()], body: ['promo_code' => $code]);
            $this->sendSale($device, $sale)->assertOk();

            $posting = $this->postingOf($sale['doc_id']);
            $this->assertSame('posted', $posting->status, "{$code} ({$why}) posts as sent: ".($posting->review_reason ?? ''));
            $this->assertSame([], $this->flagsOf($sale['doc_id']), "{$code} ({$why}): no flag");
            $raw = $this->fixture()->selectOne('select raw_bytes from inbox where doc_id = ?', [$sale['doc_id']])->raw_bytes;
            $raw = is_resource($raw) ? stream_get_contents($raw) : (string) $raw;
            $this->assertSame($this->bytesOf($sale), $raw, 'kept exactly as signed');
            $this->assertSame($code, json_decode($raw, true)['body']['promo_code']);
        }

        // A code that breaks the sale schema's pattern fails decoding, like any bad body.
        $bad = $this->sale($device, ++$sequence, [$line()], body: ['promo_code' => 'pilot10']);
        $this->sendSale($device, $bad)->assertOk();
        $posting = $this->postingOf($bad['doc_id']);
        $this->assertSame(['review', 'UNDECODABLE'], [$posting->status, $posting->review_reason]);
    }
}
