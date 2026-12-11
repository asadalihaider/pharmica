<?php

namespace App\Modules\Engineering;

use App\Modules\Engineering\Exceptions\MigrationChecksumMismatch;
use Illuminate\Database\Migrations\Migrator;

/**
 * Refuses to migrate when an applied migration's file has changed or is gone, and
 * records each file's checksum as it runs (ENG-5, Q-032).
 */
final class ChecksummedMigrator extends Migrator
{
    public function run($paths = [], array $options = [])
    {
        $checksums = array_map(fn (string $path) => hash_file('sha256', $path), $this->getMigrationFiles($paths));

        /** @var ChecksummedMigrationRepository $repository */
        $repository = $this->repository;

        if ($repository->repositoryExists()) {
            $problems = [];

            foreach ($repository->getChecksums() as $name => $applied) {
                if (! isset($checksums[$name])) {
                    $problems[] = "{$name} was applied but its file is missing";
                } elseif (! hash_equals($applied, $checksums[$name])) {
                    $problems[] = "{$name} has changed since it was applied";
                }
            }

            if ($problems !== []) {
                throw new MigrationChecksumMismatch('Migrations are forward-repair only: '.implode('; ', $problems));
            }
        }

        $repository->setChecksums($checksums);

        return parent::run($paths, $options);
    }
}
