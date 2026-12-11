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

    /** A throwaway repository: two rule files, a registry and a test tree. */
    private function fixtureRepo(string $registry, array $tests): string
    {
        $this->tmp = sys_get_temp_dir().'/rule-registry-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->tmp.'/docs/rules', 0755, true);
        File::makeDirectory($this->tmp.'/server/tests', 0755, true);

        File::put($this->tmp.'/docs/rules/abc.md', "# ABC\n\n- **ABC-1 One:** text.\n- **ABC-2 Two:** text.\n");
        File::put($this->tmp.'/docs/rules/xyz.md', "# XYZ\n\n- **XYZ-10 Ten:** text.\n");
        File::put($this->tmp.'/docs/rules/registry.yml', $registry);

        foreach ($tests as $name => $body) {
            File::put($this->tmp.'/server/tests/'.$name, $body);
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
            "ABC-1: required\nABC-2: required\nXYZ-10: not_yet\n",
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
}
