<?php

namespace App\Modules\Catalog;

use App\Modules\Prescriptions\PrescriptionAccess;
use App\Modules\Tenancy\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Brands sold in place of the one asked for (SAF-3, PRM-3; Q-249 to Q-252; core-tables.md section
 * 19l). The counter suggests and a qualified person confirms; posting only records it and never
 * refuses it. Read by the QP, managers and the owner.
 */
final class Substitutions
{
    public const LIMIT = 200;

    /**
     * Records the substitution of each line of a posted sale that has one, in the caller's
     * transaction. A confirmer who is not a QP of the store is flagged SUBSTITUTE_NOT_CONFIRMED.
     *
     * @param  list<object>  $lines  sale.v3.schema.json lines
     * @param  list<array{line_id: string, product_id: int}>  $billLines  as posted, one per line, in order
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    public function record(Connection $db, object $row, object $document, object $documentRow, array $lines, array $billLines, array &$flags): void
    {
        foreach ($lines as $i => $line) {
            if (! isset($line->substitution)) {
                continue;
            }
            $requested = (int) $line->substitution->requested_product_id;
            $confirmedBy = (int) $line->substitution->confirmed_by_user_id;

            $db->insert(
                'insert into sale_substitutions (tenant_id, legal_entity_id, branch_id, document_id, line_id, product_id,
                    requested_product_id, confirmed_by_user_id, dispensed_by_user_id)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $line->line_id, $billLines[$i]['product_id'],
                    $requested, $confirmedBy, (int) $line->dispensed_by_user_id],
            );

            if (! $this->isQp($db, $confirmedBy, CarbonImmutable::parse($document->occurred_at))) {
                $flags[] = [$line->line_id, 'SUBSTITUTE_NOT_CONFIRMED', ['requested_product_id' => $requested, 'confirmed_by_user_id' => $confirmedBy]];
            }
        }
    }

    /**
     * The latest substitutions, newest first: every branch for the owner, otherwise the user's own.
     *
     * @return list<object{key: string, occurred_at: string, receipt_number: ?string, voided: bool, requested: ?string, sold: string, confirmed_by: ?string, dispensed_by: ?string, not_confirmed: bool}>
     *
     * @throws AuthorizationException
     */
    public function latest(User $user): array
    {
        if (! PrescriptionAccess::allows($user)) {
            throw new AuthorizationException('Only the qualified person, a manager or the owner can see substitutions.');
        }

        return DB::select(
            "select s.document_id || ':' || s.line_id as key, d.occurred_at, b.receipt_number, coalesce(b.voided, false) as voided,
                    q.brand_name as requested, p.brand_name as sold,
                    coalesce(c.name, c.email) as confirmed_by, coalesce(u.name, u.email) as dispensed_by,
                    exists (select 1 from document_flags f where f.tenant_id = s.tenant_id and f.document_id = s.document_id
                            and f.line_id = s.line_id and f.code = 'SUBSTITUTE_NOT_CONFIRMED') as not_confirmed
             from sale_substitutions s
             join documents d on d.tenant_id = s.tenant_id and d.id = s.document_id
             join products p on p.id = s.product_id
             left join products q on q.id = s.requested_product_id
             left join sale_bills b on b.tenant_id = s.tenant_id and b.document_id = s.document_id
             left join users c on c.tenant_id = s.tenant_id and c.id = s.confirmed_by_user_id
             left join users u on u.tenant_id = s.tenant_id and u.id = s.dispensed_by_user_id
             where s.tenant_id = ? and (? or s.branch_id = ?)
             order by d.occurred_at desc, s.document_id desc, s.line_id
             limit ".self::LIMIT,
            [$user->tenant_id, $user->role === 'owner', $user->branch_id],
        );
    }

    private function isQp(Connection $db, int $userId, CarbonImmutable $at): bool
    {
        return $db->selectOne(
            "select exists (select 1 from users where id = ? and role = 'qp' and (disabled_at is null or disabled_at > ?::timestamptz)) as e",
            [$userId, $at->toIso8601String()],
        )->e;
    }
}
