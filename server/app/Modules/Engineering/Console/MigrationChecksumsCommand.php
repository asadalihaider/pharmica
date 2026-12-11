<?php

namespace App\Modules\Engineering\Console;

use App\Modules\Engineering\MigrationChecksums;
use Illuminate\Console\Command;
use RuntimeException;

/** Checks or extends the committed migration checksum manifest (ENG-5). */
final class MigrationChecksumsCommand extends Command
{
    protected $signature = 'migrations:checksums
        {--check : Fail if the manifest and the migration files disagree}
        {--write : Append new migrations to the manifest (never changes existing entries)}
        {--path= : Migrations directory (default: database/migrations)}
        {--manifest= : Manifest file (default: database/migrations.sha256)}';

    protected $description = 'Check or extend the migration checksum manifest';

    public function handle(): int
    {
        if ($this->option('check') === $this->option('write')) {
            $this->error('Pass exactly one of --check or --write.');

            return self::INVALID;
        }

        $checksums = new MigrationChecksums(
            $this->option('path') ?: database_path('migrations'),
            $this->option('manifest') ?: database_path('migrations.sha256'),
        );

        if ($this->option('write')) {
            try {
                $added = $checksums->appendNew();
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info($added === [] ? 'Manifest already up to date.' : 'Added: '.implode(', ', $added));

            return self::SUCCESS;
        }

        $problems = $checksums->problems();

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info('Migration checksums match the manifest.');

        return self::SUCCESS;
    }
}
