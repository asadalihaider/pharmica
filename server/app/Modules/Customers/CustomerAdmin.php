<?php

namespace App\Modules\Customers;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Exceptions\CustomerRefused;
use App\Modules\Ledger\Rupees;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Customers on the web back office (ACC-1; Q-157, Q-158; core-tables.md section 19a). An owner or
 * manager changes a customer's name (1 to 80 characters), phone (digits only, unique in the store,
 * or none) and credit limit (paisa, 0 or more). The suspense customer cannot be changed. Runs inside
 * the back-office request's tenant transaction; row-level security keeps it to that tenant. A
 * change re-sends the customer to the counters in `credit_limits` (change_xid).
 */
final class CustomerAdmin
{
    public const MAX_NAME = 80;

    public function __construct(private readonly TenantTransaction $transaction) {}

    public static function allows(?User $user): bool
    {
        return app(RolePermissions::class)->allows($user, Permissions::CUSTOMERS);
    }

    /**
     * A phone as stored: its digits only, null when it has none (Q-128); +92, 0092 or 92 before a
     * mobile number is its 0 (Q-269), as at the counter.
     */
    public static function digits(string $typed): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $typed);

        return $digits === '' ? null : preg_replace('/\A(?:00)?92(?=3[0-9]{9}\z)/', '0', $digits);
    }

    /**
     * @throws AuthorizationException not an owner or manager
     * @throws CustomerRefused
     */
    public function update(User $by, int $id, string $name, string $phone, int $creditLimitPaisa): void
    {
        $this->authorize($by);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new CustomerRefused('name', 'Enter a name of 1 to 80 characters.');
        }
        $digits = self::digits($phone);
        if (trim($phone) !== '' && $digits === null) {
            throw new CustomerRefused('phone', 'Enter the phone as digits, e.g. 0300 1234567.');
        }
        if ($creditLimitPaisa < 0) {
            throw new CustomerRefused('credit_limit_paisa', 'The limit cannot be below Rs 0.');
        }
        if ($digits !== null) {
            $other = DB::selectOne('select name from customers where phone = ? and id <> ?', [$digits, $id]);
            if ($other !== null) {
                throw new CustomerRefused('phone', "Another customer, {$other->name}, has this phone.");
            }
        }

        $before = DB::selectOne('select name, phone, credit_limit_paisa from customers where id = ? and not is_suspense', [$id]);
        if ($before === null) {
            throw new CustomerRefused('id', 'No such customer in this store.');
        }

        try {
            // A savepoint, so a concurrent change to the same phone leaves the request's transaction usable.
            $changed = DB::transaction(fn (): int => DB::update(
                'update customers set name = ?, phone = ?, credit_limit_paisa = ? where id = ? and not is_suspense',
                [$name, $digits, $creditLimitPaisa, $id],
            ));
        } catch (UniqueConstraintViolationException) {
            throw new CustomerRefused('phone', 'Another customer has this phone.');
        }

        if ($changed !== 1) {
            throw new CustomerRefused('id', 'No such customer in this store.');
        }

        app(Audit::class)->record('customer.update', 'customer', $id,
            ['name' => $before->name, 'phone' => $before->phone, 'credit_limit_paisa' => (int) $before->credit_limit_paisa],
            ['name' => $name, 'phone' => $digits, 'credit_limit_paisa' => $creditLimitPaisa],
        );
    }

    /**
     * The customer's khata movements, oldest first, with the balance after each (Q-158).
     *
     * @return list<array{date: string, receipt_number: ?string, kind: string, amount_paisa: int, balance_paisa: int}>
     */
    public function statement(int $customerId): array
    {
        $rows = DB::select(
            "select k.business_date::text as date, k.amount_paisa, d.doc_type,
                    signed_document(i.id) ->> 'receipt_number' as receipt_number,
                    sum(k.amount_paisa) over (order by k.occurred_at, k.id) as balance_paisa
             from khata_entries k
             join documents d on d.tenant_id = k.tenant_id and d.id = k.document_id
             left join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where k.customer_id = ?
             order by k.occurred_at, k.id",
            [$customerId],
        );

        return array_map(fn (object $r): array => [
            'date' => $r->date,
            'receipt_number' => $r->receipt_number,
            'kind' => $r->doc_type === 'khata_payment' ? 'Khata payment' : 'Bill on khata',
            'amount_paisa' => (int) $r->amount_paisa,
            'balance_paisa' => (int) $r->balance_paisa,
        ], $rows);
    }

    /** "Rs 2,450.00", "-Rs 1,000.00": exact, from integer paisa. */
    public static function rupees(int $paisa): string
    {
        return Rupees::show($paisa);
    }

    /** @throws AuthorizationException */
    private function authorize(User $by): void
    {
        if ($this->transaction->current() === null) {
            throw new MissingTenantContext('Customer changes run inside a tenant transaction.');
        }

        app(RolePermissions::class)->authorize($by, Permissions::CUSTOMERS, 'change customers');
    }
}
