<?php

namespace Tests\Feature\Stock;

use App\Modules\Returns\Quarantine;
use App\Modules\Stock\Data\RecallData;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\Exceptions\RecallRefused;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\Recalls;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\CountFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ReportFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 25: recalls, server side (RX-5, SAF-1, STK-2; Q-222 to Q-227; core-tables.md section 19i;
 * sync-api.yaml StateResponse.recalls and BatchItem.recalled; flags.md RECALLED_BATCH_SOLD_OFFLINE
 * and BATCH_NOT_CONFIRMED).
 *
 * Service surface chosen for these tests, `App\Modules\Stock\Recalls`, permission `recalls`, for
 * the user's branch:
 * - `record(RecallData, User): int` the recalls.id. RecallData(productId, numbers, issuedBy,
 *   issuedOn, reason, reference = null). Audit event `recall.record`.
 * - `pull(int $recallBatchId, int $units, User): int` the documents.id of the `recall_pull`.
 * - `withdraw(int $recallId, string $reason, User): void`. Audit event `recall.withdraw`.
 * - `rows(User): list<object>` newest first: id, product_name, issued_by, issued_on, reference,
 *   reason, withdrawn_at, batches (list of objects: id, number, on_record, to_pull, units_found
 *   (null before the first pull)).
 * - `bills(int $recallBatchId, User): object` with `bills` (newest first: receipt_number, units,
 *   customer_name, customer_phone) and `unconfirmed_units` (null when no batch is on record).
 * `RecallRefused` reasons: `number_already_recalled`, `over_on_hand`, `withdrawn`, `recall_stands`
 * (releasing a quarantine lot). Bad input is an InvalidArgumentException.
 *
 * Brufen: a box of 10, bought at Rs 8.00 a box, counted.
 */
class RecallsTest extends TestCase
{
    use AuditFixtures, CostingFixtures, CountFixtures, DeviceFixtures, LedgerFixtures, ReportFixtures, ReturnFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $owner;

    private int $manager;

    private int $supplier;

