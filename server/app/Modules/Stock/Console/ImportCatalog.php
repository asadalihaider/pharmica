<?php

namespace App\Modules\Stock\Console;

use App\Modules\Stock\CatalogImport;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Imports products and packs into the global catalog from a UTF-8 CSV, by GTIN, unlinked (STK-7,
 * CAT-3; Q-113, Q-118). An operator command run as the owner role. Bad lines are reported as
 * "line N" and not imported; the other lines are.
 */
final class ImportCatalog extends Command
{
    use RunsAsStaff;

    protected $signature = 'catalog:import
        {file : CSV with the header '.CatalogImport::HEADER.', optionally followed by ,pack_name}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Import products and packs into the global catalog by GTIN, as the owner role';

    public function handle(CatalogImport $import): int
    {
        $file = (string) $this->argument('file');

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("No readable file at {$file}.");

            return self::FAILURE;
        }

        return $this->asStaff('catalog_import', null, fn (): int => $this->import($import, $file));
    }

    private function import(CatalogImport $import, string $file): int
    {
        try {
            $result = $import->import((string) file_get_contents($file));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result->rejected as $line => $reason) {
            $this->warn("line {$line}: {$reason}; not imported");
        }

        $this->info(sprintf(
            'Added %d packs (%d new products); skipped %d lines whose GTIN is already in the catalog; %d bad lines.',
            $result->packs, $result->products, $result->skipped, count($result->rejected),
        ));

        return self::SUCCESS;
    }
}
