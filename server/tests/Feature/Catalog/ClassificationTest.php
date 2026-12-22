<?php

namespace Tests\Feature\Catalog;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 19: medicine classification (CAT-2, RX-2; Q-228 to Q-233; core-tables.md section 3).
 * `concepts:worksheet {file} [--rule-version=PB_DR_2007] [--all]` writes the pharmacist's CSV;
 * `concepts:classify {file} --verified-by= --verified-on=` imports the filled one. Both need `--staff`.
 */
class ClassificationTest extends TestCase
{
    use CatalogFixtures, DeviceFixtures, LedgerFixtures, StoreSetupFixtures;

    private const HEADER = 'rule_version,concept_id,ingredients,strength,form,brands,medicinal,capture_level,controlled,licence_restriction,qp_supervision';

    private const PHARMACIST = 'Test Pharmacist, reg. TEST-1';

    private const CONTROLLED = ['yes', 'full_record', 'yes', 'form_9_only', 'yes'];

    private const OTC = ['yes', 'none', 'no', 'none', 'no'];

    private function ruleVersionId(string $code): int
    {
        return (int) $this->fixture()->selectOne('select id from rule_versions where code = ?', [$code])->id;
    }

    private function link(int $productId, int $conceptId): void
    {
        $this->fixture()->update('update products set concept_id = ? where id = ?', [$conceptId, $productId]);
    }

    /** A new path inside a temporary folder, removed after the test. */
    private function newPath(): string
    {
        $path = $this->csvFile('');
        unlink($path);

        return $path;
    }

    /** @return list<array<string, string>> the exported rows, keyed by the header */
    private function worksheet(array $options = []): array
    {
        $path = $this->newPath();
        [$exit, $output] = $this->operator('concepts:worksheet', ['file' => $path, ...$options]);
        $this->assertSame(0, $exit, $output);
        $lines = explode("\n", rtrim((string) file_get_contents($path), "\n"));
        $this->assertSame(self::HEADER, $lines[0]);

        return array_map(
            fn (string $line) => array_combine(explode(',', self::HEADER), str_getcsv($line, ',', '"', '')),
            array_slice($lines, 1),
        );
    }

    /**
     * A filled worksheet file. Each row: concept ID, the five answers, and optionally the rule
     * version and other columns to overwrite.
     */
    private function filled(array ...$rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, explode(',', self::HEADER), ',', '"', '');
        foreach ($rows as $row) {
            [$conceptId, $answers, $overrides] = $row + [2 => []];
            $concept = $this->fixture()->selectOne('select * from concepts where id = ?', [$conceptId]);
            fputcsv($out, array_values([
                'rule_version' => 'PB_DR_2007', 'concept_id' => $conceptId,
                'ingredients' => $concept?->ingredients, 'strength' => $concept?->strength, 'form' => $concept?->form,
                'brands' => '', 'medicinal' => $answers[0], 'capture_level' => $answers[1], 'controlled' => $answers[2],
                'licence_restriction' => $answers[3], 'qp_supervision' => $answers[4], ...$overrides,
            ]), ',', '"', '');
        }
        rewind($out);

