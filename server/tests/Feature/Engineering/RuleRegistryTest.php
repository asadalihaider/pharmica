<?php

namespace Tests\Feature\Engineering;

use App\Modules\Engineering\RuleRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RuleRegistryTest extends TestCase
{
    private ?string $tmp = null;

    protected function tearDown(): void
    {
        if ($this->tmp !== null) {
            File::deleteDirectory($this->tmp);
        }

        parent::tearDown();
    }

    /** A throwaway repository: two rule files, a registry, a server test tree and a POS tree. */
    private function fixtureRepo(string $registry, array $tests, array $posFiles = []): string
    {
        $this->tmp = sys_get_temp_dir().'/rule-registry-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->tmp.'/docs/rules', 0755, true);
        File::makeDirectory($this->tmp.'/server/tests', 0755, true);

        File::put($this->tmp.'/docs/rules/abc.md', "# ABC\n\n- **ABC-1 One:** text.\n- **ABC-2 Two:** text.\n");
        File::put($this->tmp.'/docs/rules/xyz.md', "# XYZ\n\n- **XYZ-10 Ten:** text.\n");
        File::put($this->tmp.'/docs/rules/registry.yml', $registry);
        // Slices named in the "#" column of slices.md's tables, and the deferred list (Q-192).
        File::put($this->tmp.'/docs/slices.md', "# Slices\n\n| # | Slice | Rules |\n|---|---|---|\n| 9 | Screens | ABC |\n\n"
            ."| Order | # | Slice | Rules |\n|---|---|---|---|\n| 1 | 22a | Batches | XYZ |\n| 2 | 16 | Server | XYZ |\n");
        File::put($this->tmp.'/docs/deferred.md', "# Deferred\n\n## Later\n- Warm standby, replication failover, fencing\n- Self-signup\n");

        foreach ($tests as $name => $body) {
            File::put($this->tmp.'/server/tests/'.$name, $body);
        }

        foreach ($posFiles as $path => $body) {
            File::ensureDirectoryExists(dirname($this->tmp.'/pos/'.$path));
            File::put($this->tmp.'/pos/'.$path, $body);
        }

        return $this->tmp;
    }

    public function test_ENG_1_every_required_rule_has_a_test(): void
    {
        $registry = RuleRegistry::forRepository(base_path('..'));

        $this->assertContains('required', $registry->statuses());
        $this->assertSame([], $registry->requiredWithoutTests());
        $this->assertSame(0, Artisan::call('rules:check'));
    }

    public function test_ENG_1_checker_fails_when_a_required_rule_has_no_test(): void
    {
        $root = $this->fixtureRepo(
            "ABC-1: required\nABC-2: required\nXYZ-10: not_yet # slice 9\n",
            [
                'AbcTest.php' => "<?php\nfunction test_ABC_1_does_the_thing() {}\n// test_ABC_2_only_in_a_comment is not a test\n",
                'OtherTest.php' => "<?php\nfunction test_ABC_20_is_not_abc_2() {}\nfunction test_XYZ_10_exists() {}\n\$s = 'function test_ABC_2_in_a_string() {}';\n",
                'Helper.php' => "<?php\nfunction test_ABC_2_in_a_helper_not_a_test_file() {}\n",
            ],
        );

        $registry = RuleRegistry::forRepository($root);
        $this->assertSame(['ABC-2'], $registry->requiredWithoutTests());

        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
        $this->assertStringContainsString('ABC-2', Artisan::output());

        File::put($root.'/server/tests/Abc2Test.php', "<?php\nclass T\n{\n    public function test_ABC_2_now_tested(): void {}\n}\n");
        $this->assertSame([], RuleRegistry::forRepository($root)->requiredWithoutTests());
        $this->assertSame(0, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_registry_lists_every_rule_in_docs_rules(): void
    {
        $registry = RuleRegistry::forRepository(base_path('..'));

        $this->assertContains('TEN-1', $registry->ruleIds());
        $this->assertContains('STK-10', $registry->ruleIds());
        $this->assertSame([], $registry->unregistered(), 'Rules in docs/rules missing from registry.yml.');
        $this->assertSame([], $registry->unknown(), 'registry.yml lists rules that are not in docs/rules.');

        $root = $this->fixtureRepo("ABC-1: required\nNOPE-1: manual\nXYZ-10: maybe\n", []);
        $fixture = RuleRegistry::forRepository($root);
        $this->assertSame(['ABC-2', 'XYZ-10'], $fixture->unregistered()); // an invalid status does not count
        $this->assertSame(['NOPE-1'], $fixture->unknown());
        $this->assertSame(['registry.yml line 3: invalid entry "XYZ-10: maybe"'], $fixture->errors());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
    }

    /** A fixture whose only test of ABC-2 is the given Rust source; ABC-1 has a real Rust test. */
    private function rustFixture(string $abc2Source): string
    {
        return $this->fixtureRepo(
            "ABC-1: required\nABC-2: required\nXYZ-10: not_yet # slice 9\n",
            [],
            [
                'src-tauri/tests/abc1.rs' => "#[test]\nfn test_ABC_1_counted() {\n    assert_eq!(1, 1);\n}\n",
                'src-tauri/tests/abc2.rs' => $abc2Source,
            ],
        );
    }

    public function test_ENG_1_checker_counts_rust_tests(): void
    {
        $root = $this->fixtureRepo(
            "ABC-1: required\nABC-2: required\nXYZ-10: required\n",
            [],
            [
                'src-tauri/tests/abc.rs' => "use std::fs;\n\n#[test]\nfn test_ABC_1_does_the_thing() {\n    assert!(true);\n}\n",
                'src-tauri/src/xyz.rs' => "#[cfg(test)]\nmod tests {\n    #[test]\n    fn test_XYZ_10_inline_unit_test() {}\n}\n",
            ],
        );

        $registry = RuleRegistry::forRepository($root);
        $this->assertContains('ABC-1', $registry->testedRuleIds());
        $this->assertContains('XYZ-10', $registry->testedRuleIds());
        $this->assertSame(['ABC-2'], $registry->requiredWithoutTests());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
        $this->assertStringContainsString('ABC-2', Artisan::output());

        File::put($root.'/pos/src-tauri/tests/abc2.rs', "#[test]\nfn test_ABC_2_now_tested() {}\n");
        $this->assertSame([], RuleRegistry::forRepository($root)->requiredWithoutTests());
        $this->assertSame(0, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_checker_ignores_rust_names_in_line_comments_and_helpers(): void
    {
        $root = $this->rustFixture(
            "// test_ABC_2_only_in_a_comment is not a test\n"
            ."// #[test]\n"
            ."// fn test_ABC_2_commented_out() {}\n"
            ."/// fn test_ABC_2_in_a_doc_comment() {}\n"
            ."fn test_ABC_2_helper_without_test_attribute() {}\n"
            ."\n"
            ."#[test]\n"
            ."fn calls_the_helper() {\n"
            ."    test_ABC_2_helper_without_test_attribute();\n"
            ."}\n",
        );

        $registry = RuleRegistry::forRepository($root);
        $this->assertSame(['ABC-1'], $registry->testedRuleIds());
        $this->assertSame(['ABC-2'], $registry->requiredWithoutTests());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_checker_ignores_rust_tests_in_block_comments(): void
    {
        $root = $this->rustFixture(
            "/*\n"
            ."#[test]\n"
            ."fn test_ABC_2_inside_a_block_comment() {}\n"
            ."*/\n"
            ."\n"
            ."/* disabled:\n"
            ."    #[test]\n"
            ."    fn test_ABC_2_indented_inside_a_block_comment() {\n"
            ."        assert!(false);\n"
            ."    }\n"
            ."*/\n",
        );

        $registry = RuleRegistry::forRepository($root);
        $this->assertSame(['ABC-1'], $registry->testedRuleIds());
        $this->assertSame(['ABC-2'], $registry->requiredWithoutTests());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_checker_ignores_ignored_rust_tests(): void
    {
        $root = $this->rustFixture(
            "#[test]\n"
            ."#[ignore]\n"
            ."fn test_ABC_2_ignored_after_test() {}\n"
            ."\n"
            ."#[ignore = \"needs a printer\"]\n"
            ."#[test]\n"
            ."fn test_ABC_2_ignored_before_test() {}\n",
        );

        $registry = RuleRegistry::forRepository($root);
        $this->assertSame(['ABC-1'], $registry->testedRuleIds());
        $this->assertSame(['ABC-2'], $registry->requiredWithoutTests());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_not_yet_rule_without_slice_fails(): void
    {
        $root = $this->fixtureRepo("ABC-1: required\nABC-2: not_yet\nXYZ-10: not_yet # needs a pharmacist\n", ['AbcTest.php' => "<?php\nfunction test_ABC_1_x() {}\n"]);

        $this->assertSame(['ABC-2', 'XYZ-10'], RuleRegistry::forRepository($root)->unplanned());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
        $output = Artisan::output();
        $this->assertStringContainsString('ABC-2 is not_yet but names no slice', $output);
        $this->assertStringContainsString('XYZ-10 is not_yet but names no slice', $output);

        File::put($root.'/docs/rules/registry.yml', "ABC-1: required\nABC-2: not_yet # slice 22a\nXYZ-10: not_yet # slice 9\n");
        $this->assertSame([], RuleRegistry::forRepository($root)->unplanned());
        $this->assertSame(0, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_not_yet_rule_naming_unknown_slice_fails(): void
    {
        // Slice 22 is not in slices.md (22a is); "1" is an Order cell, not a slice.
        foreach (['22', '1', '99'] as $slice) {
            $root = $this->fixtureRepo("ABC-1: required\nABC-2: not_yet # slice {$slice}\nXYZ-10: not_yet # slice 16\n", ['AbcTest.php' => "<?php\nfunction test_ABC_1_x() {}\n"]);

            $this->assertSame(['ABC-2'], RuleRegistry::forRepository($root)->unplanned(), "slice {$slice}");
            $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
            $this->assertStringContainsString("ABC-2 names slice {$slice}, which is not in docs/slices.md", Artisan::output());
            File::deleteDirectory($root);
        }
    }

    public function test_ENG_1_deferred_status_only_for_deferred_rules(): void
    {
        $root = $this->fixtureRepo(
            "ABC-1: required\nABC-2: deferred # Warm standby, replication failover, fencing\nXYZ-10: deferred # Hard-block QP mode\n",
            ['AbcTest.php' => "<?php\nfunction test_ABC_1_x() {}\n"],
        );

        $registry = RuleRegistry::forRepository($root);
        $this->assertSame('deferred', $registry->statuses()['ABC-2']);
        $this->assertSame(['XYZ-10'], $registry->unplanned());
        $this->assertSame(1, Artisan::call('rules:check', ['--root' => $root]));
        $this->assertStringContainsString('XYZ-10 is deferred but names no item of docs/deferred.md', Artisan::output());

        File::put($root.'/docs/rules/registry.yml', "ABC-1: required\nABC-2: deferred # Warm standby, replication failover, fencing\nXYZ-10: deferred # Self-signup\n");
        $this->assertSame(0, Artisan::call('rules:check', ['--root' => $root]));
    }

    public function test_ENG_1_repository_registry_passes(): void
    {
        $registry = RuleRegistry::forRepository(base_path('..'));

        $this->assertSame([], $registry->errors());
        $this->assertSame([], $registry->unplanned(), 'every not_yet rule names a slice, every deferred one a deferred.md item');
        foreach (['TXN-3', 'TXN-4', 'STK-4', 'STK-5', 'STK-8', 'STK-9', 'ACC-3', 'RET-4'] as $id) {
            $this->assertSame('required', $registry->statuses()[$id], $id);
        }
        foreach (['RX-3', 'REC-6', 'ACC-6'] as $id) {
            $this->assertSame('deferred', $registry->statuses()[$id], $id);
        }
        $this->assertSame(0, Artisan::call('rules:check'));
    }
}
