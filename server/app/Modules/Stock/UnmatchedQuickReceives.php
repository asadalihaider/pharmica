<?php

namespace App\Modules\Stock;

use Illuminate\Support\Facades\DB;

/**
 * Flags quick-receives still unmatched 48 hours after receipt, once each (STK-6, Q-095; flags.md
 * QUICK_RECEIVE_UNMATCHED): a document-level flag on the quick-receive's document, and
 * quick_receives.unmatched_flagged_at set. A quick-receive is unmatched while any of its lines is
 * settled by no invoice line. Runs for the tenant in context.
 */
final class UnmatchedQuickReceives
{
    public const HOURS = 48;

    /** The branch's quick-receives past the 48 hours and still unmatched, flagged or not yet (Q-259). */
    public function waiting(int $branchId): int
    {
        return (int) DB::selectOne(
            'select count(*) as n from quick_receives q
             where q.branch_id = ?
               and q.received_at <= now() - make_interval(hours => ?)
               and exists (
                   select 1 from quick_receive_lines l
                   where l.tenant_id = q.tenant_id and l.quick_receive_id = q.id
                     and not exists (select 1 from supplier_invoice_lines s where s.tenant_id = l.tenant_id and s.quick_receive_line_id = l.id)
               )',
            [$branchId, self::HOURS],
        )->n;
    }

    /** @return int how many quick-receives were flagged */
    public function flag(): int
    {
        $receives = DB::select(
            'select q.id, q.tenant_id, q.legal_entity_id, q.branch_id, q.document_id
             from quick_receives q
             where q.unmatched_flagged_at is null
               and q.received_at <= now() - make_interval(hours => ?)
               and exists (
                   select 1 from quick_receive_lines l
                   where l.tenant_id = q.tenant_id and l.quick_receive_id = q.id
                     and not exists (select 1 from supplier_invoice_lines s where s.tenant_id = l.tenant_id and s.quick_receive_line_id = l.id)
               )
             order by q.id',
            [self::HOURS],
        );

        foreach ($receives as $q) {
            DB::insert(
                "insert into document_flags (tenant_id, legal_entity_id, branch_id, document_id, line_id, code, details)
                 values (?, ?, ?, ?, null, 'QUICK_RECEIVE_UNMATCHED', null)",
                [$q->tenant_id, $q->legal_entity_id, $q->branch_id, $q->document_id],
            );
            DB::update('update quick_receives set unmatched_flagged_at = now() where tenant_id = ? and id = ?', [$q->tenant_id, $q->id]);
        }

        return count($receives);
    }
}
