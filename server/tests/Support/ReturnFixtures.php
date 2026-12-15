<?php

namespace Tests\Support;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Slice 12 helpers: return, sale_void and sale_cancel documents (return.schema.json,
 * sale_void.schema.json, sale_cancel.schema.json), POST /approvals (sync-api.yaml), and reads of
 * sale_bills, sale_lines, return_lines and approvals (core-tables.md section 19b; Q-162).
 * Use with DeviceFixtures and LedgerFixtures.
 */
trait ReturnFixtures
{
    /** A returned line of a return with a bill: $units of the original sale line, refunding $refund. */
    protected function returnedLine(string $originalLineId, int $units, int $refund, array $overrides = []): array
    {
        return array_replace([
            'line_id' => (string) Str::uuid7(),
            'original_line_id' => $originalLineId,
            'quantity_base_units' => $units,
            'refund_paisa' => $refund,
        ], $overrides);
    }

    /**
     * A return with a bill against $sale (its doc_id and receipt number). Tenders default to the
     * whole refund in cash; total_paisa is minus the refunds plus any new lines.
     */
    protected function returnDoc(array $device, int $sequence, array $sale, array $returnedLines, array $body = [], array $envelope = []): array
    {
        $refund = array_sum(array_column($returnedLines, 'refund_paisa'));
        $new = array_sum(array_map(fn ($l) => $l['line_amount_paisa'] - $l['discount_paisa'], $body['new_lines'] ?? []));
        $total = $new - $refund;

        return $this->deviceDocument($device, $sequence, 'return', array_replace([
            'cashier_user_id' => 1,
            'kind' => 'with_bill',
            'original' => ['sale_doc_id' => $sale['doc_id'], 'receipt_number' => $sale['receipt_number']],
            'returned_lines' => $returnedLines,
            'tenders' => $total === 0 ? [] : [['method' => 'cash', 'amount_paisa' => $total]],
            'cash_rounding_paisa' => 0,
            'total_paisa' => $total,
        ], $body), $envelope);
    }

    /** A return without a bill of $units of a product, refunding $refund in cash, with an approval. */
    protected function noBillReturn(array $device, int $sequence, int $productId, int $units, int $refund, string $approvalId, array $body = []): array
    {
        return $this->deviceDocument($device, $sequence, 'return', array_replace([
            'cashier_user_id' => 1,
            'kind' => 'without_bill',
            'reason' => 'damaged',
            'approval_id' => $approvalId,
            'returned_lines' => [[
                'line_id' => (string) Str::uuid7(),
                'product_id' => $productId,
                'quantity_base_units' => $units,
                'refund_paisa' => $refund,
            ]],
            'tenders' => [['method' => 'cash', 'amount_paisa' => -$refund]],
            'cash_rounding_paisa' => 0,
            'total_paisa' => -$refund,
        ], $body));
    }

    /** A sale_void (with $approvalId) or sale_cancel (null) of $sale refunding $tenders. */
    protected function reversalDoc(array $device, int $sequence, string $docType, array $sale, array $tenders, ?string $approvalId = null, array $body = []): array
    {
        $doc = [
            'cashier_user_id' => 1,
            'original' => ['sale_doc_id' => $sale['doc_id'], 'receipt_number' => $sale['receipt_number']],
            'reason' => 'Wrong medicine billed',
            'tenders' => $tenders,
            'total_paisa' => array_sum(array_column($tenders, 'amount_paisa')),
        ];
        if ($approvalId !== null) {
            $doc['approval_id'] = $approvalId;
        }

        return $this->deviceDocument($device, $sequence, $docType, array_replace($doc, $body));
    }

    /** POST /api/v1/approvals from the device. */
    protected function approve(array $device, string $action, int $approverId, string $pin, int $startedBy): TestResponse
    {
        return $this->withToken($device['token'])->postJson('/api/v1/approvals', [
            'action' => $action,
            'approver_user_id' => $approverId,
            'pin' => $pin,
            'started_by_user_id' => $startedBy,
        ]);
    }

    /** An approval ID given by $approverId (who has the PIN $pin) for $action. */
    protected function approvalId(array $device, string $action, int $approverId, string $pin, int $startedBy = 1): string
    {
        return (string) $this->approve($device, $action, $approverId, $pin, $startedBy)->assertCreated()->json('approval_id');
    }

    protected function saleBillOf(string $docId): ?object
    {
        return $this->fixture()->selectOne('select * from sale_bills where doc_id = ?', [$docId]);
    }

    /** @return list<object> sale_lines of a bill, in line_id order */
    protected function saleLinesOf(string $docId): array
    {
        return $this->fixture()->select(
            'select l.* from sale_lines l join sale_bills b on b.tenant_id = l.tenant_id and b.id = l.sale_bill_id
             where b.doc_id = ? order by l.line_id',
            [$docId],
        );
    }

    protected function saleLineRow(string $lineId): ?object
    {
        return $this->fixture()->selectOne('select * from sale_lines where line_id = ?', [$lineId]);
    }

    /** @return list<object> return_lines (quarantine lots) of a posted return, in id order */
    protected function returnLinesOf(string $docId): array
    {
        return $this->fixture()->select(
            'select r.* from return_lines r
             join documents d on d.tenant_id = r.tenant_id and d.id = r.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ? order by r.id',
            [$docId],
        );
    }

    protected function approvalRow(string $approvalId): ?object
    {
        return $this->fixture()->selectOne('select * from approvals where id = ?', [$approvalId]);
    }

    /** @return list<array{0: ?string, 1: string}> [line_id, code] of the document's flags */
    protected function lineFlagsOf(string $docId): array
    {
        return array_map(fn ($r) => [$r->line_id, $r->code], $this->fixture()->select(
            'select f.line_id, f.code from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? order by f.id',
            [$docId],
        ));
    }

    /** @return list<array{0: string, 1: int}> [stock_state, quantity] of the document's movements, in id order */
    protected function stockMovesOf(string $docId): array
    {
        return array_map(fn ($r) => [$r->stock_state, (int) $r->quantity_base_units], $this->fixture()->select(
            'select m.stock_state, m.quantity_base_units from stock_movements m
             join documents d on d.tenant_id = m.tenant_id and d.id = m.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ? order by m.id',
            [$docId],
        ));
    }

    /** @return list<int> amounts of the document's posting facts of a category, in id order */
    protected function factsOfDoc(string $docId, string $category): array
    {
        return array_map(fn ($r) => (int) $r->amount_paisa, $this->fixture()->select(
            'select f.amount_paisa from posting_facts f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? and f.category = ? order by f.id',
            [$docId, $category],
        ));
    }
}
