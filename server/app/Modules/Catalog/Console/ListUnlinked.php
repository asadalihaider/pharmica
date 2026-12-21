<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Linking;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;

/**
 * A store's activated products not yet linked. Before the store's first sale it must print none
 * (CAT-3, Q-216; the pilot gate in slices.md).
 */
final class ListUnlinked extends Command
{
    use RunsAsStaff;

    protected $signature = 'catalog:unlinked
        {--tenant= : The store\'s slug}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = "List a store's active products not yet linked to a medicine concept";

    public function handle(Linking $linking): int
    {
        $tenantId = $linking->tenantId((string) $this->option('tenant'));

        if ($tenantId === null) {
            $this->error("No store with the slug '{$this->option('tenant')}'.");

            return self::FAILURE;
        }

        return $this->asStaff('catalog_unlinked', $tenantId, function () use ($linking, $tenantId): int {
            $rows = $linking->unlinked($tenantId);

            if ($rows === []) {
                $this->info('No active products are unlinked.');

                return self::SUCCESS;
            }

            $this->table(
                ['Product', 'Brand', 'Manufacturer', 'Branches'],
                array_map(fn ($r) => [$r->product_id, $r->brand_name, $r->manufacturer, $r->branches], $rows),
            );
            $this->warn(count($rows).' active products are not yet linked.');

            return self::SUCCESS;
        });
    }
}
