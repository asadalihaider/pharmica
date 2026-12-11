<?php

namespace Tests\Support;

use App\Modules\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/** Records what the database looks like from inside a tenant job. */
class ProbeJob implements ShouldQueue
{
    use TenantJob;

    /** @var array<string, array<string, mixed>> */
    public static array $seen = [];

    public function __construct(public string $label) {}

    public function handle(): void
    {
        self::$seen[$this->label] = [
            'tenant' => DB::selectOne("select current_setting('app.tenant_id', true) as v")->v,
            'role' => DB::selectOne("select current_setting('app.user_role', true) as v")->v,
            'level' => DB::transactionLevel(),
            'device_tenants' => DB::table('devices')->distinct()->pluck('tenant_id')->all(),
        ];
    }
}
