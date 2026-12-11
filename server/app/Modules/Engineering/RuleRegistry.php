<?php

namespace App\Modules\Engineering;

use Symfony\Component\Finder\Finder;

/**
 * The rules registry (ENG-1, Q-031). docs/rules/registry.yml lists every rule ID with
 * a status: required (must have a test named after it), manual (proven by sign-off,
 * hardware runs or drills) or not_yet (its slice is not built). Each slice flips its
 * in-scope rules to required.
 *
 * A test counts when its name is test_<FAMILY>_<N>_..., declared at the start of a
 * line as a PHP method in a *Test.php file, or as the title of a TypeScript
 * it()/test() call in a *.test.ts(x) file. Text in strings or helpers does not count.
 */
final class RuleRegistry
{
    public const STATUSES = ['required', 'manual', 'not_yet'];

    private const RULE_LINE = '/^- \*\*([A-Z]{2,4}-\d+)\b/m';

    private const ENTRY = '/^([A-Z]{2,4}-\d+):\s*(required|manual|not_yet)\s*(#.*)?$/';

    private const PHP_TEST = '/^[ \t]*(?:public[ \t]+)?function[ \t]+test_([A-Z]{2,4})_(\d+)_\w+[ \t]*\(/m';

    private const TS_TEST = '/^[ \t]*(?:it|test)\([ \t]*[\'"`]test_([A-Z]{2,4})_(\d+)_/m';

    /** @var array<string, string> */
    private array $statuses = [];

    /** @var list<string> */
    private array $errors = [];

    /** @param list<string> $testRoots */
    public function __construct(
        private readonly string $rulesDir,
        private readonly string $registryFile,
        private readonly array $testRoots,
    ) {
        $this->parseRegistry();
    }

    public static function forRepository(string $root): self
    {
        $root = rtrim($root, '/');

        return new self("{$root}/docs/rules", "{$root}/docs/rules/registry.yml", ["{$root}/server/tests", "{$root}/pos"]);
    }

    /** @return list<string> every rule ID defined in docs/rules/*.md */
    public function ruleIds(): array
    {
        $ids = [];

        foreach (Finder::create()->files()->in($this->rulesDir)->name('*.md') as $file) {
            preg_match_all(self::RULE_LINE, $file->getContents(), $m);
            array_push($ids, ...$m[1]);
        }

        return $this->sorted($ids);
    }

    /** @return array<string, string> rule ID => status */
    public function statuses(): array
    {
        return $this->statuses;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return list<string> rules in docs/rules with no valid registry entry */
    public function unregistered(): array
    {
        return $this->sorted(array_diff($this->ruleIds(), array_keys($this->statuses)));
    }

    /** @return list<string> registry entries for rules that docs/rules does not define */
    public function unknown(): array
    {
        return $this->sorted(array_diff(array_keys($this->statuses), $this->ruleIds()));
    }

    /** @return list<string> rule IDs that have at least one test named after them */
    public function testedRuleIds(): array
    {
        $roots = array_values(array_filter($this->testRoots, 'is_dir'));

        if ($roots === []) {
            return [];
        }

        $finder = Finder::create()->files()->in($roots)
            ->name(['*Test.php', '*.test.ts', '*.test.tsx'])
            ->exclude(['vendor', 'node_modules', 'target', 'dist']);

        $ids = [];

        foreach ($finder as $file) {
            $pattern = $file->getExtension() === 'php' ? self::PHP_TEST : self::TS_TEST;
            preg_match_all($pattern, $file->getContents(), $m, PREG_SET_ORDER);

            foreach ($m as $match) {
                $ids[] = "{$match[1]}-{$match[2]}";
            }
        }

        return $this->sorted($ids);
    }

    /** @return list<string> required rules without a test: CI fails on these */
    public function requiredWithoutTests(): array
    {
        $required = array_keys(array_filter($this->statuses, fn (string $s) => $s === 'required'));

        return $this->sorted(array_diff($required, $this->testedRuleIds()));
    }

    private function parseRegistry(): void
    {
        if (! is_file($this->registryFile)) {
            $this->errors[] = 'registry.yml not found';

            return;
        }

        foreach (file($this->registryFile, FILE_IGNORE_NEW_LINES) as $i => $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $number = $i + 1;

            if (! preg_match(self::ENTRY, $trimmed, $m)) {
                $this->errors[] = "registry.yml line {$number}: invalid entry \"{$trimmed}\"";

                continue;
            }

            if (isset($this->statuses[$m[1]])) {
                $this->errors[] = "registry.yml line {$number}: duplicate entry for {$m[1]}";

                continue;
            }

            $this->statuses[$m[1]] = $m[2];
        }
    }

    /**
     * @param  array<string>  $ids
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        natsort($ids);

        return array_values($ids);
    }
}
