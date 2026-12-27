<?php

namespace Tests\Feature\Setup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * The operator commands that create a store and set its paid-through date, run as the owner role
 * (TEN-3, TEN-4, SYN-4; core-tables.md tenants, legal_entities, branches, users; Q-028, Q-109,
 * Q-110). Command API: StoreSetupFixtures.
 */
class OperatorCommandsTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use HardeningFixtures;
    use StoreSetupFixtures;

    /** @return array{tenants: int, legal_entities: int, branches: int, users: int} */
    private function counts(): array
    {
        $count = fn (string $table) => (int) $this->fixture()->selectOne("select count(*) as n from {$table}")->n;

        return [
            'tenants' => $count('tenants'),
            'legal_entities' => $count('legal_entities'),
            'branches' => $count('branches'),
            'users' => $count('users'),
        ];
    }

    public function test_TEN_3_tenants_create_command_sets_up_store(): void
    {
        // The application role cannot create a store: the command runs as the owner role (Q-109).
        $grants = DB::selectOne(
            "select has_table_privilege('tenants', 'INSERT') as t, has_table_privilege('legal_entities', 'INSERT') as l,
                    has_table_privilege('branches', 'INSERT') as b"
        );
        $this->assertSame([false, false, false], [$grants->t, $grants->l, $grants->b]);

        [$exit, $output] = $this->createTenantCommand('city-care', 'B1', 'owner@citycare.example', 'Owner-pass-2026');

        $this->assertSame(0, $exit, "tenants:create failed: {$output}");
        $this->assertStringNotContainsString('Owner-pass-2026', $output, 'the password is not printed');

        $tenant = $this->tenantBySlug('city-care');
        $this->assertNotNull($tenant, 'the tenant was created');
        $this->assertSame(['unregistered', null], [$tenant->tax_profile, $tenant->paid_through_date]);

        $entities = $this->fixture()->select('select * from legal_entities where tenant_id = ?', [$tenant->id]);
        $this->assertCount(1, $entities, 'one legal entity');
        $branches = $this->fixture()->select('select * from branches where tenant_id = ?', [$tenant->id]);
        $this->assertCount(1, $branches, 'one branch');
        $this->assertSame([$entities[0]->id, 'B1'], [$branches[0]->legal_entity_id, $branches[0]->code]);

        $users = $this->fixture()->select('select * from users where tenant_id = ?', [$tenant->id]);
        $this->assertCount(1, $users, 'the first owner');
        $owner = $users[0];
        $this->assertSame(
            ['owner@citycare.example', 'owner', $entities[0]->id, $branches[0]->id, null],
            [$owner->email, $owner->role, $owner->legal_entity_id, $owner->branch_id, $owner->pin_hash],
        );
        $this->assertNull($owner->disabled_at);
        $this->assertNotSame('Owner-pass-2026', $owner->password_hash, 'the password is stored hashed');
        $this->assertTrue(password_verify('Owner-pass-2026', $owner->password_hash));
        $this->assertFalse(password_verify('owner-pass-2026', $owner->password_hash));

        // A second store is separate, with its own legal entity, branch and owner (same branch code).
        [$exit, $output] = $this->createTenantCommand('bravo-pharmacy', 'B1', 'owner@bravo.example');
        $this->assertSame(0, $exit, "tenants:create failed: {$output}");
        $bravo = $this->tenantBySlug('bravo-pharmacy');
        $this->assertNotNull($bravo);
        $this->assertNotSame($tenant->id, $bravo->id);
        $this->assertSame(['tenants' => 2, 'legal_entities' => 2, 'branches' => 2, 'users' => 2], $this->counts());
        $this->assertSame(1, (int) $this->fixture()->selectOne(
            "select count(*) as n from users u join branches b on b.tenant_id = u.tenant_id and b.id = u.branch_id
             where u.tenant_id = ? and u.role = 'owner' and b.code = 'B1'",
            [$bravo->id],
        )->n);
    }

    public function test_TEN_3_tenants_create_refuses_bad_or_taken_slug(): void
    {
        [$exit, $output] = $this->createTenantCommand('acme', 'B1', 'owner@acme.example');
        $this->assertSame(0, $exit, "tenants:create failed: {$output}");
        $before = $this->counts();
        $this->assertSame(['tenants' => 1, 'legal_entities' => 1, 'branches' => 1, 'users' => 1], $before);

        $bad = [
            'too short' => 'ab',
            'upper case' => 'Acme-Two',
            'underscore' => 'acme_two',
            'dot' => 'acme.two',
            'space' => 'acme two',
            'too long' => str_repeat('a', 31),
            'empty' => '',
            'non-ascii' => 'ačme',
            'starts with a hyphen' => '-acme',
            'ends with a hyphen' => 'acme-', // not a host name, so no certificate for it
        ];
        foreach ($bad as $why => $slug) {
            [$exit] = $this->createTenantCommand($slug, 'B1', "owner+{$why}@other.example");
            $this->assertNotSame(0, $exit, "slug '{$slug}' ({$why}) was accepted");
            $this->assertSame($before, $this->counts(), "slug '{$slug}' ({$why}) wrote rows");
        }

        // A taken slug is refused and leaves nothing behind (no orphan legal entity, branch or user).
        [$exit] = $this->createTenantCommand('acme', 'B2', 'someone@else.example');
        $this->assertNotSame(0, $exit, 'a taken slug was accepted');
        $this->assertSame($before, $this->counts());
        $this->assertSame(0, $this->fixture()->table('users')->where('email', 'someone@else.example')->count());

        // The longest and shortest good slugs are accepted.
        foreach (['a-1', str_repeat('z', 30)] as $i => $slug) {
            [$exit, $output] = $this->createTenantCommand($slug, 'B1', "owner{$i}@good.example");
            $this->assertSame(0, $exit, "slug '{$slug}' was refused: {$output}");
        }
        $this->assertSame(3, $this->counts()['tenants']);
    }

    public function test_TEN_4_new_store_owner_logs_in_on_own_subdomain_only(): void
    {
        [$exit, $output] = $this->createTenantCommand('city-care', 'B1', 'owner@citycare.example', 'City-care-pass');
        $this->assertSame(0, $exit, "tenants:create failed: {$output}");
        [$exit, $output] = $this->createTenantCommand('bravo-pharmacy', 'B1', 'owner@bravo.example', 'Bravo-pass-2026');
        $this->assertSame(0, $exit, "tenants:create failed: {$output}");
        $ownerId = (int) $this->fixture()->selectOne("select id from users where email = 'owner@citycare.example'")->id;

        // On another store's subdomain, the right email and password are refused.
        $this->assertLoginRefused($this->submitLogin('bravo-pharmacy', 'owner@citycare.example', 'City-care-pass'), 'on bravo');

        // A wrong password on its own subdomain is refused.
        $this->assertLoginRefused($this->submitLogin('city-care', 'owner@citycare.example', 'wrong-password'), 'wrong password');

        // On its own subdomain, the new owner logs in and reaches the panel.
        $this->assertLoggedIn($this->submitLogin('city-care', 'owner@citycare.example', 'City-care-pass'), $ownerId, 'own subdomain');
    }

    public function test_SYN_4_paid_through_command_sets_lease_end(): void
    {
        // A store's lease must not be extendable from the store: only the operator command sets it.
        $this->assertFalse(DB::selectOne("select has_column_privilege('tenants', 'paid_through_date', 'UPDATE') as u")->u);

        $acme = $this->makeTenant('acme');
        $this->makeTenant('bravo');
        [$device, $response] = $this->registerDevice($acme, $this->makeUser($acme, 'manager'));
        $leaseKey = $this->publicKeyIn($response, 'lease_public_key');

        $paid = CarbonImmutable::now('Asia/Karachi')->addDays(2)->toDateString();
        [$exit, $output] = $this->paidThroughCommand('acme', $paid);

        $this->assertSame(0, $exit, "tenants:paid-through failed: {$output}");
        $this->assertSame($paid, $this->tenantBySlug('acme')->paid_through_date);
        $this->assertNull($this->tenantBySlug('bravo')->paid_through_date, 'only that store');

        // The next lease ends at the end of the paid-through date plus 7 days of grace, Asia/Karachi.
        $state = $this->state($device)->assertOk();
        $lease = $this->verifiedLease($state, $leaseKey);
        $end = CarbonImmutable::parse($paid.' 00:00:00', 'Asia/Karachi')->addDays(8)->utc()->getTimestampMs();
        $expires = self::instant($lease['expires_at'])->getTimestampMs();
        $this->assertGreaterThanOrEqual($end - 1000, $expires, "expires_at {$lease['expires_at']}");
        $this->assertLessThanOrEqual($end, $expires, "expires_at {$lease['expires_at']}");

        // Refused, and nothing changes: an unknown store, or a date that is not a real Y-m-d date.
        foreach ([['nobody', $paid], ['acme', '2027-02-30'], ['acme', '31/12/2027'], ['acme', 'tomorrow'], ['acme', '']] as [$slug, $date]) {
            [$exit] = $this->paidThroughCommand($slug, $date);
            $this->assertNotSame(0, $exit, "tenants:paid-through {$slug} '{$date}' was accepted");
        }
        $this->assertSame($paid, $this->tenantBySlug('acme')->paid_through_date);
        $this->assertNull($this->tenantBySlug('bravo')->paid_through_date);
        $this->assertSame(0, $this->fixture()->table('tenants')->where('slug', 'nobody')->count());

        // A later date moves the lease end on.
        $later = CarbonImmutable::now('Asia/Karachi')->addDays(4)->toDateString();
        [$exit, $output] = $this->paidThroughCommand('acme', $later);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($later, $this->tenantBySlug('acme')->paid_through_date);
        $lease = $this->verifiedLease($this->state($device)->assertOk(), $leaseKey);
        $end = CarbonImmutable::parse($later.' 00:00:00', 'Asia/Karachi')->addDays(8)->utc()->getTimestampMs();
        $this->assertEqualsWithDelta($end, self::instant($lease['expires_at'])->getTimestampMs(), 1000);
    }

    /**
     * Q-146 (owner, 2026-12-14): the store's name, `tenants.name` (text, not null), is set by
     * tenants:create through the option `--name=` (for example `--name="City Care Pharmacy"`).
     * Without the option the command still creates the store (the earlier tests); what name it
     * then stores is not tested here.
     */
    public function test_TEN_3_tenants_create_sets_store_name(): void
    {
        [$exit, $output] = $this->runCommand('tenants:create', [
            'slug' => 'city-care',
            'branch-code' => 'B1',
            'owner-email' => 'owner@citycare.example',
            '--password' => 'Owner-pass-2026',
            '--name' => 'City Care Pharmacy',
        ]);

        $this->assertSame(0, $exit, "tenants:create failed: {$output}");
        $tenant = $this->tenantBySlug('city-care');
        $this->assertNotNull($tenant, 'the tenant was created');
        $this->assertSame('City Care Pharmacy', $tenant->name);
    }
}
