<?php

namespace Tests\Feature\Setup;

use Illuminate\Support\Facades\Artisan;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 21: staff identity on Netrex operator commands (PRM-4, AUD-1; Q-193, Q-197;
 * core-tables.md audit_events.server_login).
 *
 * Every operator command that changes a tenant takes `--staff=<email>` of an enabled staff user:
 * tenants:create, tenants:paid-through, tenant:activity-summary, devices:enrolment-code and
 * users:set-pin. Its audit event carries `staff_user_id` and `server_login`, the operating-system
 * user running the command. An unknown or disabled email is refused, changes nothing, and for a
 * known store writes a refused event (reason `unknown_staff` or `disabled_staff`). catalog:import
 * changes no store but takes `--staff` too. staff:create and staff:disable need a super admin;
 * staff:create needs no `--staff` while no staff user exists. `server_login` is part of the
 * chained hash line when not null.
 */
class OperatorStaffTest extends TestCase
{
    use AuditFixtures, CostingFixtures, DeviceFixtures, StoreSetupFixtures;

    private array $acme;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->owner = $this->makeUser($this->acme, 'owner', 'owner@acme.example');
        $this->fixture()->update('update users set pin_hash = null where id = ?', [$this->owner]);
    }

    private static function login(): string
    {
        return posix_getpwuid(posix_geteuid())['name'];
    }

    /** The tenant commands, each as [name, arguments without --staff, a check that it changed the store]. */
    private function tenantCommands(): array
    {
        $tenant = (string) $this->acme['tenant_id'];

        return [
            ['tenants:paid-through', ['slug' => 'acme', 'date' => '2027-01-31'],
                fn () => $this->fixture()->selectOne('select paid_through_date from tenants where id = ?', [$tenant])->paid_through_date === '2027-01-31'],
            ['tenant:activity-summary', ['--tenant' => 'acme', '--frequency' => 'weekly'],
                fn () => $this->fixture()->selectOne('select activity_summary from tenants where id = ?', [$tenant])->activity_summary === 'weekly'],
            ['devices:enrolment-code', ['tenant' => $tenant, 'branch' => (string) $this->acme['branch_id'], '--user' => (string) $this->owner],
                fn () => (int) $this->fixture()->selectOne('select count(*) as n from enrolment_codes')->n === 1],
            ['users:set-pin', ['tenant' => $tenant, 'email' => 'owner@acme.example', '--pin' => '4826'],
                fn () => $this->fixture()->selectOne('select pin_hash from users where id = ?', [$this->owner])->pin_hash !== null],
        ];
    }

    private function exitOf(string $command, array $arguments): int
    {
        try {
            return Artisan::call($command, $arguments);
        } catch (\Throwable) {
            return 1;
        }
    }

    public function test_PRM_4_operator_commands_require_enabled_staff(): void
    {
        $ali = $this->staffUser('ali@netrex.example', 'support');

        foreach ($this->tenantCommands() as [$command, $arguments, $changed]) {
            $this->assertNotSame(0, $this->exitOf($command, $arguments), "{$command} without --staff");
            $this->assertFalse($changed(), "{$command} without --staff changed nothing");

            $this->assertSame(0, $this->exitOf($command, $arguments + ['--staff' => 'ali@netrex.example']), "{$command}: ".Artisan::output());
            $this->assertTrue($changed(), "{$command} with --staff");
        }

        // A store is created under a staff member too, and its first event names them.
        $this->assertNotSame(0, $this->exitOf('tenants:create', ['slug' => 'bravo', 'branch-code' => 'B1', 'owner-email' => 'o@bravo.example', '--password' => 'Str0ng-owner-pass']));
        $this->assertNull($this->tenantBySlug('bravo'));
        $this->assertSame(0, $this->exitOf('tenants:create', ['slug' => 'bravo', 'branch-code' => 'B1', 'owner-email' => 'o@bravo.example', '--password' => 'Str0ng-owner-pass', '--staff' => 'ali@netrex.example']));
        $bravo = $this->tenantBySlug('bravo');
        $events = $this->fixture()->select('select * from audit_events where tenant_id = ?', [$bravo->id]);
        $this->assertNotEmpty($events, 'the new store has an audit event');
        $this->assertSame([$ali, self::login()], [(int) $events[0]->staff_user_id, $events[0]->server_login]);

        // The global catalog import names a staff member as well.
        $file = $this->csvFile("gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa\n8964000000017,Panadol 500mg,GSK,,10,1000,800\n");
        $this->assertNotSame(0, $this->exitOf('catalog:import', ['file' => $file]));
        $this->assertSame(0, $this->exitOf('catalog:import', ['file' => $file, '--staff' => 'ali@netrex.example']), Artisan::output());
    }

    public function test_PRM_4_unknown_or_disabled_staff_refused_and_logged(): void
    {
        $this->staffUser('gone@netrex.example', 'super_admin');
        $this->fixture()->update("update staff_users set disabled_at = now() where email = 'gone@netrex.example'");

        foreach ($this->tenantCommands() as [$command, $arguments, $changed]) {
            foreach (['nobody@netrex.example' => 'unknown_staff', 'gone@netrex.example' => 'disabled_staff'] as $email => $reason) {
                $before = count($this->auditEvents($this->acme));
                $this->assertNotSame(0, $this->exitOf($command, $arguments + ['--staff' => $email]), "{$command} as {$email}");
                $this->assertFalse($changed(), "{$command} as {$email} changed nothing");

                $events = array_slice($this->auditEvents($this->acme), $before);
                $this->assertCount(1, $events, "{$command} as {$email}: one refusal");
                $this->assertSame(['refused', $reason, null, self::login()], [$events[0]->outcome, $events[0]->reason, $events[0]->staff_user_id, $events[0]->server_login]);
                $this->assertStringContainsString($email, (string) $events[0]->after, 'the email given is kept');
            }
        }
    }

    public function test_PRM_4_first_staff_create_needs_no_staff(): void
    {
        $create = fn (string $email, string $role, array $extra = []) => $this->exitOf('staff:create', ['--email' => $email, '--name' => 'X', '--role' => $role, '--password' => 'Pass-word-123'] + $extra);

        $this->assertSame(0, $create('first@netrex.example', 'super_admin'), 'the first staff user bootstraps');
        $this->assertNotSame(0, $create('second@netrex.example', 'support'), 'then --staff is required');
        $this->staffUser('ali@netrex.example', 'support');
        $this->assertNotSame(0, $create('second@netrex.example', 'support', ['--staff' => 'ali@netrex.example']), 'a support user cannot add staff');
        $this->assertSame(0, $create('second@netrex.example', 'support', ['--staff' => 'first@netrex.example']));
        $this->assertSame(3, (int) $this->fixture()->selectOne('select count(*) as n from staff_users')->n);

        $this->assertNotSame(0, $this->exitOf('staff:disable', ['--email' => 'second@netrex.example']));
        $this->assertNotSame(0, $this->exitOf('staff:disable', ['--email' => 'second@netrex.example', '--staff' => 'ali@netrex.example']));
        $this->assertSame(0, $this->exitOf('staff:disable', ['--email' => 'second@netrex.example', '--staff' => 'first@netrex.example']));
        $this->assertNotNull($this->fixture()->selectOne("select disabled_at from staff_users where email = 'second@netrex.example'")->disabled_at);
    }

    public function test_AUD_1_operator_command_records_staff_and_server_login(): void
    {
        $ali = $this->staffUser('ali@netrex.example', 'support');

        foreach ($this->tenantCommands() as [$command, $arguments]) {
            $before = count($this->auditEvents($this->acme));
            $this->assertSame(0, $this->exitOf($command, $arguments + ['--staff' => 'ali@netrex.example']), $command);

            $events = array_slice($this->auditEvents($this->acme), $before);
            $this->assertNotEmpty($events, "{$command} writes an audit event");
            foreach ($events as $event) {
                $this->assertSame([$ali, self::login(), 'done'], [(int) $event->staff_user_id, $event->server_login, $event->outcome], "{$command}: {$event->action}");
            }
        }

        // A back-office event has no server login.
        $this->assertNull($this->fixture()->selectOne("select server_login from audit_events where action = 'sign_in' limit 1")?->server_login);
    }

    public function test_AUD_1_server_login_hashed_only_when_present(): void
    {
        $this->staffUser('ali@netrex.example', 'support');
        $this->exitOf('tenants:paid-through', ['slug' => 'acme', 'date' => '2027-01-31', '--staff' => 'ali@netrex.example']);
        $event = $this->fixture()->selectOne("select id from audit_events where server_login is not null order by id desc limit 1")->id;
        $plain = $this->fixture()->selectOne(
            "insert into audit_events (tenant_id, legal_entity_id, branch_id, actor_user_id, action, outcome)
             values (?, ?, ?, ?, 'user.role', 'done') returning id",
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->acme['branch_id'], $this->owner],
        )->id;
        $this->fixture()->update("update audit_events set occurred_at = '2026-12-12 12:00:00+05' where id in (?, ?)", [$event, $plain]);
        $this->artisan('audit:chain', ['--today' => '2026-12-15'])->assertSuccessful();
        $this->artisan('audit:verify', ['--tenant' => 'acme'])->assertSuccessful();

        // A changed login is caught.
        $this->fixture()->update("update audit_events set server_login = 'someone-else' where id = ?", [$event]);
        $this->artisan('audit:verify', ['--tenant' => 'acme'])->expectsOutputToContain('2026-12-12')->assertFailed();
        $this->fixture()->update('update audit_events set server_login = ? where id = ?', [self::login(), $event]);
        $this->artisan('audit:verify', ['--tenant' => 'acme'])->assertSuccessful();

        // So is a login added to a row that had none.
        $this->fixture()->update("update audit_events set server_login = 'added-later' where id = ?", [$plain]);
        $this->artisan('audit:verify', ['--tenant' => 'acme'])->expectsOutputToContain('2026-12-12')->assertFailed();
    }
}
