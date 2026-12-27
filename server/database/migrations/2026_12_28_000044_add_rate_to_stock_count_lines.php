<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The rate a first count valued its units at (core-tables.md `stock_count_lines`; STK-7, ACC-2,
 * Q-265), so the nightly replay can work a count of 0 out again. Null for a later count and for
 * lines from before this change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_count_lines
                ADD COLUMN rate_amount_paisa bigint,
                ADD COLUMN rate_units bigint CHECK (rate_units > 0),
                ADD CONSTRAINT stock_count_lines_rate_pair CHECK ((rate_amount_paisa IS NULL) = (rate_units IS NULL));
            SQL);
    }
};
