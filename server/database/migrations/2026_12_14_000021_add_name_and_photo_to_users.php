<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 10, own name and photo (PRM-1, Q-131, Q-150; core-tables.md users): users.name, the
 * display name (null until the user sets one; /sync/state `cashiers` sends the email until then),
 * and users.photo, a square JPEG or PNG of at most 200 KB stored as sent. A user changes both
 * from the POS with their PIN (POST /users/profile), so the application role may update them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD COLUMN name text
                CONSTRAINT users_name_length CHECK (char_length(name) BETWEEN 1 AND 80);
            ALTER TABLE users ADD COLUMN photo bytea
                CONSTRAINT users_photo_size CHECK (octet_length(photo) <= 204800);

            GRANT UPDATE (name, photo) ON users TO pharmica_app;
        SQL);
    }
};
