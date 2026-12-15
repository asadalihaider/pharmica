<?php

namespace Tests\Feature\Setup;

use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Modules\Devices\EnrolmentCodes;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * The devices screen in the Filament admin panel: one-time enrolment codes, shown once (owners for
 * any branch, managers for their own branch), and a read-only list of the branch's devices with last
 * sync and journal status (SYN-7, SYN-3, TEN-3; core-tables.md devices and enrolment_codes;
 * sync-api.yaml /devices/register; Q-023, Q-024, Q-026, Q-112). Resource, page and action names:
 * StoreSetupFixtures.
 */
class DeviceScreensTest extends TestCase
{
    use CostingFixtures;
    use DeviceFixtures;
    use StoreSetupFixtures;

    private array $acme;

    private array $b2;

    private int $owner;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->b2 = $this->makeBranch($this->acme, 'B2');
        $this->owner = $this->makeUser($this->acme, 'owner');
        $this->manager = $this->makeUser($this->acme, 'manager');
    }

    /**
     * Creates an enrolment code on the devices screen as the user and returns the codes the
     * notifications showed.
     *
     * @return list<string>
     */
    private function createCodeOnScreen(int $userId, array $data, bool $expectErrors = false): array
    {
        return $this->onPanel($this->acme, $userId, function () use ($data, $expectErrors) {
            $page = Livewire::test(ListDevices::class)->callAction('createEnrolmentCode', data: $data);
            if (! $expectErrors) {
                $page->assertHasNoActionErrors();
            }

            return self::enrolmentCodesIn(implode(' ', $this->notificationTexts()));
        });
    }

    public function test_SYN_7_owner_creates_enrolment_code_shown_once(): void
    {
        // The owner enrols a new counter into B2.
        $codes = $this->createCodeOnScreen($this->owner, ['branch_id' => $this->b2['branch_id'], 'device_id' => null]);

        $this->assertCount(1, $codes, 'the new code is shown');
        $code = $codes[0];
        $rows = $this->enrolmentRows();
        $this->assertCount(1, $rows);
        $this->assertSame(
            [$this->acme['tenant_id'], $this->acme['legal_entity_id'], $this->b2['branch_id'], $this->owner, null, null],
            [$rows[0]->tenant_id, $rows[0]->legal_entity_id, $rows[0]->branch_id, $rows[0]->created_by_user_id, $rows[0]->device_id, $rows[0]->used_at],
        );

        // Only its peppered hash is stored (Q-024); the code is in no column.
        $this->assertSame(
            bin2hex(EnrolmentCodes::hash($code)),
            $this->fixture()->selectOne("select encode(code_hash, 'hex') as h from enrolment_codes where id = ?", [$rows[0]->id])->h,
        );
        $this->assertSame(0, (int) $this->fixture()->selectOne(
            'select count(*) as n from enrolment_codes e where strpos(row_to_json(e)::text, ?) > 0',
            [$code],
        )->n);

        // Opening the screen again does not show it.
        $this->assertStringNotContainsString($code, $this->pageText($this->acme, $this->owner, '/admin/devices'));

        // The code enrols a new counter into B2 (SYN-3).
        $response = $this->register($code, sodium_crypto_sign_keypair());
        $response->assertOk()->assertJsonPath('branch_code', 'B2')->assertJsonPath('install_epoch', 1);

        // Bound to an existing counter, the code re-enrols it (Q-023).
        $w1 = $this->makeDevice($this->acme, 'W1');
        $bound = $this->createCodeOnScreen($this->owner, ['branch_id' => $this->acme['branch_id'], 'device_id' => $w1['device_id']]);
        $this->assertCount(1, $bound);
        $this->assertNotSame($code, $bound[0]);
        $row = $this->enrolmentRows()[1];
        $this->assertSame([$this->acme['branch_id'], $w1['device_id']], [$row->branch_id, $row->device_id]);
        $this->register($bound[0], sodium_crypto_sign_keypair())
            ->assertOk()
            ->assertJsonPath('device_id', $w1['device_id'])
            ->assertJsonPath('install_epoch', 2);
    }

    public function test_SYN_7_manager_enrols_only_into_own_branch(): void
    {
        $b2Device = $this->makeDevice($this->b2, 'W1');

        // Their own branch: allowed.
        $codes = $this->createCodeOnScreen($this->manager, ['branch_id' => $this->acme['branch_id'], 'device_id' => null]);
        $this->assertCount(1, $codes);
        $this->assertSame([$this->acme['branch_id']], array_map(fn ($r) => $r->branch_id, $this->enrolmentRows()));

        // Another branch, directly or through a device of that branch: no code is created (Q-112).
        // (The screen may refuse the branch or never offer it; either way nothing is created for B2.)
        $this->createCodeOnScreen($this->manager, ['branch_id' => $this->b2['branch_id'], 'device_id' => null], expectErrors: true);
        $this->createCodeOnScreen($this->manager, ['branch_id' => $this->b2['branch_id'], 'device_id' => $b2Device['device_id']], expectErrors: true);
        $this->assertSame(0, $this->fixture()->table('enrolment_codes')->where('branch_id', $this->b2['branch_id'])->count());
        $this->assertSame(0, $this->fixture()->table('enrolment_codes')->whereNotNull('device_id')->count());

        // The owner may enrol into B2.
        $this->assertCount(1, $this->createCodeOnScreen($this->owner, ['branch_id' => $this->b2['branch_id'], 'device_id' => null]));
        $this->assertSame(1, $this->fixture()->table('enrolment_codes')->where('branch_id', $this->b2['branch_id'])->count());
    }

    public function test_SYN_9_devices_screen_shows_shell_version_and_outdated(): void
    {
        $w1 = $this->makeDevice($this->acme, 'W1');
        $w2 = $this->makeDevice($this->acme, 'W2');
        $this->fixture()->update("update devices set shell_version = '0.13.0', shelf_mrp_since_xid = pg_current_xact_id() where id = ?", [$w1['device_id']]);
        $this->fixture()->update("update devices set shell_version = '0.12.0' where id = ?", [$w2['device_id']]);

        $text = $this->pageText($this->acme, $this->owner, '/admin/devices');

        $this->assertStringContainsString('0.13.0', $text);
        $this->assertStringContainsString('0.12.0', $text);
        // W2 lacks the price fix (Q-176): it gets no batches and prices at the reference MRP.
        $this->assertSame(1, substr_count($text, 'Needs update'), 'only W2 is outdated');
        $this->assertMatchesRegularExpression('/W2.*Needs update/s', $text);
    }

    public function test_SYN_7_device_list_shows_last_sync_and_journal_status(): void
    {
        $w1 = $this->makeDevice($this->acme, 'W1');
        $w2 = $this->makeDevice($this->acme, 'W2');
        $w7 = $this->makeDevice($this->b2, 'W7');
        $bravo = $this->makeTenant('bravo');
        $w9 = $this->makeDevice($bravo, 'W9');
        $set = fn (array $device, string $syncedAt, string $journal) => $this->fixture()->update(
            'update devices set last_synced_at = ?::timestamptz, journal_status = ?, journal_status_since = ?::timestamptz,
                    journal_status_reported_at = ?::timestamptz where id = ?',
            [$syncedAt, $journal, $syncedAt, $syncedAt, $device['device_id']],
        );
        // Shown in Asia/Karachi (UTC+5).
        $set($w1, '2026-12-10T09:15:00Z', 'failing');
        $set($w2, '2026-12-11T04:00:00Z', 'ok');
        $set($w7, '2026-12-08T03:33:00Z', 'missing');
        $set($w9, '2026-12-07T02:22:00Z', 'missing');

        $text = $this->pageText($this->acme, $this->manager, '/admin/devices');

        $this->assertMatchesRegularExpression('/\bW1\b/', $text);
        $this->assertMatchesRegularExpression('/\bW2\b/', $text);
        $this->assertStringContainsString('2026-12-10 14:15', $text, "W1's last sync");
        $this->assertStringContainsString('2026-12-11 09:00', $text, "W2's last sync");
        $this->assertMatchesRegularExpression('/\bfailing\b/i', $text, "W1's journal status");
        $this->assertMatchesRegularExpression('/\bok\b/i', $text, "W2's journal status");

        // A manager sees only their own branch's devices; nobody sees another tenant's.
        $this->assertDoesNotMatchRegularExpression('/\bW7\b/', $text, 'B2 device');
        $this->assertStringNotContainsString('2026-12-08 08:33', $text);
        $this->assertDoesNotMatchRegularExpression('/\bmissing\b/i', $text);
        $this->assertDoesNotMatchRegularExpression('/\bW9\b/', $text, "another tenant's device");
        $this->assertStringNotContainsString('2026-12-07 07:22', $text);

        // The list is read-only: no device is retired or edited from it (Q-112).
        $this->assertSame(404, $this->statusFor($this->acme, $this->owner, "/admin/devices/{$w1['device_id']}/edit"));
        $this->assertSame(404, $this->statusFor($this->acme, $this->owner, '/admin/devices/create'));
    }
}
