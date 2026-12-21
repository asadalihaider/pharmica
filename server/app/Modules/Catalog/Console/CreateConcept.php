<?php

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Linking;
use App\Modules\Support\Console\RunsAsStaff;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Adds a medicine concept for linking products to (CAT-1, CAT-3; Q-211). An operator command. */
final class CreateConcept extends Command
{
    use RunsAsStaff;

    protected $signature = 'concepts:create
        {ingredients : Active ingredients, for example "amoxicillin, clavulanic acid"}
        {strength : For example "500mg/125mg"}
        {form : For example "tablet"}
        {--staff= : Email of the Netrex staff member running this (Q-193)}';

    protected $description = 'Add a medicine concept (unverified until slice 19) to link products to';

    public function handle(Linking $linking): int
    {
        return $this->asStaff('concepts_create', null, function () use ($linking): int {
            try {
                $id = $linking->createConcept((string) $this->argument('ingredients'), (string) $this->argument('strength'), (string) $this->argument('form'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Concept {$id} added.");

            return self::SUCCESS;
        });
    }
}