        return $this->csvFile((string) stream_get_contents($out));
    }

    /** @return array{0: int, 1: string} */
    private function classify(string $file, array $options = [], bool $staff = true): array
    {
        return $this->operator('concepts:classify', [
            'file' => $file, '--verified-by' => self::PHARMACIST, '--verified-on' => '2026-12-20', ...$options,
        ], $staff);
    }

    /** @return list<mixed>|null the five answers held for the concept */
    private function answersOf(int $conceptId, string $ruleVersion = 'PB_DR_2007'): ?array
    {
        $c = $this->fixture()->selectOne(
            'select * from concept_classifications where concept_id = ? and rule_version_id = ?',
            [$conceptId, $this->ruleVersionId($ruleVersion)],
        );

        return $c === null ? null : [$c->medicinal, $c->capture_level, $c->controlled, $c->licence_restriction, $c->qp_supervision];
    }

    /** @return list<object> */
    private function history(): array
    {
        return $this->fixture()->select('select * from concept_classification_history order by id');
    }

    public function test_RX_2_both_rule_versions_exist_and_2007_is_in_force(): void
    {
        $rows = collect($this->fixture()->select('select code, verified, in_force_from is not null as in_force from rule_versions'))->keyBy('code');

        $this->assertEqualsCanonicalizing(['PB_DR_2007', 'PB_DRAFT_2026'], $rows->keys()->all());
        $this->assertSame([true, true], [$rows['PB_DR_2007']->verified, $rows['PB_DR_2007']->in_force]);
        $this->assertSame([false, false], [$rows['PB_DRAFT_2026']->verified, $rows['PB_DRAFT_2026']->in_force]);
    }

    public function test_RX_2_unverified_version_cannot_be_put_in_force(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('rule_versions_in_force_is_verified');

        $this->fixture()->transaction(function ($db): void {
            $db->update('update rule_versions set in_force_from = null');
            $db->update("update rule_versions set in_force_from = '2026-01-01' where code = 'PB_DRAFT_2026'");
        });
    }

    public function test_RX_2_draft_classification_does_not_reach_the_counter(): void
    {
        $tenant = $this->makeTenant('acme');
        $product = $this->makeProduct('Drafted', linked: false)['product_id'];
        $concept = $this->makeConcept();
        $this->link($product, $concept);

        [$exit, $output] = $this->classify($this->filled([$concept, self::CONTROLLED, ['rule_version' => 'PB_DRAFT_2026']]));

        $this->assertSame(0, $exit, $output);
        $this->assertSame([true, 'full_record', true, 'form_9_only', true], $this->answersOf($concept, 'PB_DRAFT_2026'));
        $this->assertNull($this->answersOf($concept));
        $sent = collect($this->state($this->makeDevice($tenant, 'W1'))->assertOk()->json('changes.products'))->keyBy('id')[$product];
        $this->assertSame(['acknowledgement', false], [$sent['capture_level'], $sent['controlled']]);
    }

    public function test_CAT_2_worksheet_lists_unclassified_concepts_with_brands(): void
    {
        $open = $this->makeConcept('amoxicillin, clavulanic acid', '500mg/125mg', 'tablet');
        $done = $this->makeConcept('paracetamol', '500mg', 'tablet');
        $this->link($this->makeProduct('Calamox', linked: false)['product_id'], $open);
        $this->link($this->makeProduct('Augmentin', linked: false)['product_id'], $open);
        $this->assertSame(0, $this->classify($this->filled([$done, self::OTC]))[0]);

        $rows = $this->worksheet();

        $this->assertSame([(string) $open], array_column($rows, 'concept_id'));
        $this->assertSame(
            ['PB_DR_2007', 'amoxicillin, clavulanic acid', '500mg/125mg', 'tablet', 'Augmentin (GSK); Calamox (GSK)'],
            [$rows[0]['rule_version'], $rows[0]['ingredients'], $rows[0]['strength'], $rows[0]['form'], $rows[0]['brands']],
        );
        $this->assertSame(['', '', '', '', ''], array_slice(array_values($rows[0]), 6), 'nothing is guessed (CAT-2)');

        // --all adds the classified ones with their current answers, for corrections.
        $all = collect($this->worksheet(['--all' => true]))->keyBy('concept_id');
        $this->assertCount(2, $all);
        $this->assertSame(self::OTC, array_slice(array_values($all[$done]), 6));

        // The draft is its own worksheet.
        $draft = $this->worksheet(['--rule-version' => 'PB_DRAFT_2026']);
        $this->assertEqualsCanonicalizing([(string) $open, (string) $done], array_column($draft, 'concept_id'));
        $this->assertSame('PB_DRAFT_2026', $draft[0]['rule_version']);
        $this->assertSame(1, $this->operator('concepts:worksheet', ['file' => $this->newPath(), '--rule-version' => 'NOPE'])[0]);
        $this->assertSame(1, $this->operator('concepts:worksheet', ['file' => $this->newPath()], staff: false)[0]);
    }

    public function test_CAT_2_worksheet_never_overwrites_a_file(): void
    {
        $this->makeConcept();
        $filled = $this->csvFile('the pharmacist\'s answers');

        [$exit] = $this->operator('concepts:worksheet', ['file' => $filled]);

        $this->assertSame(1, $exit);
        $this->assertSame('the pharmacist\'s answers', file_get_contents($filled));
    }

    public function test_CAT_2_worksheet_neutralises_spreadsheet_formulas(): void
    {
        $concept = $this->makeConcept('=HYPERLINK("x")', '500mg', 'tablet');
        $this->link($this->makeProduct('=1+1', linked: false)['product_id'], $concept);

        $path = $this->newPath();
        $this->assertSame(0, $this->operator('concepts:worksheet', ['file' => $path])[0]);
        $row = str_getcsv(explode("\n", (string) file_get_contents($path))[1], ',', '"', '');
        $this->assertSame(["'=HYPERLINK(\"x\")", "'=1+1 (GSK)"], [$row[2], $row[5]]);

        // The same file, filled in, still matches its concept.
        [$exit, $output] = $this->classify($this->filled([$concept, self::OTC, ['ingredients' => $row[2]]]));
        $this->assertSame(0, $exit, $output);
        $this->assertNotNull($this->answersOf($concept));
    }

    public function test_CAT_2_classify_records_pharmacist_staff_and_history(): void
    {
        $concept = $this->makeConcept();

        [$exit, $output] = $this->classify($this->filled([$concept, self::CONTROLLED]));

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('1 classified', $output);
        $this->assertSame([true, 'full_record', true, 'form_9_only', true], $this->answersOf($concept));
        $row = $this->fixture()->selectOne("select verified_by, to_char(verified_at at time zone 'Asia/Karachi', 'YYYY-MM-DD HH24:MI') as at from concept_classifications");
        $this->assertSame([self::PHARMACIST, '2026-12-20 00:00'], [$row->verified_by, $row->at]);

        $history = $this->history();
        $this->assertCount(1, $history);
        $this->assertSame(
            [$concept, $this->ruleVersionId('PB_DR_2007'), 'full_record', true, true, 'form_9_only', true, self::PHARMACIST, $this->staffUserId()],
            [(int) $history[0]->concept_id, (int) $history[0]->rule_version_id, $history[0]->capture_level, $history[0]->controlled, $history[0]->medicinal,
                $history[0]->licence_restriction, $history[0]->qp_supervision, $history[0]->verified_by, (int) $history[0]->recorded_by_staff_user_id],
        );
    }

    public function test_CAT_2_classify_needs_staff_pharmacist_and_date(): void
    {
        $concept = $this->makeConcept();
        $file = $this->filled([$concept, self::OTC]);

        $this->assertSame(1, $this->classify($file, staff: false)[0], 'no staff');
        $this->assertSame(1, $this->classify($file, ['--verified-by' => ' '])[0], 'no pharmacist');
        $this->assertSame(1, $this->classify($file, ['--verified-on' => ''])[0], 'no date');
        $this->assertSame(1, $this->classify($file, ['--verified-on' => '2026-02-30'])[0], 'not a date');
        $this->assertSame(1, $this->classify($file, ['--verified-on' => now('Asia/Karachi')->addDay()->toDateString()])[0], 'a future date');
        $this->assertSame(1, $this->classify('/nonexistent/worksheet.csv')[0], 'no file');
        $this->assertSame(1, $this->classify($this->csvFile("concept_id,capture_level\n{$concept},none\n"))[0], 'another header');
        $this->assertNull($this->answersOf($concept));
        $this->assertSame([], $this->history());
    }

    public function test_CAT_2_one_bad_row_refuses_the_whole_file(): void
    {
        $good = $this->makeConcept('paracetamol');
        $other = $this->makeConcept('ibuprofen');
        $bad = [
            'an unknown level' => [$other, ['yes', 'prescription', 'no', 'none', 'no']],
            'a value that is not yes or no' => [$other, ['maybe', 'none', 'no', 'none', 'no']],
            'an unknown restriction' => [$other, ['yes', 'none', 'no', 'form_10_only', 'no']],
            'half filled in' => [$other, ['yes', 'none', '', 'none', 'no']],
            'an unknown concept' => [999_999, self::OTC],
            'an unknown rule version' => [$other, self::OTC, ['rule_version' => 'NOPE']],
            'a row that names another medicine' => [$other, self::OTC, ['ingredients' => 'morphine']],
            'a concept given twice' => [$good, self::OTC],
        ];

        foreach ($bad as $why => $row) {
            [$exit, $output] = $this->classify($this->filled([$good, self::OTC], $row));
            $this->assertSame(1, $exit, $why);
            $this->assertStringContainsString('line 3', $output, $why);
            $this->assertNull($this->answersOf($good), "{$why}: nothing is imported");
        }
        $this->assertSame([], $this->history());
    }

    public function test_CAT_2_contradictory_classifications_refused(): void
    {
        $concept = $this->makeConcept();
        $contradictions = [
            ['yes', 'prescription_reference', 'yes', 'none', 'no'], // controlled without a full record
            ['yes', 'full_record', 'no', 'none', 'no'],             // a full record but not controlled
            ['no', 'acknowledgement', 'no', 'none', 'no'],          // not a medicine
            ['no', 'none', 'no', 'form_9_only', 'no'],
            ['no', 'none', 'no', 'none', 'yes'],
        ];

        foreach ($contradictions as $answers) {
            $this->assertSame(1, $this->classify($this->filled([$concept, $answers]))[0], implode(',', $answers));

            try {
                $this->fixture()->insert(
                    "insert into concept_classifications (concept_id, rule_version_id, medicinal, capture_level, controlled, licence_restriction, qp_supervision, verified_by, verified_at)
                     values (?, ?, ?, ?, ?, ?, ?, 'x', now())",
                    [$concept, $this->ruleVersionId('PB_DR_2007'), $answers[0], $answers[1], $answers[2], $answers[3], $answers[4]],
                );
                $this->fail('The database accepted '.implode(',', $answers));
            } catch (QueryException $e) {
                $this->assertSame('23514', $e->getCode(), 'a check constraint');
            }
        }
        $this->assertNull($this->answersOf($concept));

        $this->assertSame(0, $this->classify($this->filled([$concept, ['no', 'none', 'no', 'none', 'no']]))[0], 'a non-medicine');
    }

    public function test_CAT_2_blank_and_unchanged_rows_change_nothing(): void
    {
        $done = $this->makeConcept('paracetamol');
        $doubtful = $this->makeConcept('ibuprofen');
        $this->assertSame(0, $this->classify($this->filled([$done, self::OTC]))[0]);
        $before = $this->fixture()->select('select * from concept_classifications');

        [$exit, $output] = $this->classify($this->filled([$done, self::OTC], [$doubtful, ['', '', '', '', '']]), ['--verified-on' => '2026-12-21']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('0 classified', $output);
        $this->assertStringContainsString('1 unchanged', $output);
        $this->assertStringContainsString('1 left blank', $output);
        $this->assertNull($this->answersOf($doubtful));
        $this->assertEquals($before, $this->fixture()->select('select * from concept_classifications'));
        $this->assertCount(1, $this->history());
    }

    public function test_CAT_2_correction_keeps_the_earlier_answer(): void
    {
        $concept = $this->makeConcept();
        $this->assertSame(0, $this->classify($this->filled([$concept, self::OTC]))[0]);

        [$exit, $output] = $this->classify($this->filled([$concept, self::CONTROLLED]), ['--verified-by' => 'Second Pharmacist', '--verified-on' => '2026-12-21']);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([true, 'full_record', true, 'form_9_only', true], $this->answersOf($concept));
        $this->assertSame(
            [['none', self::PHARMACIST], ['full_record', 'Second Pharmacist']],
            array_map(fn ($h) => [$h->capture_level, $h->verified_by], $this->history()),
        );
    }

    public function test_CAT_2_history_is_never_edited_or_deleted(): void
    {
        $this->assertSame(0, $this->classify($this->filled([$this->makeConcept(), self::OTC]))[0]);

        foreach (["update concept_classification_history set capture_level = 'acknowledgement'", 'delete from concept_classification_history'] as $sql) {
            try {
                DB::connection('pgsql_owner')->statement($sql);
                $this->fail("Accepted: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('insert-only', $e->getMessage());
            }
        }
        $this->assertSame('none', $this->history()[0]->capture_level);
    }

    public function test_CAT_2_linked_product_inherits_classification_and_unlinked_does_not(): void
    {
        $tenant = $this->makeTenant('acme');
        $device = $this->makeDevice($tenant, 'W1');
        $concept = $this->makeConcept('morphine', '10mg', 'tablet');
        $linked = $this->makeProduct('Morphine 10mg', linked: false)['product_id'];
        // The same words in the brand name, but no link: nothing is guessed from names.
        $namesake = $this->makeProduct('morphine 10mg tablet', linked: false)['product_id'];
        $cursor = $this->state($device)->assertOk()->json('cursor');

        $this->assertSame(0, $this->operator('catalog:link', ['product' => $linked, 'concept' => $concept])[0]);
        [$exit, $output] = $this->classify($this->filled([$concept, self::CONTROLLED]));
        $this->assertSame(0, $exit, $output);

        $sent = collect($this->state($device, $cursor)->assertOk()->json('changes.products'))->keyBy('id');
        $this->assertSame(['full_record', true], [$sent[$linked]['capture_level'], $sent[$linked]['controlled']]);
        $all = collect($this->state($device)->assertOk()->json('changes.products'))->keyBy('id');
        $this->assertSame(['acknowledgement', false], [$all[$namesake]['capture_level'], $all[$namesake]['controlled']]);
    }

    public function test_CAT_2_app_role_cannot_write_regulatory_fields(): void
    {
        $concept = $this->makeConcept();
        $this->assertSame(0, $this->classify($this->filled([$concept, self::CONTROLLED]))[0]);
        $this->makeProduct('Panadol');

        foreach ([
            "update concept_classifications set capture_level = 'none', controlled = false",
            'delete from concept_classifications',
            'update rule_versions set in_force_from = null',
            "update concepts set ingredients = 'x'",
            'update products set concept_id = null',
            'select * from concept_classification_history',
        ] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("The application role ran: {$sql}");
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->getCode(), $sql);
            }
        }
    }
}
