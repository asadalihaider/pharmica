<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Linking;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;

/** The open linking queue, oldest first, times in Asia/Karachi (CAT-3; Q-213). */
final class ShowQueue extends Command
{
    use RunsAsStaff;

    protected $signature = 'catalog:queue {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'List the catalog linking queue, oldest first';

    public function handle(Linking $linking): int
    {
        return $this->asStaff('catalog_queue', null, function () use ($linking): int {
            $rows = $linking->queue();

            if ($rows === []) {
                $this->info('The linking queue is empty.');

                return self::SUCCESS;
            }

            $this->table(
                ['Row', 'Kind', 'Source', 'Item', 'Store', 'Requested', 'Due'],
                array_map(fn ($r) => [$r->id, $r->kind, $r->source, $r->item, $r->store ?? '', $r->requested_at, $r->due_at], $rows),
            );

            return self::SUCCESS;
        });
    }
}
