<?php

namespace Tests\Feature\Catalog;

use Tests\Support\CatalogFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\Support\RegisterFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 24: substitutes by salt (SAF-3, PRM-3; Q-249 to Q-252; sync-api.yaml ProductItem
 * `ingredients`, `strength`, `substitute_concept_id`; sale.v3.schema.json line `substitution`;
 * core-tables.md section 19l; flags.md SUBSTITUTE_NOT_CONFIRMED). The page "Substitutions" is
 * /admin/substitutions, `App\Filament\Pages\SubstitutionsPage`.
 */
class SubstitutionTest extends TestCase
{
    use CatalogFixtures, CostingFixtures, DeviceFixtures, PrescriptionFixtures, RegisterFixtures, SalesFixtures, StoreSetupFixtures;

    private const PAGE = '/admin/substitutions';

    private array $acme;

    private array $device;

    private int $owner;

    private int $qp;

    private int $cashier;

    private int $concept;

    private array $panadol;

    private array $calpol;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->qp = $this->makeUser($this->acme, 'qp');
        $this->cashier = $this->makeUser($this->acme, 'cashier');
        $this->concept = $this->makeConcept('paracetamol', '500mg', 'tablet');
        $this->panadol = $this->brand('Panadol 500mg');
        $this->calpol = $this->brand('Calpol 500mg');
        $this->classify($this->panadol, 'none');
    }

    /** An activated brand of the paracetamol concept. */
    private function brand(string $name): array
    {
        $product = $this->makeProduct($name);
        $this->fixture()->update('update products set concept_id = ? where id = ?', [$this->concept, $product['product_id']]);
        $this->activateProduct($this->acme, $product);

        return $product;
    }

    /** A line of Calpol sold in place of Panadol. */
    private function substituteLine(array $substitution = [], array $overrides = []): array
    {
        return $this->saleLine($this->calpol['product_id'], $this->calpol['pack_id'], 10, [
            'rx' => ['capture_level' => 'none'],
            'dispensed_by_user_id' => $this->cashier,
            'substitution' => ['requested_product_id' => $this->panadol['product_id'], 'confirmed_by_user_id' => $this->qp, ...$substitution],
            ...$overrides,
        ]);
    }

    private function sell(array $line, int $sequence = 1, ?array $device = null, array $envelope = []): array
    {
        return $this->sellLines($device ?? $this->device, $sequence, [$line], ['schema_version' => 3, ...$envelope]);
    }

    /** @return list<object> */
    private function substitutions(): array
    {
        return $this->fixture()->select('select * from sale_substitutions order by document_id, line_id');
    }

    /** @return list<array<string, mixed>|null> the details of each SUBSTITUTE_NOT_CONFIRMED flag on the sale */
    private function notConfirmed(array $sale): array
    {
        return array_values(array_map(
            fn ($f) => json_decode($f->details, true),
            $this->fixture()->select(
                "select f.details::text as details from document_flags f
                 join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
                 join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
                 where i.doc_id = ? and f.code = 'SUBSTITUTE_NOT_CONFIRMED' and f.line_id = ?",
                [$sale['doc_id'], $sale['body']['lines'][0]['line_id']],
            ),
        ));
    }

    /** @return array<int, array<string, mixed>> products by ID */
    private function sentProducts(?string $cursor = null): array
    {
        return collect($this->state($this->device, $cursor)->assertOk()->json('changes.products'))->keyBy('id')->all();
    }

    public function test_SAF_3_state_sends_the_salt_and_the_verified_concept(): void
    {
        $sent = $this->sentProducts();

        foreach ([$this->panadol, $this->calpol] as $product) {
            $item = $sent[$product['product_id']];
            $this->assertSame(['paracetamol', '500mg', $this->concept], [$item['ingredients'], $item['strength'], $item['substitute_concept_id']]);
        }
    }

    public function test_SAF_3_state_sends_no_substitute_concept_for_an_unverified_medicine(): void
    {
        $unclassified = $this->makeProduct('Brufen 400mg');
        $unlinked = $this->makeProduct('Unknown tonic', linked: false);
        $sent = $this->sentProducts();

        $item = $sent[$unclassified['product_id']];
        $this->assertSame('fixture', $item['ingredients'], 'salt search works before the pharmacist has classified it');
        $this->assertNull($item['substitute_concept_id']);

        $item = $sent[$unlinked['product_id']];
        $this->assertSame([null, null, null], [$item['ingredients'], $item['strength'], $item['substitute_concept_id']]);

        // Classified only under the draft version, which is not in force (RX-2, Q-249).
        $this->fixture()->insert(
            "insert into concept_classifications (concept_id, rule_version_id, medicinal, capture_level, controlled, licence_restriction, qp_supervision, verified_by, verified_at)
             select p.concept_id, r.id, true, 'none', false, 'none', false, 'Test Pharmacist', now()
             from products p, rule_versions r where p.id = ? and r.code = 'PB_DRAFT_2026'",
            [$unclassified['product_id']],
        );
        $this->assertNull($this->sentProducts()[$unclassified['product_id']]['substitute_concept_id']);
    }

    public function test_SAF_3_classifying_a_concept_resends_its_products_for_substitutes(): void
    {
        $brufen = $this->makeProduct('Brufen 400mg');
        $cursor = $this->state($this->device)->assertOk()->json('cursor');
        $this->classify($brufen, 'none');

        $item = $this->sentProducts($cursor)[$brufen['product_id']] ?? null;
        $this->assertNotNull($item, 're-sent');
        $this->assertIsInt($item['substitute_concept_id']);
    }

    public function test_PRM_3_substitution_records_who_confirmed_and_who_dispensed(): void
    {
        $sale = $this->sell($this->substituteLine());

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $rows = $this->substitutions();
        $this->assertCount(1, $rows);
        $this->assertSame($sale['body']['lines'][0]['line_id'], $rows[0]->line_id);
        $this->assertSame(
            [$this->documentOf($sale['doc_id'])->id, $this->calpol['product_id'], $this->panadol['product_id'], $this->qp, $this->cashier, $this->acme['branch_id']],
            [$rows[0]->document_id, $rows[0]->product_id, $rows[0]->requested_product_id, $rows[0]->confirmed_by_user_id, $rows[0]->dispensed_by_user_id, $rows[0]->branch_id],
        );
    }

    public function test_SAF_3_substitution_moves_the_stock_of_the_brand_sold(): void
    {
        $this->sell($this->substituteLine());

        $this->assertSame(-10, $this->balance($this->acme, $this->calpol['product_id']));
        $this->assertNull($this->balance($this->acme, $this->panadol['product_id']), 'the brand asked for does not move');
    }

    public function test_SAF_3_substitution_not_confirmed_by_a_qp_posts_flagged(): void
    {
        $other = $this->makeTenant('other');
        $disabledQp = $this->makeUser($this->acme, 'qp', 'left@acme.example');
        $this->fixture()->update("update users set disabled_at = '2026-01-01T00:00:00+05:00' where id = ?", [$disabledQp]);
        $confirmers = [
            'cashier' => $this->cashier, 'owner' => $this->owner, 'unknown user' => 999999,
            "another store's QP" => $this->makeUser($other, 'qp', 'qp@other.example'), 'QP disabled before the sale' => $disabledQp,
        ];

        $sequence = 0;
        foreach ($confirmers as $who => $userId) {
            $sale = $this->sell($this->substituteLine(['confirmed_by_user_id' => $userId]), ++$sequence);
            $this->assertSame('posted_flagged', $this->postingOf($sale['doc_id'])->status, $who);
            $this->assertEquals([['requested_product_id' => $this->panadol['product_id'], 'confirmed_by_user_id' => $userId]], $this->notConfirmed($sale), $who);
        }
        $this->assertCount(count($confirmers), $this->substitutions(), 'recorded all the same');

        // Disabled after the sale: they were a QP when they confirmed it.
        $this->fixture()->update("update users set disabled_at = now() + interval '1 day' where id = ?", [$disabledQp]);
        $sale = $this->sell($this->substituteLine(['confirmed_by_user_id' => $disabledQp]), ++$sequence);
        $this->assertSame([], $this->notConfirmed($sale));
    }

    public function test_SAF_3_substitution_with_an_unknown_product_still_posts(): void
    {
        $sale = $this->sell($this->substituteLine(['requested_product_id' => 999999]));

        $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status);
        $this->assertSame(999999, $this->substitutions()[0]->requested_product_id);
        $this->assertStringContainsString('Unknown product', $this->pageText($this->acme, $this->qp, self::PAGE));
    }

    public function test_SAF_3_substitution_without_a_dispenser_does_not_decode(): void
    {
        $line = $this->substituteLine();
        unset($line['dispensed_by_user_id']);
        $sale = $this->sale($this->device, 1, [$line], ['schema_version' => 3]);
        $this->sendSale($this->device, $sale)->assertOk();

        $this->assertSame(['review', 'UNDECODABLE'], [$this->postingOf($sale['doc_id'])->status, $this->postingOf($sale['doc_id'])->review_reason]);
    }

    public function test_TXN_4_sale_versions_1_and_2_still_decode_without_substitutions(): void
    {
        foreach ([1, 2, 3] as $version) {
            $sale = $this->sale($this->device, $version, [$this->saleLine($this->calpol['product_id'], $this->calpol['pack_id'], 1)], ['schema_version' => $version]);
            $this->sendSale($this->device, $sale)->assertOk();
            $this->assertSame('posted', $this->postingOf($sale['doc_id'])->status, "version {$version}");
        }
        $this->assertSame([], $this->substitutions());

        // A version 2 sale has no such field.
        $sale = $this->sale($this->device, 4, [$this->substituteLine()], ['schema_version' => 2]);
        $this->sendSale($this->device, $sale)->assertOk();
        $this->assertSame('review', $this->postingOf($sale['doc_id'])->status);
    }

    public function test_TXN_3_substitutions_are_never_changed_or_deleted(): void
    {
        $this->sell($this->substituteLine());

        $this->refusedAs($this->acme, $this->owner, "update sale_substitutions set confirmed_by_user_id = {$this->owner}");
        $this->refusedAs($this->acme, $this->owner, 'delete from sale_substitutions');
    }

    public function test_SAF_3_substitutions_page_lists_what_was_asked_for_and_sold(): void
    {
        $this->assertStringContainsString('No substitutes sold yet', $this->pageText($this->acme, $this->qp, self::PAGE));
        $sale = $this->sell($this->substituteLine());
        $flagged = $this->sell($this->substituteLine(['confirmed_by_user_id' => $this->owner]), 2);

        $text = $this->pageText($this->acme, $this->qp, self::PAGE);
        foreach (['Panadol 500mg', 'Calpol 500mg', 'qp@acme.example', 'cashier@acme.example', $sale['receipt_number'], $flagged['receipt_number']] as $shown) {
            $this->assertStringContainsString($shown, $text);
        }
        $this->assertSame(1, substr_count($text, 'Not a qualified person'), 'only the flagged one is marked');
    }

    public function test_SAF_3_substitutions_page_only_for_qp_manager_and_owner(): void
    {
        foreach (['qp' => $this->qp, 'owner' => $this->owner, 'manager' => $this->makeUser($this->acme, 'manager')] as $role => $user) {
            $this->assertSame(200, $this->statusFor($this->acme, $user, self::PAGE), $role);
        }
        $this->assertSame(403, $this->statusFor($this->acme, $this->cashier, self::PAGE));
    }

    public function test_SAF_3_manager_sees_own_branch_substitutions_only(): void
    {
        $north = $this->makeBranch($this->acme, 'B2');
        $northDevice = $this->makeDevice($north, 'W2');
        $manager = $this->makeUser($this->acme, 'manager');
        $main = $this->sell($this->substituteLine());
        $other = $this->sell($this->substituteLine(), 1, $northDevice, ['receipt_number' => 'B2-W2-E1-000001']);

        $managerText = $this->pageText($this->acme, $manager, self::PAGE);
        $ownerText = $this->pageText($this->acme, $this->owner, self::PAGE);

        $this->assertStringContainsString($main['receipt_number'], $managerText);
        $this->assertStringNotContainsString($other['receipt_number'], $managerText);
        $this->assertStringContainsString($main['receipt_number'], $ownerText);
        $this->assertStringContainsString($other['receipt_number'], $ownerText);
    }
}
