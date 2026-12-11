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
 * line as a PHP method in a *Test.php file, as the title of a TypeScript
 * it()/test() call in a *.test.ts(x) file, or as a Rust fn directly under a #[test]
 * attribute in a *.rs file (the shell's tests), unless marked #[ignore] or inside a block
 * comment. Text in strings, comments or helpers does not count.
 */
final class RuleRegistry
{
    public const STATUSES = ['required', 'manual', 'not_yet'];

    private const RULE_LINE = '/^- \*\*([A-Z]{2,4}-\d+)\b/m';

    private const ENTRY = '/^([A-Z]{2,4}-\d+):\s*(required|manual|not_yet)\s*(#.*)?$/';

    private const PHP_TEST = '/^[ \t]*(?:public[ \t]+)?function[ \t]+test_([A-Z]{2,4})_(\d+)_\w+[ \t]*\(/m';

    private const TS_TEST = '/^[ \t]*(?:it|test)\([ \t]*[\'"`]test_([A-Z]{2,4})_(\d+)_/m';

    /** A fn under a run of attribute lines; the attributes are checked in rustTestIds(). */
    private const RUST_TEST = '/^[ \t]*((?:#\[[^\n]*\][ \t]*\r?\n[ \t]*)+)(?:pub(?:\([^)\n]*\))?[ \t]+)?(?:async[ \t]+)?fn[ \t]+test_([A-Z]{2,4})_(\d+)_\w+[ \t]*\(/m';

    private const RUST_TEST_ATTRIBUTE = '/#\[(?:\w+::)*test\]/';

    private const RUST_IGNORE_ATTRIBUTE = '/#\[[ \t]*ignore\b/';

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
            ->name(['*Test.php', '*.test.ts', '*.test.tsx', '*.rs'])
            ->exclude(['vendor', 'node_modules', 'target', 'dist']);

        $ids = [];

        foreach ($finder as $file) {
            if ($file->getExtension() === 'rs') {
                array_push($ids, ...self::rustTestIds($file->getContents()));

                continue;
            }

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
     * Rule IDs of the Rust tests in a source file: a fn test_<FAMILY>_<N>_... under a #[test]
     * attribute, not marked #[ignore] and not inside a block comment.
     *
     * @return list<string>
     */
    private static function rustTestIds(string $source): array
    {
        preg_match_all(self::RUST_TEST, self::blankRustBlockComments($source), $m, PREG_SET_ORDER);

        $ids = [];

        foreach ($m as $match) {
            if (preg_match(self::RUST_TEST_ATTRIBUTE, $match[1]) && ! preg_match(self::RUST_IGNORE_ATTRIBUTE, $match[1])) {
                $ids[] = "{$match[2]}-{$match[3]}";
            }
        }

        return $ids;
    }

    /**
     * The source with every (possibly nested) block comment blanked to spaces, keeping line
     * breaks. String, raw string and char literals and line comments are skipped over so a
     * slash-star inside them does not open a comment.
     */
    private static function blankRustBlockComments(string $source): string
    {
        $out = $source;
        $length = strlen($source);
        $i = 0;

        while ($i < $length) {
            $c = $source[$i];
            $next = $source[$i + 1] ?? '';

            if ($c === '/' && $next === '/') {
                $end = strpos($source, "\n", $i);
                $i = $end === false ? $length : $end;
            } elseif ($c === '/' && $next === '*') {
                $start = $i;
                $depth = 0;

                while ($i < $length) {
                    if ($source[$i] === '/' && ($source[$i + 1] ?? '') === '*') {
                        $depth++;
                        $i += 2;
                    } elseif ($source[$i] === '*' && ($source[$i + 1] ?? '') === '/') {
                        $depth--;
                        $i += 2;

                        if ($depth === 0) {
                            break;
                        }
                    } else {
                        $i++;
                    }
                }

                for ($j = $start; $j < $i && $j < $length; $j++) {
                    if ($out[$j] !== "\n" && $out[$j] !== "\r") {
                        $out[$j] = ' ';
                    }
                }
            } elseif (preg_match('/\Gb?r(#*)"/', $source, $raw, 0, $i) && ($i === 0 || ! preg_match('/\w/', $source[$i - 1]))) {
                $close = '"'.$raw[1];
                $end = strpos($source, $close, $i + strlen($raw[0]));
                $i = $end === false ? $length : $end + strlen($close);
            } elseif ($c === '"') {
                $i++;

                while ($i < $length && $source[$i] !== '"') {
                    $i += $source[$i] === '\\' ? 2 : 1;
                }

                $i++;
            } elseif ($c === "'" && preg_match('/\G\'(?:\\\\[^\']*|[^\\\\\'\n])\'/', $source, $char, 0, $i)) {
                $i += strlen($char[0]);
            } else {
                $i++;
            }
        }

        return $out;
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
