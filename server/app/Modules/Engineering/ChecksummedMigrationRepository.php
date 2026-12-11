<?php

namespace App\Modules\Engineering;

use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use LogicException;

/** The migrations table, with the checksum of each migration file as it ran (ENG-5, Q-032). */
final class ChecksummedMigrationRepository extends DatabaseMigrationRepository
{
    /** @var array<string, string> migration name => sha256 of the files about to run */
    private array $checksums = [];

    /** @param array<string, string> $checksums */
    public function setChecksums(array $checksums): void
    {
        $this->checksums = $checksums;
    }

    /** @return array<string, string> migration name => sha256 recorded when it ran */
    public function getChecksums(): array
    {
        return $this->table()->pluck('checksum', 'migration')->all();
    }

    public function log($file, $batch)
    {
        $checksum = $this->checksums[$file] ?? throw new LogicException("No checksum computed for migration {$file}.");

        $this->table()->insert(['migration' => $file, 'batch' => $batch, 'checksum' => $checksum]);
    }

    public function createRepository()
    {
        $this->getConnection()->getSchemaBuilder()->create($this->table, function ($table) {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
            $table->char('checksum', 64);
        });
    }
}
