<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 8, store setup (TEN-2, SYN-7, STK-3, STK-7; core-tables.md users as amended for slice 8,
 * tenants and tenant_products; Q-110, Q-111, Q-121): users.disabled_at, and the grants the back-office user and store screens
 * need. The application role creates users of its own tenant and changes their role, password, PIN
 * and disabled time; on tenants it changes only the tax profile; on tenant_products it may set
 * activated_at, so a product first received on an invoice can be activated (STK-7, Q-121). Tenants, paid_through_date and the
 * global catalog stay with the operator commands run as the owner role (Q-109, Q-110, Q-113).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Q-111: a disabled user cannot log in and has pin_hash cleared.
            ALTER TABLE users ADD COLUMN disabled_at timestamptz;

            -- Row-level security (tenant_isolation, WITH CHECK) keeps both to the tenant in context.
            GRANT INSERT ON users TO pharmica_app;
            GRANT UPDATE (role, password_hash, pin_hash, disabled_at) ON users TO pharmica_app;
            GRANT UPDATE (tax_profile) ON tenants TO pharmica_app;

            -- Q-121: activating a product whose row an invoice created (activated_at null, Q-093).
            GRANT UPDATE (activated_at) ON tenant_products TO pharmica_app;
        SQL);
    }
};
