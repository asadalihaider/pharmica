<?php

namespace Tests\Feature\Setup;

use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Slice 11: customers on the web back office (ACC-1; Q-157, Q-158; core-tables.md section 19a).
 *
 * Back-office surface chosen for these tests (Filament, like the other resources):
 * `App\Filament\Resources\Customers\CustomerResource` at /admin/customers, owner and manager
 * only (cashiers and QPs refused by the pages themselves), with
 * - list page `Pages\ListCustomers`: the tenant's customers but the suspense customer, with
 *   name, phone, khata balance, limit and last bill date;
 * - edit page `Pages\EditCustomer` (/admin/customers/{id}/edit), form fields `name`, `phone`
 *   and `credit_limit_rupees` (whole rupees, stored as paisa), saved by `save`; no delete;
 * - view page (/admin/customers/{id}): the statement of khata movements, oldest first, with
 *   date, receipt number, "Bill on khata" or "Khata payment", amount and running balance.
 */
class CustomerScreensTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use LedgerFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private array $device;

    private array $product;

    private int $owner;

    private int $manager;

    private int $cashier;

    private int $qp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->product = $this->makeProduct();
        $this->activateProduct($this->acme, $this->product);
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
        $this->cashier = $this->makeUser($this->acme, 'cashier');
        $this->qp = $this->makeUser($this->acme, 'qp');
    }

    private function customer(array $tenant, string $name, ?string $phone, int $limitPaisa = 0): int
    {
        return $this->fixture()->selectOne(
            'insert into customers (tenant_id, legal_entity_id, branch_id, name, phone, credit_limit_paisa) values (?, ?, ?, ?, ?, ?) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $name, $phone, $limitPaisa],
        )->id;
    }

    private function postSale(int $sequence, int $amount, array $tenders, ?array $customer, string $occurredAt = '2026-12-10T14:32:05+05:00'): array
    {
        $body = ['tenders' => $tenders];
        if ($customer !== null) {
            $body['customer'] = $customer;
        }
        $sale = $this->sale($this->device, $sequence, [$this->saleLine($this->product['product_id'], $this->product['pack_id'], 1, [
            'line_amount_paisa' => $amount, 'pack_price_paisa' => $amount * 10, 'pack_mrp_paisa' => $amount * 10,
        ])], ['occurred_at' => $occurredAt, 'business_date' => substr($occurredAt, 0, 10)], $body);
        $this->sendSale($this->device, $sale)->assertOk();

        return $sale;
    }

    private function editOnScreen(int $userId, int $id, array $data): mixed
    {
        return $this->onPanel($this->acme, $userId, fn () => Livewire::test(EditCustomer::class, ['record' => $id])
            ->fillForm($data)
            ->call('save'));
    }

    private function customerRow(int $id): object
    {
        return $this->fixture()->selectOne('select * from customers where id = ?', [$id]);
    }

    /** Runs SQL as the application role in the tenant; returns the error SQLSTATE, or null when it ran. */
    private function appRoleError(int $userId, string $sql, array $bindings = []): ?string
    {
        try {
            $this->asUser($this->acme, $userId, fn () => DB::statement($sql, $bindings));

            return null;
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    }

    /** @return array<int, array{0: string, 1: ?string, 2: int}> credit_limits by customer_id: [name, phone, limit] */
    private function creditLimitsOf(TestResponse $response): array
    {
        $items = [];
        foreach ($response->json('changes.credit_limits') as $item) {
            $items[$item['customer_id']] = [$item['name'], $item['phone'], $item['limit_paisa']];
        }

        return $items;
    }

    public function test_ACC_1_back_office_customers_owner_and_manager_only(): void
    {
        $imran = $this->customer($this->acme, 'Imran Ali', '03001234567');

        foreach (['/admin/customers', "/admin/customers/{$imran}", "/admin/customers/{$imran}/edit"] as $path) {
            foreach ([[$this->owner, 200], [$this->manager, 200], [$this->cashier, 403], [$this->qp, 403]] as [$userId, $status]) {
                $this->assertSame($status, $this->statusFor($this->acme, $userId, $path), "{$path} for user {$userId}");
            }
        }
        foreach ([$this->cashier, $this->qp] as $userId) {
            $this->onPanel($this->acme, $userId, fn () => Livewire::test(ListCustomers::class)->assertForbidden());
            try {
                $this->editOnScreen($userId, $imran, ['name' => 'Changed', 'phone' => '03001234567', 'credit_limit_rupees' => 99]);
            } catch (Throwable) {
                // Refused in any way is fine; nothing may change.
            }
        }
        $this->assertSame(['Imran Ali', 0], [$this->customerRow($imran)->name, (int) $this->customerRow($imran)->credit_limit_paisa]);

        // Each store sees only its own customers.
        $bravo = $this->makeTenant('bravo');
        $this->customer($bravo, 'Bravo Customer', '03119998887');
        $text = $this->pageText($this->acme, $this->owner, '/admin/customers');
        $this->assertStringContainsString('Imran Ali', $text);
        $this->assertStringNotContainsString('Bravo Customer', $text);
    }

    public function test_ACC_1_back_office_customer_list_shows_khata_limit_and_last_bill(): void
    {
        $imran = $this->customer($this->acme, 'Imran Ali', '03001234567', 1_000_000);
        $sara = $this->customer($this->acme, 'Sara Ahmed', '03214567890', 500_000);
        $this->postSale(1, 245_000, [['method' => 'udhaar', 'amount_paisa' => 245_000]], $this->existingCustomer($imran), '2026-12-08T10:00:00+05:00');
        $this->postSale(2, 1_000, [['method' => 'cash', 'amount_paisa' => 1_000]], $this->existingCustomer($imran), '2026-12-11T18:00:00+05:00');
        // An unknown customer makes the suspense customer, which is never listed.
        $this->postSale(3, 500, [['method' => 'cash', 'amount_paisa' => 500]], $this->existingCustomer(424242));
        $this->assertNotNull($this->suspenseCustomerId($this->acme));

        $text = $this->pageText($this->acme, $this->manager, '/admin/customers');

        foreach (['Imran Ali', '03001234567', 'Rs 2,450', 'Rs 10,000', 'Dec 11, 2026', 'Sara Ahmed', 'Rs 5,000'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('Suspense', $text);
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(ListCustomers::class)
            ->assertCanSeeTableRecords([$imran, $sara])
            ->assertCanNotSeeTableRecords([$this->suspenseCustomerId($this->acme)]));
    }

    public function test_ACC_1_back_office_customer_edit_changes_name_phone_and_limit(): void
    {
        $imran = $this->customer($this->acme, 'Imran Ali', '03001234568');
        $first = $this->state($this->device)->assertOk();

        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(EditCustomer::class, ['record' => $imran])
            ->assertFormSet(['name' => 'Imran Ali', 'phone' => '03001234568', 'credit_limit_rupees' => 0]));

        // A wrong phone is corrected; typed spaces and dashes are dropped; the limit is typed in rupees.
        $this->editOnScreen($this->owner, $imran, ['name' => ' Imran Ali Khan ', 'phone' => '0300 123-4567', 'credit_limit_rupees' => 10_000])
            ->assertHasNoFormErrors();
        $row = $this->customerRow($imran);
        $this->assertSame(['Imran Ali Khan', '03001234567', 1_000_000], [$row->name, $row->phone, (int) $row->credit_limit_paisa]);

        // A manager may change it too.
        $this->editOnScreen($this->manager, $imran, ['name' => 'Imran Ali Khan', 'phone' => '03001234567', 'credit_limit_rupees' => 12_500])
            ->assertHasNoFormErrors();
        $this->assertSame(1_250_000, (int) $this->customerRow($imran)->credit_limit_paisa);

        // Devices get the change.
        $second = $this->state($this->device, $first->json('cursor'))->assertOk();
        $this->assertSame([$imran => ['Imran Ali Khan', '03001234567', 1_250_000]], $this->creditLimitsOf($second));

        // Bad values are refused on the form and change nothing.
        foreach ([
            ['name' => '', 'phone' => '03001234567', 'credit_limit_rupees' => 1, 'error' => 'name'],
            ['name' => str_repeat('a', 81), 'phone' => '03001234567', 'credit_limit_rupees' => 1, 'error' => 'name'],
            ['name' => 'Imran', 'phone' => 'no digits', 'credit_limit_rupees' => 1, 'error' => 'phone'],
            ['name' => 'Imran', 'phone' => '03001234567', 'credit_limit_rupees' => -1, 'error' => 'credit_limit_rupees'],
            ['name' => 'Imran', 'phone' => '03001234567', 'credit_limit_rupees' => 1.5, 'error' => 'credit_limit_rupees'],
        ] as $bad) {
            $error = $bad['error'];
            unset($bad['error']);
            $this->editOnScreen($this->owner, $imran, $bad)->assertHasFormErrors([$error]);
        }
        $row = $this->customerRow($imran);
        $this->assertSame(['Imran Ali Khan', '03001234567', 1_250_000], [$row->name, $row->phone, (int) $row->credit_limit_paisa]);

        // +92, 0092 or 92 before a mobile number is its 0 (Q-269); any other number stays as typed.
        foreach (['+92 300 7654321' => '03007654321', '00923007654322' => '03007654322', '923007654323' => '03007654323', '042 35761234' => '04235761234'] as $typed => $kept) {
            $this->editOnScreen($this->owner, $imran, ['name' => 'Imran Ali Khan', 'phone' => (string) $typed, 'credit_limit_rupees' => 12_500])->assertHasNoFormErrors();
            $this->assertSame($kept, $this->customerRow($imran)->phone);
        }

        // A phone may be cleared.
        $this->editOnScreen($this->owner, $imran, ['name' => 'Imran Ali Khan', 'phone' => '', 'credit_limit_rupees' => 12_500])->assertHasNoFormErrors();
        $this->assertNull($this->customerRow($imran)->phone);
    }

    public function test_ACC_1_back_office_customer_phone_stays_unique(): void
    {
        $imran = $this->customer($this->acme, 'Imran Ali', '03001234567');
        $sara = $this->customer($this->acme, 'Sara Ahmed', '03214567890');

        $edit = $this->editOnScreen($this->owner, $sara, ['name' => 'Sara Ahmed', 'phone' => '0300 1234567', 'credit_limit_rupees' => 0]);
        $edit->assertHasFormErrors(['phone']);
        $this->assertStringContainsString('Imran Ali', implode(' ', $edit->errors()->get('data.phone')));
        $this->assertSame('03214567890', $this->customerRow($sara)->phone);

        // Saving a customer with their own phone is fine; another store's phone does not count.
        $this->editOnScreen($this->owner, $imran, ['name' => 'Imran Ali', 'phone' => '03001234567', 'credit_limit_rupees' => 0])->assertHasNoFormErrors();
        $bravo = $this->makeTenant('bravo');
        $this->customer($bravo, 'Bravo Customer', '03119998887');
        $this->editOnScreen($this->owner, $sara, ['name' => 'Sara Ahmed', 'phone' => '03119998887', 'credit_limit_rupees' => 0])->assertHasNoFormErrors();
        $this->assertSame('03119998887', $this->customerRow($sara)->phone);
    }

    public function test_ACC_1_customer_app_role_updates_only_name_phone_and_limit(): void
    {
        $imran = $this->customer($this->acme, 'Imran Ali', '03001234567');

        $this->assertNull($this->appRoleError($this->owner, 'update customers set name = ?, phone = ?, credit_limit_paisa = ? where id = ?', ['Imran', '03001234560', 500, $imran]));
        foreach ([
            'update customers set client_uuid = gen_random_uuid() where id = ?',
            'update customers set is_suspense = true where id = ?',
            'delete from customers where id = ?',
        ] as $sql) {
            $this->assertSame('42501', $this->appRoleError($this->owner, $sql, [$imran]), $sql);
        }
        // The table's checks still hold for the application role.
        $this->assertNotNull($this->appRoleError($this->owner, "update customers set phone = '0300-123' where id = ?", [$imran]));
        $this->assertNotNull($this->appRoleError($this->owner, 'update customers set credit_limit_paisa = -1 where id = ?', [$imran]));
    }

    public function test_ACC_1_back_office_customer_statement_with_running_balance(): void
    {
        $imran = $this->customer($this->acme, 'Imran Ali', '03001234567', 1_000_000);
        $this->postSale(1, 245_000, [['method' => 'udhaar', 'amount_paisa' => 245_000]], $this->existingCustomer($imran), '2026-12-08T10:00:00+05:00');
        $this->sendSale($this->device, $this->khataPayment($this->device, 2, $imran, 100_000, ['method' => 'cash'], [
            'occurred_at' => '2026-12-09T11:00:00+05:00', 'business_date' => '2026-12-09',
        ]))->assertOk();
        $this->postSale(3, 15_000, [['method' => 'cash', 'amount_paisa' => 5_000], ['method' => 'udhaar', 'amount_paisa' => 10_000]], $this->existingCustomer($imran), '2026-12-10T12:00:00+05:00');

        $text = $this->pageText($this->acme, $this->owner, "/admin/customers/{$imran}");

        $this->assertStringContainsString('Imran Ali', $text);
        $this->assertStringContainsString('03001234567', $text);
        // Oldest first: the bill, the payment, the bill, each with its running balance.
        $bill = strpos($text, 'B1-W1-E1-000001');
        $payment = strpos($text, 'B1-W1-E1-000002');
        $second = strpos($text, 'B1-W1-E1-000003');
        $this->assertNotFalse($bill);
        $this->assertNotFalse($payment);
        $this->assertNotFalse($second);
        $this->assertTrue($bill < $payment && $payment < $second, 'oldest first');
        $this->assertMatchesRegularExpression('/B1-W1-E1-000001.*Bill on khata.*Rs 2,450\.00.*Rs 2,450\.00/', $text);
        $this->assertMatchesRegularExpression('/B1-W1-E1-000002.*Khata payment.*-Rs 1,000\.00.*Rs 1,450\.00/', $text);
        $this->assertMatchesRegularExpression('/B1-W1-E1-000003.*Bill on khata.*Rs 100\.00.*Rs 1,550\.00/', $text);
    }
}
