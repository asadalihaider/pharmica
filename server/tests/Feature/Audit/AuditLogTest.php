<?php

namespace Tests\Feature\Audit;

use App\Filament\Pages\StoreSettings;
use App\Modules\Audit\Audit;
use App\Modules\Tenancy\DiscountLimit;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\UserAdmin;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\SalesFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 15: the audit log (AUD-1; Q-184; core-tables.md section 19f `audit_events`).
 *
 * Every back-office and online counter command writes an event in its own transaction: actor,
 * action, outcome, reason, tenant, branch, subject and before/after. A refusal is written on a
 * second connection, so it survives the command's rollback. Device documents are not events.
 * Action names used here: sign_in, user.create, user.role, user.pin, user.disable,
 * setting.discount_limit, setting.audit_digest, document.purchase, approval. A setting saved
 * unchanged writes no event.
 */
class AuditLogTest extends TestCase
{
    use AuditFixtures, CostingFixtures, DeviceFixtures, HardeningFixtures, LedgerFixtures, ProfileFixtures, ReturnFixtures, SalesFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    public function test_AUD_1_app_role_cannot_update_or_delete_audit_rows(): void
    {
        $this->asUser($this->acme, $this->owner, fn () => app(Audit::class)->record('test.event', 'user', $this->owner, null, ['a' => 1]));
        $this->artisan('audit:chain', ['--today' => now('Asia/Karachi')->addDay()->toDateString()])->assertSuccessful();
        $this->assertCount(1, $this->auditEvents($this->acme, 'test.event'));
        $this->assertNotEmpty($this->auditWindows($this->acme));

        foreach ([
            "update audit_events set reason = 'changed'",
            'delete from audit_events',
            'update audit_windows set audit_count = 99',
            'delete from audit_windows',
        ] as $sql) {
            try {
                app(TenantTransaction::class)->run(
                    new TenantContext(tenantId: $this->acme['tenant_id'], role: 'owner'),
                    fn () => DB::statement($sql),
                );
                $this->fail("The application role ran: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage(), $sql);
            }
        }

        $this->assertCount(1, $this->auditEvents($this->acme, 'test.event'));
    }

    public function test_AUD_1_event_records_actor_reason_tenant_branch_before_after(): void
    {
        $this->asUser($this->acme, $this->owner, fn (User $owner) => app(UserAdmin::class)->changeRole($this->manager, 'cashier', $owner));

        [$event] = $this->auditEvents($this->acme, 'user.role');
        $this->assertSame('done', $event->outcome);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $this->owner, null, null],
            [(int) $event->tenant_id, (int) $event->legal_entity_id, (int) $event->branch_id, (int) $event->actor_user_id, $event->staff_user_id, $event->device_id],
        );
        $this->assertSame(['user', (string) $this->manager], [$event->subject_type, $event->subject_id]);
        $this->assertSame(['role' => 'manager'], $this->decoded($event->before));
        $this->assertSame(['role' => 'cashier'], $this->decoded($event->after));
        $this->assertNotNull($event->occurred_at);

