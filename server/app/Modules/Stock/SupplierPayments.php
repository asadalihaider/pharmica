<?php

namespace App\Modules\Stock;

use App\Modules\Ledger\SupplierLedger;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Payments to distributors (ACC-1, D9; Q-182; core-tables.md section 19e), recorded in the back
 * office by an owner or manager and posted at once in the caller's tenant transaction: a
 * supplier_payment document, its supplier_payments row and a negative supplier entry. A refusal
 * writes nothing.
 */
final class SupplierPayments
{
    public const METHODS = ['cash', 'bank', 'cheque'];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ReceivingAccess $access,
        private readonly BackOfficeDocument $documents,
        private readonly SupplierLedger $suppliers,
    ) {}

    /**
     * @return int the documents.id of the supplier_payment
     *
     * @throws InvalidArgumentException for an amount of 0 or less, a date after today (Asia/Karachi),
     *                                  an unknown method or a supplier not in this store
     */
    public function record(int $supplierId, int $amountPaisa, string $paidOn, string $method, ?string $reference, User $by): int
    {
        $tenancy = $this->access->authorize($by, 'record a payment to a distributor', Permissions::SUPPLIER_PAYMENTS);
        if ($amountPaisa <= 0) {
            throw new InvalidArgumentException('A payment is more than zero.');
        }
        if (! in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException("Unknown payment method {$method}.");
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $paidOn, 'Asia/Karachi');
        if ($date === false || $date->format('Y-m-d') !== $paidOn) {
            throw new InvalidArgumentException('The date paid is a date.');
        }
        if ($date->greaterThan(CarbonImmutable::now('Asia/Karachi')->startOfDay())) {
            throw new InvalidArgumentException('The date paid is not after today.');
        }
        $reference = $reference === null || trim($reference) === '' ? null : trim($reference);
        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $tenancy, $supplierId, $amountPaisa, $paidOn, $method, $reference, $by) {
            if ($db->selectOne('select 1 from suppliers where id = ?', [$supplierId]) === null) {
                throw new InvalidArgumentException("Supplier {$supplierId} is not in this store.");
            }

            $document = $this->documents->create($db, $tenancy, 'supplier_payment', $by->id);
            $db->insert(
                'insert into supplier_payments (tenant_id, legal_entity_id, branch_id, document_id, supplier_id, amount_paisa, paid_on, method, reference, created_by_user_id)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$tenancy->tenant_id, $tenancy->legal_entity_id, $tenancy->branch_id, $document->id, $supplierId, $amountPaisa, $paidOn, $method, $reference, $by->id],
            );
            $this->suppliers->record($db, $tenancy, $document, $supplierId, -$amountPaisa);

            return (int) $document->id;
        });
    }
}
