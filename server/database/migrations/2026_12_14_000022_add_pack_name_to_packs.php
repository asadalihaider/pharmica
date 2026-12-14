<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 10, pack names (CAT-1, Q-147; core-tables.md packs): the catalogue name of a pack
 * ("Strip", "Box", "Bottle"), filled by catalog:import from the CSV; null shows "Pack of N" on the
 * counter. Sent in /sync/state PackItem.pack_name.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE packs ADD COLUMN pack_name text;');
    }
};
