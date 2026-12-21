<?php

namespace App\Modules\Catalog;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * Provisional items sold, for the owner's daily look (CAT-3; Q-215), read from the PROVISIONAL_ITEM
 * flags (flags.md). The owner sees every branch, anyone else with the reports permission their own.
 */
final class NewItemsSold
{
    public const LIMIT = 200;

    public function __construct(private readonly ReceivingAccess $access) {}

    /**
     * The latest provisional lines, newest business day first.
     *
     * @return list<object{business_date: string, receipt_number: ?string, counter: ?string, scan_code: ?string, name: ?string, name_only: bool, pack_mrp_paisa: int, quantity_base_units: int}>
     */
    public function lines(User $user): array
    {
        $tenancy = $this->access->authorize($user, 'see new items sold', Permissions::REPORTS);
        $allBranches = $user->role === 'owner';

        return array_map(function (object $r) {
            $r->name_only = $r->scan_code === null;
            $r->pack_mrp_paisa = (int) $r->pack_mrp_paisa;
            $r->quantity_base_units = (int) $r->quantity_base_units;

            return $r;
        }, DB::select(
            "select d.business_date::text as business_date, b.receipt_number, v.code as counter,
                    f.details ->> 'scan_code' as scan_code, f.details ->> 'name' as name,
                    f.details ->> 'pack_mrp_paisa' as pack_mrp_paisa, f.details ->> 'quantity_base_units' as quantity_base_units
             from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             left join sale_bills b on b.tenant_id = d.tenant_id and b.document_id = d.id
             left join devices v on v.tenant_id = b.tenant_id and v.id = b.device_id
             where f.tenant_id = ? and f.code = 'PROVISIONAL_ITEM' and (? or f.branch_id = ?)
             order by d.business_date desc, d.occurred_at desc, f.id
             limit ".self::LIMIT,
            [$tenancy->tenant_id, $allBranches, $tenancy->branch_id],
        ));
    }

    /** Name-only items sold on the business dates from $from to $to, all branches (the owners' digest). */
    public function nameOnlyCount(string $from, string $to): int
    {
        return (int) DB::selectOne(
            "select count(*) as n from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             where f.code = 'PROVISIONAL_NAME_ONLY' and d.business_date between ?::date and ?::date",
            [$from, $to],
        )->n;
    }
}
