<?php

namespace App\Modules\Stock;

use Illuminate\Database\Connection;

/**
 * The documents row of a back-office document (Q-025, Q-093): source back_office, no inbox row,
 * created by the acting user, occurring and posted now, on today's business date in Asia/Karachi
 * (ACC-5).
 */
final class BackOfficeDocument
{
    /**
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id
     * @return object id, occurred_at, business_date, posted_at
     */
    public function create(Connection $db, object $tenancy, string $docType, int $userId): object
    {
        return $db->selectOne(
            "insert into documents (tenant_id, legal_entity_id, branch_id, doc_type, source, created_by_user_id, occurred_at, business_date, posted_at)
             values (?, ?, ?, ?, 'back_office', ?, now(), (now() at time zone 'Asia/Karachi')::date, now())
             returning id, occurred_at, business_date, posted_at",
            [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $docType, $userId],
        );
    }
}
