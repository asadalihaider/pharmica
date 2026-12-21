<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Linking;
use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Support\OperatorStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Records which catalog product a provisional item is and closes its queue row (CAT-3; Q-215).
 * Posted sales and suspense stock do not change.
 */
final class LinkProvisional extends Command
{
    use RunsAsStaff;

    protected $signature = 'catalog:link-provisional
        {row : catalog_link_queue.id of a provisional item}
        {product : products.id it is}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Close a provisional item in the linking queue with the catalog product it is';

    public function handle(Linking $linking, OperatorStaff $operator): int
    {
        return $this->asStaff('catalog_link_provisional', null, function () use ($linking, $operator): int {
            try {
                $linking->linkProvisional((int) $this->argument('row'), (int) $this->argument('product'), (int) $operator->staffUserId());
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Row {$this->argument('row')} linked to product {$this->argument('product')}.");

            return self::SUCCESS;
        });
    }
}
