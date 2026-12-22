<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Classification;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Writes the pharmacist's classification worksheet (CAT-2, RX-2; Q-228). Never overwrites a file. */
final class WriteWorksheet extends Command
{
    use RunsAsStaff;

    protected $signature = 'concepts:worksheet
        {file : The CSV to write; it must not exist yet}
        {--rule-version='.Classification::DEFAULT_RULE_VERSION.' : PB_DR_2007 or PB_DRAFT_2026}
        {--all : Include classified concepts with their current answers, for corrections}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Write the worksheet a pharmacist fills in to classify medicine concepts';

    public function handle(Classification $classification): int
    {
        return $this->asStaff('concepts_worksheet', null, function () use ($classification): int {
            $file = (string) $this->argument('file');

            try {
                $worksheet = $classification->worksheet((string) $this->option('rule-version'), (bool) $this->option('all'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            // "x" fails when the file exists: it may hold the pharmacist's answers.
            $handle = @fopen($file, 'x');
            if ($handle === false) {
                $this->error("Cannot create {$file}: it already exists or the folder is not writable.");

                return self::FAILURE;
            }
            $written = fwrite($handle, $worksheet['csv']);
            fclose($handle);
            if ($written !== strlen($worksheet['csv'])) {
                $this->error("Could not write all of {$file}.");

                return self::FAILURE;
            }

            $this->info("{$worksheet['concepts']} concepts written to {$file}.");

            return self::SUCCESS;
        });
    }
}
