<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Classification;
use App\Modules\Catalog\Exceptions\WorksheetRefused;
use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Support\OperatorStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Imports the worksheet a pharmacist filled in and signed, whole or not at all (CAT-2; Q-229). */
final class ClassifyConcepts extends Command
{
    use RunsAsStaff;

    protected $signature = 'concepts:classify
        {file : The filled worksheet from concepts:worksheet}
        {--verified-by= : The pharmacist who signed it, with their registration number}
        {--verified-on= : The day they signed, YYYY-MM-DD}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = "Import a pharmacist's signed classification worksheet";

    public function handle(Classification $classification, OperatorStaff $operator): int
    {
        return $this->asStaff('concepts_classify', null, function () use ($classification, $operator): int {
            $file = (string) $this->argument('file');
            if (! is_file($file) || ! is_readable($file)) {
                $this->error("No readable file at {$file}.");

                return self::FAILURE;
            }

            try {
                $result = $classification->import(
                    (string) file_get_contents($file),
                    (string) $this->option('verified-by'),
                    (string) $this->option('verified-on'),
                    (int) $operator->staffUserId(),
                );
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            } catch (WorksheetRefused $e) {
                foreach ($e->lines as $line => $reason) {
                    $this->warn("line {$line}: {$reason}");
                }
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("{$result->classified} classified, {$result->unchanged} unchanged, {$result->blank} left blank.");

            return self::SUCCESS;
        });
    }
}
