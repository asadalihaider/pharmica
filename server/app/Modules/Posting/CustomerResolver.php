<?php

namespace App\Modules\Posting;

use Illuminate\Database\Connection;

/**
 * The customer a device document names by server ID, inside the posting transaction: the
 * tenant's customer with that ID, or the tenant's suspense customer flagged UNKNOWN_CUSTOMER
 * (TXN-1; flags.md; Q-046, Q-158). Used by sales and khata payments.
 */
final class CustomerResolver
{
    /**
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     * @return object id, legal_entity_id, branch_id, credit_limit_paisa
     */
    public function existing(Connection $db, object $row, int $customerId, array &$flags): object
    {
        $known = $db->selectOne(
            'select id, legal_entity_id, branch_id, credit_limit_paisa from customers where id = ?',
            [$customerId],
        );

        if ($known !== null) {
            return $known;
        }

        $suspense = $this->suspense($db, $row);
        $flags[] = [null, 'UNKNOWN_CUSTOMER', ['customer_id' => $customerId, 'suspense_customer_id' => (int) $suspense->id]];

        return $suspense;
    }

    /**
     * Gets or creates the tenant's suspense customer inside the posting transaction, with the
     * legal entity and branch of the document being posted. Concurrent postings create exactly
     * one: the insert waits on the per-tenant partial unique index (Q-046).
     *
     * @return object id, legal_entity_id, branch_id, credit_limit_paisa
     */
    public function suspense(Connection $db, object $row): object
    {
        $db->insert(
            "insert into customers (tenant_id, legal_entity_id, branch_id, name, credit_limit_paisa, is_suspense)
             values (?, ?, ?, 'Suspense customer', 0, true)
             on conflict (tenant_id) where is_suspense do nothing",
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id],
        );

        return $db->selectOne('select id, legal_entity_id, branch_id, credit_limit_paisa from customers where is_suspense');
    }
}
