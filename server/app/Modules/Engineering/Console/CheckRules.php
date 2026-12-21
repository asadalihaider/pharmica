<?php

namespace App\Modules\Engineering\Console;

use App\Modules\Engineering\RuleRegistry;
use Illuminate\Console\Command;

/** CI check: every required rule has a test named after it (ENG-1). */
final class CheckRules extends Command
{
    protected $signature = 'rules:check {--root= : Repository root (default: the parent of the server directory)}';

    protected $description = 'Fail if a required rule in docs/rules/registry.yml has no test named after it, or a not_yet or deferred rule is unplanned';

    public function handle(): int
    {
        $registry = RuleRegistry::forRepository($this->option('root') ?: base_path('..'));

        $failures = [
            ...$registry->errors(),
            ...array_map(fn ($id) => "{$id} is in docs/rules but not in registry.yml", $registry->unregistered()),
            ...array_map(fn ($id) => "{$id} is in registry.yml but not in docs/rules", $registry->unknown()),
            ...array_map(fn ($id) => "{$id} is required but has no test named test_".str_replace('-', '_', $id).'_...', $registry->requiredWithoutTests()),
            ...array_values($registry->planningProblems()),
        ];

        foreach ($failures as $failure) {
            $this->error($failure);
        }

        if ($failures !== []) {
            return self::FAILURE;
        }

        $required = count(array_filter($registry->statuses(), fn ($s) => $s === 'required'));
        $this->info("All {$required} required rules have tests.");

        return self::SUCCESS;
    }
}
