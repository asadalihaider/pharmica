<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Resources\Quarantine\QuarantineResource;
use App\Filament\Resources\QuickReceives\QuickReceiveResource;
use App\Modules\Reports\StoreDashboard as Figures;
use App\Modules\Stock\UnmatchedQuickReceives;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Dashboard;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/**
 * The first page of a store's back office (PRM-1, PRM-5; Q-258 to Q-260; core-tables.md section
 * 19m), for every user: today's and yesterday's sales, what is owed, the work waiting and the
 * controlled medicines never counted, each only with its permission. Figures come from
 * App\Modules\Reports\StoreDashboard; this page only shows them. No profit, no patient detail.
 */
class StoreDashboard extends Dashboard
{
    use ReportLayout;

    /** Every signed-in user of the store lands here, whatever their permissions. */
    public static function canAccess(): bool
    {
        return true;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Group::make()->schema(fn () => $this->sections())]);
    }

    /** @return list<mixed> */
    private function sections(): array
    {
        $f = app(Figures::class)->figures($this->user());

        $sections = [];
        if ($f['money'] !== null) {
            $sections[] = self::stats('Sales and dues', self::moneyStats($f['money']), 4);
        }
        $waiting = self::waiting($f);
        if ($waiting !== []) {
            $sections[] = self::stats('Work waiting', $waiting, 3);
        }
        if ($f['controlled_uncounted'] !== null) {
            $sections[] = self::prescriptions($f['controlled_uncounted']);
        }

        return $sections !== [] ? $sections : [
            Section::make('Welcome')->schema([
                Text::make('Your work is at the counter: sign in there with your PIN. The owner can give your role more pages here.'),
            ]),
        ];
    }

    /** @return list<Stat> */
    private static function moneyStats(array $m): array
    {
        $day = fn (string $label, array $d) => Stat::make($label, self::money($d['net_takings_paisa']))
            ->url(DailyReport::getUrl(['date' => $d['date']]))
            ->description(self::count($d['bills'], 'bill').($d['returns'] === 0 ? '' : ', '.self::count($d['returns'], 'return or void', 'returns or voids')));

        return [
            $day('Net takings today so far', $m['today']),
            $day('Net takings yesterday', $m['yesterday']),
            Stat::make('Khata owed to you', self::money($m['khata']['owed_paisa']))->url(KhataReport::getUrl())
                ->description('By '.self::count($m['khata']['customers'], 'customer')),
            Stat::make('Owed to distributors', self::money($m['dues']['owed_paisa']))->url(DistributorDues::getUrl())
                ->description('To '.self::count($m['dues']['distributors'], 'distributor')),
        ];
    }

    /** @return list<Stat> only the figures the user may see */
    private static function waiting(array $f): array
    {
        $stats = [];
        if ($f['stock'] !== null) {
            $stock = Stock::getUrl();
            $stats[] = self::warn(Stat::make('Out of stock', $f['stock']['out'])->url($stock)->description('Medicines at zero'), $f['stock']['out'], 'danger');
            $stats[] = self::warn(Stat::make('Negative stock', $f['stock']['negative'])->url($stock)->description('Sold more than recorded'), $f['stock']['negative'], 'danger');
            $stats[] = self::warn(Stat::make('Expiring', $f['stock']['expiring'])->url($stock)->description('Within your expiry margin (estimated)'), $f['stock']['expiring'], 'warning');
            $stats[] = self::warn(Stat::make('Never counted', $f['stock']['uncounted'])->url($stock)->description('Medicines with no opening count'), $f['stock']['uncounted'], 'warning');
        }
        if ($f['deliveries'] !== null) {
            $stats[] = self::warn(
                Stat::make('Deliveries without an invoice', $f['deliveries'])->url(QuickReceiveResource::getUrl())
                    ->description('Received over '.UnmatchedQuickReceives::HOURS.' hours ago'),
                $f['deliveries'], 'warning',
            );
        }
        if ($f['quarantine'] !== null) {
            $stats[] = self::warn(Stat::make('In quarantine', $f['quarantine'])->url(QuarantineResource::getUrl())->description('To release, return or write off'), $f['quarantine'], 'warning');
        }
        if ($f['recalls'] !== null) {
            $stats[] = self::warn(Stat::make('Recalled batches to pull', $f['recalls'])->url(RecallsPage::getUrl())->description('Take them off the shelf'), $f['recalls'], 'danger');
        }
        if ($f['counters'] !== null) {
            ['enrolled' => $enrolled, 'not_syncing' => $behind] = $f['counters'];
            $stats[] = self::warn(
                Stat::make('Counters not syncing', $behind)->url(DeviceResource::getUrl())->description(
                    $enrolled === 0 ? 'No counter enrolled yet' : "Of {$enrolled}, for over ".config('monitoring.unsynced_max_hours').' hours',
                ),
                $behind, 'warning',
            );
        }
        if ($f['reconciliation'] !== null) {
            ['ran_at' => $ranAt, 'differences' => $differences] = $f['reconciliation'];
            $stats[] = self::warn(
                Stat::make('Reconciliation differences', $ranAt === null ? '—' : $differences)->url(ReconciliationPage::getUrl())
                    ->description($ranAt === null ? 'Not run yet' : 'Checked '.Carbon::parse($ranAt)->timezone('Asia/Karachi')->format('j M Y, H:i')),
                $differences, 'danger',
            );
        }

        return $stats;
    }

    /** @param  list<string>  $uncounted */
    private static function prescriptions(array $uncounted): Section
    {
        return Section::make('Prescriptions and controlled medicines')
            ->headerActions([
                Action::make('prescriptions')->label('Prescriptions')->link()->url(PrescriptionsPage::getUrl()),
                Action::make('register')->label('Controlled register')->link()->url(RegisterPage::getUrl()),
                Action::make('substitutions')->label('Substitutions')->link()->url(SubstitutionsPage::getUrl()),
            ])
            ->schema([
                TextEntry::make('controlled_uncounted')->label('Controlled medicines never counted')
                    ->state($uncounted)->listWithLineBreaks()->bulleted()->limitList(10)->expandableLimitedList()
                    ->placeholder('None: every one has been counted.'),
            ]);
    }

    /** @param  list<Stat>  $stats */
    private static function stats(string $heading, array $stats, int $columns): Section
    {
        return Section::make($heading)->schema([Grid::make(['default' => 1, 'sm' => 2, 'xl' => $columns])->schema($stats)]);
    }

    /** Colours a figure's note only when there is something to act on. */
    private static function warn(Stat $stat, int $count, string $color): Stat
    {
        return $count === 0 ? $stat : $stat->descriptionColor($color);
    }

    private static function count(int $n, string $one, ?string $many = null): string
    {
        return number_format($n).' '.($n === 1 ? $one : $many ?? $one.'s');
    }
}
