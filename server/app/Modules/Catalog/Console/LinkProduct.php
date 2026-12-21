<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Linking;
use App\Modules\Support\Console\RunsAsStaff;
use App\Modules\Support\OperatorStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Links a catalog product to a medicine concept and closes its queue row (CAT-3; Q-211). */
final class LinkProduct extends Command
{
    use RunsAsStaff;

    protected $signature = 'catalog:link
        {product : products.id}
        {concept : concepts.id}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Link a catalog product to a medicine concept';

    public function handle(Linking $linking, OperatorStaff $operator): int
    {
        return $this->asStaff('catalog_link', null, function () use ($linking, $operator): int {
            try {
                $linking->link((int) $this->argument('product'), (int) $this->argument('concept'), (int) $operator->staffUserId());
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Product {$this->argument('product')} linked to concept {$this->argument('concept')}.");

            return self::SUCCESS;
        });
    }
}
