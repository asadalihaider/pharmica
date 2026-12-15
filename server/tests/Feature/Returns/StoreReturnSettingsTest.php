<?php

namespace Tests\Feature\Returns;

use App\Filament\Pages\StoreSettings;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Owner testing slice 12 (2026-12-15): the return window (RET-1, Q-163) and the branch code that
 * starts every receipt number (SYN-3, Q-164) are set by the owner on the store screen.
 *
 * Store screen (`StoreSettings`, owner only) fields: `return_window_days` (whole days, 1 to 90,
 * default 90), sent to devices as `return_window_days`; `branch_code` (1 to 6 letters or digits,
 * saved in capitals, unique in the store, default `B1`), sent to devices as `branch_code`.
 */
class StoreReturnSettingsTest extends TestCase
{
    use CostingFixtures, DeviceFixtures, LedgerFixtures, ReturnFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        $this->owner = $this->makeUser($this->acme, 'owner');
    }

    private function shown(string $field): string
    {
        return (string) $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)->get("data.{$field}"));
    }

    private function save(array $data): mixed
    {
        return $this->onPanel($this->acme, $this->owner, fn () => Livewire::test(StoreSettings::class)->fillForm($data)->call('save'));
    }

    public function test_RET_1_return_window_set_in_store_settings_and_sent_to_devices(): void
    {
        $this->assertSame('90', $this->shown('return_window_days'));
        $this->assertSame(90, $this->state($this->device)->json('return_window_days'), 'default 90 days');

        $this->save(['return_window_days' => 30])->assertHasNoFormErrors();
        $this->assertSame('30', $this->shown('return_window_days'));
        $this->assertSame(30, $this->state($this->device)->json('return_window_days'));

        foreach ([0, 91, -1, '7.5', 'week', ''] as $bad) {
            $this->save(['return_window_days' => $bad])->assertHasFormErrors(['return_window_days']);
            $this->assertSame('30', $this->shown('return_window_days'));
        }
        $this->save(['return_window_days' => 1])->assertHasNoFormErrors();
        $this->assertSame(1, $this->state($this->device)->json('return_window_days'));
    }

    public function test_SYN_3_branch_code_renamed_in_store_settings_and_sent_to_devices(): void
    {
        $this->assertSame('B1', $this->shown('branch_code'));
        $this->assertSame('B1', $this->state($this->device)->json('branch_code'));

        // Saved in capitals.
        $this->save(['branch_code' => 'dha2'])->assertHasNoFormErrors();
        $this->assertSame('DHA2', $this->shown('branch_code'));
        $this->assertSame('DHA2', $this->state($this->device)->json('branch_code'));
        $this->assertSame('DHA2', DB::connection('pgsql_fixture')->selectOne('select code from branches where id = ?', [$this->acme['branch_id']])->code);

        foreach (['', 'TOOLONG7', 'D-HA', 'D HA', 'دکان'] as $bad) {
            $this->save(['branch_code' => $bad])->assertHasFormErrors(['branch_code']);
            $this->assertSame('DHA2', $this->shown('branch_code'));
        }

        // Another store's branch code is not touched and may be the same.
        $bravo = $this->makeTenant('bravo');
        $this->save(['branch_code' => 'B1'])->assertHasNoFormErrors();
        $this->assertSame(['B1', 'B1'], array_map(
            fn (object $b) => $b->code,
            DB::connection('pgsql_fixture')->select('select code from branches where id in (?, ?) order by id', [$this->acme['branch_id'], $bravo['branch_id']]),
        ));
    }
}
