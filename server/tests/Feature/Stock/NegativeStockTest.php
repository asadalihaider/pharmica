<?php

namespace Tests\Feature\Stock;

use App\Filament\Pages\StoreSettings;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\SellThrough;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 21: negative stock (STK-5, STK-4; Q-194, Q-198; flags.md NEGATIVE_STOCK, STOCK_OVERRIDE,
 * SELL_THROUGH; sale.v2.schema.json; sync-api.yaml StockItem.counted, StateResponse.sell_through,
 * ApprovalRequest stock_override; core-tables.md tenants.sell_through, approvals, override_stock).
 *
 * A sale line of a counted product that leaves the branch's saleable stock below zero still posts
 * and carries one line flag: STOCK_OVERRIDE when it names a valid stock_override approval (sale
 * schema version 2), SELL_THROUGH when it was captured online while the store's sell-through is on,
 * otherwise NEGATIVE_STOCK. An uncounted product is never flagged (STK-7). Only saleable stock
 * covers a sale (STK-4).
 */
class NegativeStockTest extends TestCase
{
    use AuditFixtures, CostingFixtures, CountFixtures, DeviceFixtures, HardeningFixtures, ProfileFixtures, ReturnFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private array $product;

    private int $owner;

    private int $manager;

    private int $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->owner = $this->userWithPin($this->acme, 'owner@acme.example', '9999', 'owner');
        $this->manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');
        $this->cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');
        $this->product = $this->makeProduct();
        $this->activateProduct($this->acme, $this->product);
    }

    /** Counts the product at $units saleable base units, so it is counted (STK-7). */
    private function countAt(int $units): void
    {
        $this->postCount($this->acme, $this->owner, 'stock_count', [[$this->product, $units]]);
    }

    /** Every sale here happens after the count, so none adjusts it (STK-10). */
    private function later(array $device, int $sequence, array $lines, array $envelope = [], array $body = []): array
    {
        return $this->sale($device, $sequence, $lines, array_replace($this->anHourFromNow(), $envelope), $body);
    }

    private function line(int $units, array $overrides = []): array
    {
        return $this->saleLine($this->product['product_id'], $this->product['pack_id'], $units, $overrides);
    }

    /** @return list<string> the codes of the document's line flags among the three stock flags */
    private function stockFlags(string $docId): array
    {
        return array_values(array_map(fn ($f) => $f[1], array_filter(
            $this->lineFlagsOf($docId),
            fn ($f) => in_array($f[1], ['NEGATIVE_STOCK', 'STOCK_OVERRIDE', 'SELL_THROUGH'], true),
        )));
    }

    public function test_STK_5_offline_sale_beyond_stock_posts_flagged_negative_stock(): void
    {
        $this->countAt(5);

        $within = $this->later($this->device, 1, [$this->line(5)], ['captured_offline' => true]);
        $this->sendSale($this->device, $within)->assertOk();
        $this->assertSame('posted', $this->postingOf($within['doc_id'])->status);
        $this->assertSame([], $this->stockFlags($within['doc_id']), 'down to exactly zero is not negative');

        $beyond = $this->later($this->device, 2, [$this->line(3)], ['captured_offline' => true]);
        $this->sendSale($this->device, $beyond)->assertOk();
        $this->assertSame('posted_flagged', $this->postingOf($beyond['doc_id'])->status, 'an offline sale always posts (flags.md)');
        $this->assertSame(-3, $this->balance($this->acme, $this->product['product_id']));
        $this->assertSame([[$beyond['body']['lines'][0]['line_id'], 'NEGATIVE_STOCK']], array_values(array_filter(
            $this->lineFlagsOf($beyond['doc_id']),
            fn ($f) => $f[1] === 'NEGATIVE_STOCK',
        )), 'flagged on its line');
    }

    public function test_STK_5_racing_online_sales_flag_negative_stock(): void
    {
        $this->countAt(5);
        $second = $this->makeDevice($this->acme, 'W2');

        // Both counters saw 5 on hand and sold online; the one that posts second goes below zero.
        $first = $this->later($this->device, 1, [$this->line(3)]);
        $other = $this->later($second, 1, [$this->line(3)]);
        $this->sendSale($this->device, $first)->assertOk();
        $this->sendSale($second, $other)->assertOk();

        $this->assertSame([], $this->stockFlags($first['doc_id']));
        $this->assertSame(['NEGATIVE_STOCK'], $this->stockFlags($other['doc_id']));
        $this->assertSame(-1, $this->balance($this->acme, $this->product['product_id']));
    }

    public function test_STK_5_uncounted_product_never_flagged(): void
    {
        // Activated, never counted: its quantity is unknown, not negative (STK-7, Q-097).
        $offline = $this->later($this->device, 1, [$this->line(30)], ['captured_offline' => true]);
        $online = $this->later($this->device, 2, [$this->line(30)]);
        $this->sendSale($this->device, $offline)->assertOk();
        $this->sendSale($this->device, $online)->assertOk();

        $this->assertSame([], $this->stockFlags($offline['doc_id']));
        $this->assertSame([], $this->stockFlags($online['doc_id']));
    }

    public function test_STK_4_only_saleable_stock_covers_a_sale(): void
    {
        $this->countAt(5);
        $sale = $this->later($this->device, 1, [$this->line(2)]);
        $this->sendSale($this->device, $sale)->assertOk();
        $return = $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)]);
        $this->sendSale($this->device, $return)->assertOk();
        $this->assertSame([3, 2], [$this->balance($this->acme, $this->product['product_id']), $this->balance($this->acme, $this->product['product_id'], 'quarantine')]);

        // Five units are in the shop, but two are in quarantine: selling four goes below zero.
        $beyond = $this->later($this->device, 3, [$this->line(4)]);
        $this->sendSale($this->device, $beyond)->assertOk();
        $this->assertSame(['NEGATIVE_STOCK'], $this->stockFlags($beyond['doc_id']));
        $this->assertSame(2, $this->balance($this->acme, $this->product['product_id'], 'quarantine'), 'quarantine is untouched');
    }

    public function test_STK_5_override_approval_flags_stock_override(): void
    {
        $this->countAt(2);
        $approval = $this->approvalId($this->device, 'stock_override', $this->manager, '4321', $this->cashier);
        $row = $this->approvalRow($approval);
        $this->assertSame(['stock_override', $this->manager, $this->cashier], [$row->action, (int) $row->approver_user_id, (int) $row->started_by_user_id]);

        // Schema version 2: approval_ref is the approval's UUID; one approval covers two lines.
        $sale = $this->later($this->device, 1, [$this->line(2, ['approval_ref' => $approval]), $this->line(3, ['approval_ref' => $approval])], ['schema_version' => 2]);
        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame(['STOCK_OVERRIDE'], $this->stockFlags($sale['doc_id']), 'the line still within stock carries no flag');
        $this->assertSame((int) $this->documentOf($sale['doc_id'])->id, (int) $this->approvalRow($approval)->used_by_document_id);
        $this->assertSame(-3, $this->balance($this->acme, $this->product['product_id']));

        // The same approval on another bill does not count.
        $again = $this->later($this->device, 2, [$this->line(1, ['approval_ref' => $approval])], ['schema_version' => 2]);
        $this->sendSale($this->device, $again)->assertOk();
        $this->assertSame(['NEGATIVE_STOCK'], $this->stockFlags($again['doc_id']));

        // An approval for another action, or an unknown one, does not count either.
        $void = $this->approvalId($this->device, 'void_bill', $this->manager, '4321', $this->cashier);
        foreach ([$void, '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'] as $i => $ref) {
            $other = $this->later($this->device, 3 + $i, [$this->line(1, ['approval_ref' => $ref])], ['schema_version' => 2]);
            $this->sendSale($this->device, $other)->assertOk();
            $this->assertSame('posted_flagged', $this->postingOf($other['doc_id'])->status);
            $this->assertSame(['NEGATIVE_STOCK'], $this->stockFlags($other['doc_id']), "approval_ref {$ref}");
        }

        // Schema version 1 keeps decoding; its integer approval_ref is never an override (Q-198).
        $v1 = $this->later($this->device, 5, [$this->line(1, ['approval_ref' => 7])]);
        $this->sendSale($this->device, $v1)->assertOk();
        $this->assertSame('posted_flagged', $this->postingOf($v1['doc_id'])->status);
        $this->assertSame(['NEGATIVE_STOCK'], $this->stockFlags($v1['doc_id']));
    }

    public function test_STK_5_override_approval_needs_permission(): void
    {
        $qp = $this->userWithPin($this->acme, 'qp@acme.example', '2222', 'qp');

        foreach ([$this->owner => '9999', $this->manager => '4321'] as $approver => $pin) {
            $this->approve($this->device, 'stock_override', $approver, $pin, $this->cashier)->assertCreated();
        }
        foreach ([$qp => '2222', $this->cashier => '1111'] as $approver => $pin) {
            $refused = $this->approve($this->device, 'stock_override', $approver, $pin, $this->cashier);
            $this->assertError($refused, 403);
            $this->assertSame('not_permitted', $refused->json('error'), "user {$approver}");
        }

        // The owner takes the permission from managers (PRM-1), then gives it to cashiers.
        $this->setPermission($this->acme, $this->owner, 'manager', 'override_stock', false);
        $this->setPermission($this->acme, $this->owner, 'cashier', 'override_stock', true);
        $this->assertSame('not_permitted', $this->approve($this->device, 'stock_override', $this->manager, '4321', $this->cashier)->json('error'));
        $this->approve($this->device, 'stock_override', $this->cashier, '1111', $this->cashier)->assertCreated();
    }

    public function test_STK_5_sell_through_flags_sell_through(): void
    {
        $this->countAt(1);
        $this->fixture()->update('update tenants set sell_through = true where id = ?', [$this->acme['tenant_id']]);

        $online = $this->later($this->device, 1, [$this->line(3)]);
        $this->sendSale($this->device, $online)->assertOk();
        $this->assertSame(['SELL_THROUGH'], $this->stockFlags($online['doc_id']));

        // Offline the counter does not know the setting applied: it is a plain NEGATIVE_STOCK.
        $offline = $this->later($this->device, 2, [$this->line(3)], ['captured_offline' => true]);
        $this->sendSale($this->device, $offline)->assertOk();
        $this->assertSame(['NEGATIVE_STOCK'], $this->stockFlags($offline['doc_id']));

        // A valid override wins over sell-through.
        $approval = $this->approvalId($this->device, 'stock_override', $this->manager, '4321', $this->cashier);
        $overridden = $this->later($this->device, 3, [$this->line(1, ['approval_ref' => $approval])], ['schema_version' => 2]);
        $this->sendSale($this->device, $overridden)->assertOk();
        $this->assertSame(['STOCK_OVERRIDE'], $this->stockFlags($overridden['doc_id']));
    }

    public function test_STK_5_only_owner_switches_sell_through_and_it_is_audited(): void
    {
        $this->assertFalse((bool) $this->fixture()->selectOne('select sell_through from tenants where id = ?', [$this->acme['tenant_id']])->sell_through, 'off by default');

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['sell_through' => true])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertTrue((bool) $this->fixture()->selectOne('select sell_through from tenants where id = ?', [$this->acme['tenant_id']])->sell_through);

        $events = $this->auditEvents($this->acme, 'setting.sell_through');
        $this->assertCount(1, $events);
        $this->assertSame([$this->owner, 'done'], [(int) $events[0]->actor_user_id, $events[0]->outcome]);

        $this->expectException(AuthorizationException::class);
        $this->asUser($this->acme, $this->manager, fn (User $user) => app(SellThrough::class)->set(false, $user));
    }

    public function test_STK_5_state_sends_counted_and_sell_through(): void
    {
        $uncounted = $this->makeProduct('Brufen 400mg');
        $this->activateProduct($this->acme, $uncounted);
        $this->countAt(5);
        $sale = $this->later($this->device, 1, [$this->saleLine($uncounted['product_id'], $uncounted['pack_id'], 4)]);
        $this->sendSale($this->device, $sale)->assertOk();

        $state = $this->state($this->device)->assertOk();
        $this->assertFalse($state->json('sell_through'));
        $items = collect($state->json('changes.stock_snapshot'))->keyBy('product_id');
        $this->assertSame([5, true], [$items[$this->product['product_id']]['quantity_base_units'], $items[$this->product['product_id']]['counted']]);
        $this->assertSame([-4, false], [$items[$uncounted['product_id']]['quantity_base_units'], $items[$uncounted['product_id']]['counted']]);

        $this->fixture()->update('update tenants set sell_through = true where id = ?', [$this->acme['tenant_id']]);
        $next = $this->state($this->device, (string) $state->json('cursor'))->assertOk();
        $this->assertTrue($next->json('sell_through'), 'sent on every response, incremental too');
    }
}