        // A command's own reason is kept.
        $this->asUser($this->acme, $this->owner, fn () => app(Audit::class)->record('test.event', 'tenant', $this->acme['tenant_id'], ['x' => 1], ['x' => 2], 'owner asked'));
        [$withReason] = $this->auditEvents($this->acme, 'test.event');
        $this->assertSame('owner asked', $withReason->reason);
    }

    public function test_AUD_1_event_rolls_back_with_its_command(): void
    {
        try {
            $this->asUser($this->acme, $this->owner, function (User $owner) {
                app(UserAdmin::class)->changeRole($this->manager, 'cashier', $owner);

                throw new RuntimeException('the command failed after its change');
            });
            $this->fail('The command should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->auditEvents($this->acme, 'user.role'));
        $this->assertSame('manager', $this->userRow($this->manager)->role);
    }

    public function test_AUD_1_refusal_is_kept_when_command_rolls_back(): void
    {
        try {
            $this->asUser($this->acme, $this->manager, fn (User $manager) => app(DiscountLimit::class)->set(20, $manager));
            $this->fail('A manager may not change the discount limit.');
        } catch (AuthorizationException) {
        }

        [$refusal] = $this->auditEvents($this->acme, 'setting.discount_limit');
        $this->assertSame('refused', $refusal->outcome);
        $this->assertSame($this->manager, (int) $refusal->actor_user_id);
        $this->assertSame($this->acme['branch_id'], (int) $refusal->branch_id);
        $this->assertNotEmpty($refusal->reason, 'the refusal says why');
        $this->assertSame(0, (int) $this->tenantBySlug('acme')->max_discount_percent);
    }

    public function test_AUD_1_sign_in_and_failed_sign_in_logged(): void
    {
        $this->assertLoggedIn($this->submitLogin('acme', 'owner@acme.example', 'correct-horse'), $this->owner);
        $this->assertLoginRefused($this->submitLogin('acme', 'owner@acme.example', 'wrong-horse'));
        $this->assertLoginRefused($this->submitLogin('acme', 'nobody@acme.example', 'correct-horse'));

        $events = $this->auditEvents($this->acme, 'sign_in');
        $this->assertSame(['done', 'refused', 'refused'], array_column($events, 'outcome'));
        $this->assertSame($this->owner, (int) $events[0]->actor_user_id);
        $this->assertSame($this->acme['branch_id'], (int) $events[0]->branch_id);
        $this->assertSame($this->owner, (int) $events[1]->actor_user_id, 'a wrong password for a known user names the user');
        $this->assertNull($events[2]->actor_user_id);
        $this->assertSame($this->acme['branch_id'], (int) $events[2]->branch_id, 'with no user, the store\'s first branch (TEN-3)');
        $this->assertSame(['email' => 'nobody@acme.example'], $this->decoded($events[2]->after));
        foreach ($events as $event) {
            $this->assertStringNotContainsString('horse', (string) $event->after.$event->before.$event->reason, 'passwords are never logged');
        }
    }

    public function test_AUD_1_user_pin_and_store_setting_changes_logged(): void
    {
        $cashier = $this->asUser($this->acme, $this->owner, function (User $owner) {
            $admin = app(UserAdmin::class);
            $id = $admin->create('new@acme.example', 'cashier', 'a-long-password', $owner);
            $admin->setPin($id, '4826', $owner);
            $admin->clearPin($id, $owner);
            $admin->disable($id, $owner);
            app(DiscountLimit::class)->set(15, $owner);

            return $id;
        });

        $byAction = [];
        foreach ($this->auditEvents($this->acme) as $event) {
            $byAction[$event->action][] = $event;
            $this->assertSame('done', $event->outcome);
            $this->assertSame($this->owner, (int) $event->actor_user_id);
            $this->assertStringNotContainsString('4826', (string) $event->after.$event->before, 'PINs are never logged');
            $this->assertStringNotContainsString('a-long-password', (string) $event->after.$event->before, 'passwords are never logged');
        }

        $this->assertSame(['role' => 'cashier', 'email' => 'new@acme.example'], $this->decoded($byAction['user.create'][0]->after));
        $this->assertSame((string) $cashier, $byAction['user.create'][0]->subject_id);
        $this->assertSame([['pin' => 'set'], ['pin' => 'cleared']], array_map(fn ($e) => $this->decoded($e->after), $byAction['user.pin']));
        $this->assertSame(['disabled' => true], $this->decoded($byAction['user.disable'][0]->after));
        $this->assertSame(['max_discount_percent' => 0], $this->decoded($byAction['setting.discount_limit'][0]->before));
        $this->assertSame(['max_discount_percent' => 15], $this->decoded($byAction['setting.discount_limit'][0]->after));

        // The store screen: only the changed setting is an event.
        $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)
            ->fillForm(['audit_digest' => 'weekly'])
            ->call('save')
            ->assertHasNoFormErrors());
        $this->assertSame('weekly', $this->tenantBySlug('acme')->audit_digest);
        $this->assertCount(1, $this->auditEvents($this->acme, 'setting.discount_limit'), 'an unchanged setting is not an event');
        [$digest] = $this->auditEvents($this->acme, 'setting.audit_digest');
        $this->assertSame([['audit_digest' => 'daily'], ['audit_digest' => 'weekly']], [$this->decoded($digest->before), $this->decoded($digest->after)]);
    }

    public function test_AUD_1_back_office_document_logged_device_document_not(): void
    {
        $supplier = $this->makeSupplier($this->acme);
        $tablet = $this->makeProduct('Augmentin 625mg', 20, 30000);
        $this->activate($this->acme, $tablet['product_id'], 9000, 20);
        $documentId = $this->postPurchase($this->acme, $this->manager, $this->invoice($supplier, [
            $this->invoiceLine($tablet, billedPacks: 2, ratePaisa: 9000),
        ]));

        [$event] = $this->auditEvents($this->acme, 'document.purchase');
        $this->assertSame(['done', $this->manager, 'document', (string) $documentId], [$event->outcome, (int) $event->actor_user_id, $event->subject_type, $event->subject_id]);

        $device = $this->makeDevice($this->acme);
        $this->sendSale($device, $this->sale($device, 1, [$this->saleLine($tablet['product_id'], $tablet['pack_id'], 1)]))->assertOk();
        $this->assertSame(['document.purchase:done'], array_values(array_filter(
            $this->auditActions($this->acme),
            fn (string $a) => str_starts_with($a, 'document.'),
        )), 'a device document is not an audit event');
    }

    public function test_AUD_1_approval_and_wrong_pin_logged(): void
    {
        $device = $this->makeDevice($this->acme, 'W1');
        $manager = $this->userWithPin($this->acme, 'pinned@acme.example', '4321', 'manager');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');

        $approvalId = $this->approvalId($device, 'void_bill', $manager, '4321', $cashier);
        $this->assertError($this->approve($device, 'void_bill', $manager, '0000', $cashier), 403);
        $this->assertError($this->approve($device, 'void_bill', $cashier, '1111', $cashier), 403);

        $events = $this->auditEvents($this->acme, 'approval');
        $this->assertSame(['done', 'refused', 'refused'], array_column($events, 'outcome'));
        foreach ($events as $event) {
            $this->assertSame($device['device_id'], (int) $event->device_id);
            $this->assertSame('void_bill', $this->decoded($event->after)['action'] ?? null);
            $this->assertStringNotContainsString('4321', (string) $event->after, 'PINs are never logged');
        }
        $this->assertSame([$manager, 'approval', $approvalId], [(int) $events[0]->actor_user_id, $events[0]->subject_type, $events[0]->subject_id]);
        $this->assertSame('wrong_pin', $events[1]->reason);
        $this->assertSame('not_permitted', $events[2]->reason);
        $this->assertSame($cashier, (int) $events[2]->actor_user_id);
    }
}
