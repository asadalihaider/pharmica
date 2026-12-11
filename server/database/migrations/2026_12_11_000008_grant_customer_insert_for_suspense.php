<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Posting gets or creates the tenant's suspense customer inside the posting transaction
 * (TXN-1, Q-046), so the application role may insert customers. Row-level security still
 * limits it to the tenant in context.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('GRANT INSERT ON customers TO pharmica_app;');
    }
};