    private array $brufen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->supplier = $this->makeSupplier($this->acme);
        $this->brufen = $this->makeProduct('Brufen 400mg', 10, 1000);
        $this->activate($this->acme, $this->brufen['product_id'], 800, 10);
        $this->counted($this->acme, $this->brufen['product_id'], 0, 0);
        $this->fixture()->update('update tenants set batches_at_receiving = true where id = ?', [$this->acme['tenant_id']]);
    }

    private function receiveBatch(int $boxes, string $number, string $expiryMonth = '2029-06', bool $checked = true, ?array $product = null): int
    {
        static $n = 0;
        $product ??= $this->brufen;
        $this->postPurchase($this->acme, $this->manager, $this->invoice(
            $this->supplier,
            [$this->invoiceLine($product, $boxes, 800, batches: [$this->batchRow($boxes, $number, $expiryMonth, 1000)])],
            'INV-'.++$n,
            warningsChecked: $checked,
        ));

        return (int) $this->fixture()->selectOne('select id from batches where number = ? and to_char(expiry, \'YYYY-MM\') = ?', [$number, $expiryMonth])->id;
    }

    private function recalls(\Closure $call, ?int $userId = null): mixed
    {
        return $this->asUser($this->acme, $userId ?? $this->manager, fn (User $user) => $call(app(Recalls::class), $user));
    }

    private function record(array $numbers, ?int $userId = null, ?array $product = null, string $issuedOn = '2026-12-01'): int
    {
        $data = new RecallData(($product ?? $this->brufen)['product_id'], $numbers, 'drap', $issuedOn, 'Failed dissolution test', 'DRAP/2026/118');

        return $this->recalls(fn (Recalls $r, User $u) => $r->record($data, $u), $userId);
    }

    private function recallBatch(int $recallId, string $number): int
    {
        return (int) $this->fixture()->selectOne('select id from recall_batches where recall_id = ? and number = ?', [$recallId, $number])->id;
    }

    private function pullUnits(int $recallBatchId, int $units): int
    {
        return $this->recalls(fn (Recalls $r, User $u) => $r->pull($recallBatchId, $units, $u));
    }

    private function withdraw(int $recallId): void
    {
        $this->recalls(fn (Recalls $r, User $u) => $r->withdraw($recallId, 'Entered for the wrong medicine', $u));
    }

    /** @return array<string, array{0: bool, 1: ?int}> number => [to_pull, units_found] */
    private function pullList(): array
    {
        $list = [];
        foreach ($this->recalls(fn (Recalls $r, User $u) => $r->rows($u)) as $recall) {
            foreach ($recall->batches as $b) {
                $list[$b->number] = [$b->to_pull, $b->units_found];
            }
        }

        return $list;
    }

    private function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (RecallRefused $e) {
            return $e->reason;
        } catch (InvalidArgumentException) {
            return 'invalid';
        }

        return 'accepted';
    }

    private function syncState(?string $cursor = null): TestResponse
    {
        $this->flushHeaders();
        $this->withHeaders(['X-Shell-Version' => '0.25.0', 'X-Shell-Capabilities' => 'shelf-mrp']);

        return $this->state($this->device, $cursor)->assertOk();
    }

    /** @return array<string, bool> number => recalled */
    private function recalledBatches(TestResponse $response): array
    {
        return collect($response->json('changes.batches'))->mapWithKeys(fn ($b) => [$b['number'] => $b['recalled']])->sortKeys()->all();
    }

    private function line(int $units, array $overrides = []): array
    {
        return $this->saleLine($this->brufen['product_id'], $this->brufen['pack_id'], $units, $overrides);
    }

    private function sellNow(int $sequence, array $line, array $envelope = [], array $body = []): array
    {
        $sale = $this->sale($this->device, $sequence, [$line], array_replace($this->anHourFromNow(), $envelope), $body);
        $this->sendSale($this->device, $sale)->assertOk()->assertJsonPath('results.0.status', 'acknowledged');
        $this->assertContains($this->postingOf($sale['doc_id'])?->status, ['posted', 'posted_flagged'], 'a sale always posts');

        return $sale;
    }

    /** @return list<string> the batch flags on the sale's lines */
    private function batchFlags(array $sale): array
    {
        return array_values(array_map(fn ($f) => $f[1], array_filter(
            $this->lineFlagsOf($sale['doc_id']),
            fn ($f) => in_array($f[1], ['BATCH_NOT_CONFIRMED', 'RECALLED_BATCH_SOLD_OFFLINE'], true),
        )));
    }

    private function lotOfDocument(int $documentId): ?object
    {
        return $this->fixture()->selectOne('select * from return_lines where document_id = ?', [$documentId]);
    }

    public function test_RX_5_record_recall_with_batches_audited(): void
    {
        $id = $this->record([' b-101 ', 'B-102']);

        $recall = $this->fixture()->selectOne('select *, issued_on::text as issued from recalls where id = ?', [$id]);
        $this->assertSame(
            [$this->brufen['product_id'], 'drap', '2026-12-01', 'DRAP/2026/118', 'Failed dissolution test', $this->manager, $this->acme['branch_id'], null],
            [(int) $recall->product_id, $recall->issued_by, $recall->issued, $recall->reference, $recall->reason, (int) $recall->recorded_by_user_id, (int) $recall->branch_id, $recall->withdrawn_at],
        );
        $numbers = $this->fixture()->select('select number, number_key from recall_batches where recall_id = ? order by id', [$id]);
        $this->assertSame([['b-101', 'B-101'], ['B-102', 'B-102']], array_map(fn ($b) => [$b->number, $b->number_key], $numbers));
        $this->assertSame(['b-101' => [true, null], 'B-102' => [true, null]], $this->pullList(), 'not on record: still to check by hand');

        $events = $this->auditEvents($this->acme, 'recall.record');
        $this->assertCount(1, $events);
        $this->assertSame([$this->manager, 'done'], [(int) $events[0]->actor_user_id, $events[0]->outcome]);

        $this->withdraw($id);
        $this->assertNotNull($this->fixture()->selectOne('select withdrawn_at from recalls where id = ?', [$id])->withdrawn_at);
        $withdrawn = $this->auditEvents($this->acme, 'recall.withdraw');
        $this->assertCount(1, $withdrawn);
        $this->assertSame('Entered for the wrong medicine', $withdrawn[0]->reason);
        $this->assertCount(1, $this->recalls(fn (Recalls $r, User $u) => $r->rows($u)), 'a withdrawn recall stays on the list');
    }

    public function test_RX_5_recall_refusals(): void
    {
        $first = $this->record(['B-101']);

        $this->assertSame('number_already_recalled', $this->refusal(fn () => $this->record(['B-200', ' b-101'])));
        $this->assertCount(1, $this->fixture()->select('select id from recalls'), 'nothing of a refused recall is kept');
        $this->assertSame('invalid', $this->refusal(fn () => $this->record([])), 'no batch number');
        $this->assertSame('invalid', $this->refusal(fn () => $this->record(['  '])), 'a blank number');
        $this->assertSame('invalid', $this->refusal(fn () => $this->record(['C-1'], issuedOn: '2099-01-01')), 'issued in the future');
        $this->assertSame('invalid', $this->refusal(fn () => $this->recalls(fn (Recalls $r, User $u) => $r->withdraw($first, '  ', $u))), 'withdrawing needs a reason');

        // The same number twice in one notice is one number.
        $twice = $this->record(['D-1', 'd-1 ']);
        $this->assertCount(1, $this->fixture()->select('select id from recall_batches where recall_id = ?', [$twice]));

        $this->withdraw($first);
        $this->assertSame('withdrawn', $this->refusal(fn () => $this->withdraw($first)));
        $this->assertSame('withdrawn', $this->refusal(fn () => $this->pullUnits($this->recallBatch($first, 'B-101'), 0)));
        $this->assertSame('accepted', $this->refusal(fn () => $this->record(['B-101'])), 'a withdrawn recall no longer holds the number');
    }

    public function test_RX_5_recalls_need_permission_and_stay_in_the_branch(): void
    {
        $id = $this->record(['B-101']);
        $cashier = $this->makeUser($this->acme, 'cashier');
        $denied = function (\Closure $call): bool {
            try {
                $call();
            } catch (AuthorizationException) {
                return true;
            }

            return false;
        };
        $this->assertTrue($denied(fn () => $this->record(['X-1'], $cashier)));

        $this->setPermission($this->acme, $this->owner, 'manager', 'recalls', false);
        $this->assertTrue($denied(fn () => $this->record(['X-1'])), 'the owner took it from managers');
        $this->assertTrue($denied(fn () => $this->withdraw($id)));
        $this->assertFalse($denied(fn () => $this->record(['X-1'], $this->owner)));

        // Another store neither sees nor gets it.
        $bravo = $this->makeTenant('bravo');
        $bravoOwner = $this->makeUser($bravo, 'owner', 'owner@bravo.example');
        $this->assertSame([], $this->asUser($bravo, $bravoOwner, fn (User $u) => app(Recalls::class)->rows($u)));
        $this->assertSame([], $this->state($this->makeDevice($bravo))->assertOk()->json('recalls'));
    }

    public function test_RX_5_recall_records_are_never_edited_or_deleted(): void
    {
        $id = $this->record(['B-101']);
        $this->pullUnits($this->recallBatch($id, 'B-101'), 0);
        $this->withdraw($id);

        foreach ([
            'update recalls set reason = \'x\'',
            'update recalls set withdrawn_at = null, withdrawn_by_user_id = null, withdrawn_reason = null',
            'update recall_batches set number = \'x\'',
            'update recall_pulls set units_base_units = 5',
            'delete from recall_pulls',
            'delete from recall_batches',
            'delete from recalls',
        ] as $sql) {
            try {
                $this->asUser($this->acme, $this->owner, fn () => DB::transaction(fn () => DB::statement($sql)));
                $this->fail("Allowed: {$sql}");
            } catch (QueryException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_RX_5_pull_moves_units_to_quarantine_at_average_cost(): void
    {
        $batch = $this->receiveBatch(10, 'B-101');
        $id = $this->record(['b-101']);

        $document = $this->pullUnits($this->recallBatch($id, 'b-101'), 30);

        $row = $this->fixture()->selectOne('select doc_type, source, created_by_user_id from documents where id = ?', [$document]);
        $this->assertSame(['recall_pull', 'back_office', $this->manager], [$row->doc_type, $row->source, (int) $row->created_by_user_id]);
        $this->assertSame(70, $this->balance($this->acme, $this->brufen['product_id']));
        $this->assertSame(30, $this->balance($this->acme, $this->brufen['product_id'], 'quarantine'));
        $this->assertCostState($this->acme, $this->brufen['product_id'], 70, 5_600);
        $this->assertSame([], $this->factCategories($document), 'quarantined stock keeps its value: no posting fact');

        $lot = $this->lotOfDocument($document);
        $this->assertSame([$batch, 30, 2_400, 'quarantine', null], [(int) $lot->batch_id, (int) $lot->quantity_base_units, (int) $lot->cost_paisa, $lot->state, $lot->original_line_id]);
        $this->assertSame(['b-101' => [false, 30]], $this->pullList());
        $this->assertCount(1, $this->auditEvents($this->acme, 'document.recall_pull'));
    }

    public function test_RX_5_pull_of_zero_units_marks_the_batch_gone(): void
    {
        $this->receiveBatch(10, 'B-101');
        $this->receiveBatch(10, 'B-101', '2029-09');
        $id = $this->record(['B-101']);

        $document = $this->pullUnits($this->recallBatch($id, 'B-101'), 0);

        $this->assertSame(200, $this->balance($this->acme, $this->brufen['product_id']));
        $this->assertNull($this->lotOfDocument($document));
        $gone = collect($this->syncState()->json('changes.batches'))->pluck('confirmed_gone')->all();
        $this->assertSame([true, true], $gone, 'both expiries of the number were looked for');
        $this->assertSame(['B-101' => [false, 0]], $this->pullList());
        $this->assertSame('invalid', $this->refusal(fn () => $this->pullUnits($this->recallBatch($id, 'B-101'), -1)));
    }

    public function test_RX_5_pull_beyond_stock_refused(): void
    {
        $this->receiveBatch(1, 'B-101');
        $id = $this->record(['B-101']);
        $batch = $this->recallBatch($id, 'B-101');

        $this->assertSame('over_on_hand', $this->refusal(fn () => $this->pullUnits($batch, 11)));
        $this->assertSame(10, $this->balance($this->acme, $this->brufen['product_id']));
        $this->assertSame(['B-101' => [true, null]], $this->pullList());

        $this->assertSame('accepted', $this->refusal(fn () => $this->pullUnits($batch, 10)));
        $this->assertSame(0, $this->balance($this->acme, $this->brufen['product_id']));
    }

    public function test_RX_5_batch_received_again_is_to_pull_again(): void
    {
        $id = $this->record(['B-101']);
        $batch = $this->recallBatch($id, 'B-101');
        $this->pullUnits($batch, 0);
        $this->assertSame(['B-101' => [false, 0]], $this->pullList());

        $this->receiveBatch(2, 'B-101');
        $this->assertSame(['B-101' => [true, 0]], $this->pullList(), 'recalled from the start');
        $this->assertTrue($this->syncState()->json('recalls.0.to_pull'));

        $this->pullUnits($batch, 20);
        $this->assertSame(['B-101' => [false, 20]], $this->pullList(), 'the units of every check added up');
    }

    public function test_RX_5_pulled_lot_not_released_until_withdrawn(): void
    {
        $brufenBatch = $this->receiveBatch(10, 'B-101');
        $id = $this->record(['B-101']);
        $lot = (int) $this->lotOfDocument($this->pullUnits($this->recallBatch($id, 'B-101'), 30))->id;
        $release = fn (int $lotId) => $this->asUser($this->acme, $this->manager, fn (User $u) => app(Quarantine::class)->release($lotId, $u));

        $this->assertSame('recall_stands', $this->refusal(fn () => $release($lot)));

        // A customer's return of the recalled batch stays in quarantine too.
        $sale = $this->sellNow(1, $this->line(5, ['batch' => ['batch_id' => $brufenBatch], 'batch_source' => 'picked']));
        $return = $this->returnDoc($this->device, 2, $sale, [$this->returnedLine($sale['body']['lines'][0]['line_id'], 2, 200)], envelope: $this->anHourFromNow());
        $this->sendSale($this->device, $return)->assertOk();
        $returned = (int) $this->returnLinesOf($return['doc_id'])[0]->id;
        $this->assertSame('recall_stands', $this->refusal(fn () => $release($returned)));

        // It can go back to the distributor as recalled.
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(SupplierReturns::class)->send(new SupplierReturnData($this->supplier, [
            new SupplierReturnLineData(productId: $this->brufen['product_id'], reason: 'recalled', quarantineLotId: $returned),
        ]), $u));
        $this->assertSame('with_supplier', $this->returnLinesOf($return['doc_id'])[0]->state);

        $this->withdraw($id);
        $this->assertSame('accepted', $this->refusal(fn () => $release($lot)));
        $this->assertSame(95, $this->balance($this->acme, $this->brufen['product_id']));
        $this->assertFalse($this->syncState()->json('changes.batches.0.confirmed_gone'), 'the batch is on the shelf again');
    }

    public function test_RX_5_reconciliation_agrees_after_a_pull(): void
    {
        $panadol = $this->makeProduct('Panadol 500mg', 20, 600);
        $loose = $this->makeProduct('Ponstan 250mg', 10, 900);
        $this->activate($this->acme, $panadol['product_id'], 450, 20);
        $this->activate($this->acme, $loose['product_id'], 700, 10);
        // Stock built from documents only, so the replay starts from nothing.
        $this->fixture()->delete('delete from product_costs where product_id = ?', [$this->brufen['product_id']]);
        $this->postCount($this->acme, $this->manager, 'opening_stock', [[$panadol, 100]]);
        $this->receiveBatch(5, 'P-1', product: $panadol);
        $this->receiveBatch(5, 'L-1', product: $loose);

        $counted = $this->record(['P-1'], product: $panadol);
        $uncounted = $this->record(['L-1'], product: $loose);
        $lot = (int) $this->lotOfDocument($this->pullUnits($this->recallBatch($counted, 'P-1'), 37))->id;
        $this->pullUnits($this->recallBatch($uncounted, 'L-1'), 13);
        $this->assertSame([], $this->reconcile($this->acme));

        $this->withdraw($counted);
        $this->asUser($this->acme, $this->manager, fn (User $u) => app(Quarantine::class)->release($lot, $u));
        $this->assertSame([], $this->reconcile($this->acme), 'after the release too');
    }

    public function test_RX_5_bills_that_sold_the_batch(): void
    {
        $batch = $this->receiveBatch(10, 'B-101');
        $this->fixture()->update("update receipt_lots set received_at = now() - interval '1 day'");
        $customer = $this->makeCustomer($this->acme, 'Bilal');
        $this->fixture()->update("update customers set phone = '03001234567' where id = ?", [$customer]);

        $named = $this->sellNow(1, $this->line(5, ['batch' => ['batch_id' => $batch], 'batch_source' => 'picked']), body: ['customer' => $this->existingCustomer($customer)]);
        // Scanned with an expiry the store has no record of: the same recalled number.
        $scanned = $this->sellNow(2, $this->line(4, ['batch' => ['number' => 'b-101', 'expiry' => '2028-01-31'], 'batch_source' => 'scanned']));
        $this->sellNow(3, $this->line(7));
        $other = $this->sellNow(4, $this->line(9, ['batch' => ['number' => 'Z-9', 'expiry' => '2028-01-31'], 'batch_source' => 'scanned']));

        $id = $this->record(['B-101', 'Q-1']);
        $sold = $this->recalls(fn (Recalls $r, User $u) => $r->bills($this->recallBatch($id, 'B-101'), $u));

        $bills = collect($sold->bills)->mapWithKeys(fn ($b) => [$b->receipt_number => [(int) $b->units, $b->customer_name, $b->customer_phone]])->sortKeys()->all();
        $expected = [$named['receipt_number'] => [5, 'Bilal', '03001234567'], $scanned['receipt_number'] => [4, null, null]];
        ksort($expected);
        $this->assertSame($expected, $bills);
        $this->assertArrayNotHasKey($other['receipt_number'], $bills);
        $this->assertSame(7, $sold->unconfirmed_units, 'sold without a batch since it first arrived');

        $none = $this->recalls(fn (Recalls $r, User $u) => $r->bills($this->recallBatch($id, 'Q-1'), $u));
        $this->assertSame([], $none->bills);
        $this->assertNull($none->unconfirmed_units, 'never received by number: no date to count from');
    }

    public function test_RX_5_receiving_a_recalled_number_warns(): void
    {
        $id = $this->record(['B-101']);
        try {
            $this->receiveBatch(2, 'b-101', checked: false);
            $this->fail('A recalled number was received without a warning.');
        } catch (ReceivingRefused $e) {
            $this->assertSame(['warnings_unchecked', ['batch_recalled']], [$e->reason, $e->details]);
        }
        try {
            $this->postQuickReceive($this->acme, $this->manager, $this->quickReceive($this->supplier, [$this->quickReceiveLine($this->brufen, 1, 1000, 'B-101', '2029-06')]));
            $this->fail('A recalled number was quick-received without a warning.');
        } catch (ReceivingRefused $e) {
            $this->assertSame(['batch_recalled'], $e->details);
        }

        $this->receiveBatch(2, 'b-101');
        $this->withdraw($id);
        $this->receiveBatch(2, 'B-101', checked: false);
        $this->assertSame(40, $this->balance($this->acme, $this->brufen['product_id']));
    }

    public function test_SAF_1_state_carries_recalls_and_recalled_batches(): void
    {
        $this->receiveBatch(3, 'B-101');
        $this->receiveBatch(3, 'B-101', '2029-09');
        $this->receiveBatch(3, 'B-102');
        $first = $this->syncState();
        $this->assertSame([], $first->json('recalls'));
        $this->assertSame(['B-101' => false, 'B-102' => false], $this->recalledBatches($first));

        $id = $this->record([' b-101', 'NEW-7']);
        $next = $this->syncState($first->json('cursor'));
        $this->assertSame([
            ['recall_id' => $id, 'product_id' => $this->brufen['product_id'], 'number' => 'b-101', 'to_pull' => true],
            ['recall_id' => $id, 'product_id' => $this->brufen['product_id'], 'number' => 'NEW-7', 'to_pull' => true],
        ], $next->json('recalls'), 'also a number the store has no record of');
        $this->assertSame(['B-101' => true, 'B-102' => false], $this->recalledBatches($next), 're-sent, whatever the case');
        $this->assertCount(2, collect($next->json('changes.batches'))->where('recalled', true), 'whatever the expiry');

        // The whole list on every response, unchanged or not.
        $this->pullUnits($this->recallBatch($id, 'b-101'), 0);
        $later = $this->syncState($next->json('cursor'));
        $this->assertSame([false, true], array_column($later->json('recalls'), 'to_pull'));
        $this->assertCount(2, $this->syncState($later->json('cursor'))->json('recalls'));
    }

    public function test_SAF_1_withdrawn_recall_leaves_the_state(): void
    {
        $this->receiveBatch(3, 'B-101');
        $id = $this->record(['B-101']);
        $before = $this->syncState();
        $this->assertSame(['B-101' => true], $this->recalledBatches($before));

        $this->withdraw($id);
        $after = $this->syncState($before->json('cursor'));
        $this->assertSame([], $after->json('recalls'));
        $this->assertSame(['B-101' => false], $this->recalledBatches($after));
    }

    public function test_SAF_1_recalled_batch_sold_posts_flagged(): void
    {
        $batch = $this->receiveBatch(3, 'B-101');
        $picked = ['batch' => ['batch_id' => $batch], 'batch_source' => 'picked'];
        $id = $this->record(['B-101', 'NEW-7']);

        $sale = $this->sellNow(1, $this->line(5, $picked), ['captured_offline' => true]);
        $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status, 'kept, not refused');
        $this->assertSame(['RECALLED_BATCH_SOLD_OFFLINE'], $this->batchFlags($sale));
        $flag = $this->fixture()->selectOne("select details from document_flags where code = 'RECALLED_BATCH_SOLD_OFFLINE'");
        $this->assertEquals(['recall_id' => $id, 'number' => 'B-101'], json_decode($flag->details, true));

        $scanned = $this->sellNow(2, $this->line(5, ['batch' => ['number' => 'new-7', 'expiry' => '2029-06-30'], 'batch_source' => 'scanned']), ['captured_offline' => true]);
        $this->assertSame(['RECALLED_BATCH_SOLD_OFFLINE'], $this->batchFlags($scanned), 'a number with no record');

        // Made on 2026-12-10 (the fixture's date), before the recall was recorded; synced now.
        $this->fixture()->update("update recalls set recorded_at = '2026-12-11T00:00:00+05:00'");
        $earlier = $this->sale($this->device, 3, [$this->line(5, $picked)], ['captured_offline' => true]);
        $this->sendSale($this->device, $earlier)->assertOk();
        $this->assertSame([], $this->batchFlags($earlier), 'sold before the recall');

        $this->withdraw($id);
        $this->assertSame([], $this->batchFlags($this->sellNow(4, $this->line(5, $picked))), 'the recall was withdrawn');
    }

    public function test_SAF_1_line_without_batch_flagged_while_recalled_batch_not_gone(): void
    {
        $batch = $this->receiveBatch(3, 'B-101');
        $this->receiveBatch(3, 'B-102');
        $this->assertSame([], $this->batchFlags($this->sellNow(1, $this->line(2))), 'far from expiry, no recall');

        $id = $this->record(['B-101']);
        $this->assertSame(['BATCH_NOT_CONFIRMED'], $this->batchFlags($this->sellNow(2, $this->line(2))));
        $flag = $this->fixture()->selectOne("select details from document_flags where code = 'BATCH_NOT_CONFIRMED'");
        $this->assertSame(['batch_ids' => [$batch]], json_decode($flag->details, true));

        $this->pullUnits($this->recallBatch($id, 'B-101'), 30 - 4);
        $this->assertSame([], $this->batchFlags($this->sellNow(3, $this->line(2))), 'pulled: confirmed gone');
    }
}
