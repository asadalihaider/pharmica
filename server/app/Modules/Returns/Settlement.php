<?php

namespace App\Modules\Returns;

use App\Modules\Ledger\KhataLedger;
use App\Modules\Ledger\TenderLedger;
use Illuminate\Database\Connection;

/**
 * The money side of a return, exchange, void or cancellation (ACC-1, ACC-4, RET-1, RET-3; Q-162;
 * core-tables.md sections 12 and 14): signed tenders. udhaar tenders become khata entries for the
 * customer (negative when a refund takes the amount off the khata); every other tender is a
 * tender entry with its sign (negative for cash paid back, positive for what an exchange
 * collected). Tenders that do not add up to total_paisa are flagged TENDER_MISMATCH, and a
 * non-zero cash rounding writes a CASH_ROUNDING fact, as for a sale.
 */
final class Settlement
{
    public function __construct(
        private readonly TenderLedger $tenders,
        private readonly KhataLedger $khata,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, device_id)
     * @param  object  $documentRow  id, occurred_at, business_date, posted_at
     * @param  object|null  $customer  id, legal_entity_id, branch_id (required by the schemas with udhaar)
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     * @return int the udhaar put on khata by this document (positive only; an exchange on khata)
     */
    public function post(Connection $db, object $row, object $document, object $documentRow, ?object $customer, array &$flags): int
    {
        $body = $document->body;
        $tendered = 0;
        $entries = [];
        $udhaar = [];

        foreach ($body->tenders as $tender) {
            $amount = (int) $tender->amount_paisa;
            $tendered += $amount;

            if ($tender->method === 'udhaar') {
                $udhaar[] = $amount;
            } else {
                $entries[] = ['method' => $tender->method, 'amount_paisa' => $amount, 'reference' => $tender->reference ?? null];
            }
        }

        $this->tenders->record($db, $row, $documentRow, (int) $row->device_id, $document->shift_id, $entries);

        if ($udhaar !== [] && $customer !== null) {
            $this->khata->record($db, $row, $documentRow, $customer, $udhaar);
        }

        $rounding = (int) ($body->cash_rounding_paisa ?? 0);
        if ($tendered !== (int) $body->total_paisa) {
            $flags[] = [null, 'TENDER_MISMATCH', ['tendered_paisa' => $tendered, 'total_paisa' => (int) $body->total_paisa]];
        }

        if ($rounding !== 0) {
            $db->insert(
                "insert into posting_facts (tenant_id, legal_entity_id, branch_id, document_id, line_id, product_id, category, amount_paisa)
                 values (?, ?, ?, ?, null, null, 'CASH_ROUNDING', ?)",
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $rounding],
            );
        }

        return max(0, array_sum(array_filter($udhaar, fn (int $a) => $a > 0)));
    }
}
