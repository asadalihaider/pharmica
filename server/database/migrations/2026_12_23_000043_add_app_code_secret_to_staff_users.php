<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 23 (core-tables.md section 19f `staff_users`): the authenticator-app secret of a Netrex
 * staff member, encrypted by the application (PRM-4, Q-254). Null until they set it up. The
 * application role reads it through its table-level SELECT and cannot write it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE staff_users ADD COLUMN app_code_secret text');
    }
};
