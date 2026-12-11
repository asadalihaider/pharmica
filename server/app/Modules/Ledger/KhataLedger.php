<?php

namespace App\Modules\Ledger;

use Illuminate\Database\Connection;
use OverflowException;

/**
 * The khata (customer credit) sub-ledger (ACC-1; core-tables.md sections 12 and 13; Q-065):
 * insert-only khata_entries, signed (positive owed, negative paid), and the khata_balances
 * projection per customer, updated in the same transaction. The balance row is locked by
 * INSERT ... ON CONFLICT ... DO UPDATE and carries the tenancy columns of the customer.
 */
final class KhataLedger
{
    /**
     * @param  object  $tenancy  tenant_id, legal_entity_id, branch_id of the document
     * @param  object  $document  id, occurred_at, business_date, posted_at
     * @param  object  $customer  id, legal_entity_id, branch_id
     * @param  list<int>  $amounts  signed paisa, one entry each
     * @return int the customer's balance after the entries
     */
    public function record(Connection $db, object $tenancy, object $document, object $customer, array $amounts): int
    {
        $delta = 0;

        foreach ($amounts as $amount) {
            $db->insert(
                'insert into khata_entries (tenant_id, legal_entity_id, branch_id, customer_id, document_id, amount_paisa,
                                            occurred_at, business_date, posted_at)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $customer->id, $document->id, $amount,
                    $document->occurred_at, $document->business_date, $document->posted_at,
                ],
            );

            $delta += $amount;

            // Money is integer paisa: never let an overflow turn into a float.
            if (! is_int($delta)) {
                throw new OverflowException('Khata amount for one document exceeds 64 bits.');
            }
        }

        return (int) $db->selectOne(
            'insert into khata_balances (tenant_id, legal_entity_id, branch_id, customer_id, balance_paisa)
             values (?, ?, ?, ?, ?)
             on conflict (tenant_id, customer_id)
             do update set balance_paisa = khata_balances.balance_paisa + excluded.balance_paisa
             returning balance_paisa',
            [$tenancy->tenant_id, $customer->legal_entity_id, $customer->branch_id, $customer->id, $delta],
        )->balance_paisa;
    }
}
