<?php

namespace App\Filament\Netrex\Pages;

use App\Filament\Netrex\Pages\Concerns\CallsDesk;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDashboard;
use App\Modules\Support\NetrexDesk;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/**
 * The super admin's first page (PRM-4, Q-257): stores and billing, counters, catalog work waiting,
 * and what needs attention. No store's sales, stock or khata.
 */
class DashboardPage extends Page
{
    use CallsDesk;

    protected static ?string $slug = 'dashboard';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?string $title = 'Dashboard';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return self::isSuperAdmin();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Group::make()->schema(fn () => $this->sections())]);
    }

    /** @return list<mixed> */
    private function sections(): array
    {
        $f = $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->dashboard($by));
        $stores = StoresPage::getUrl();
        $linking = LinkingPage::getUrl();

        return [
            self::stats([
                Stat::make('Stores', $f['stores']['total'])->url($stores)
                    ->description($f['stores']['no_date'] === 0 ? 'All have a paid-through date' : "{$f['stores']['no_date']} with no paid-through date"),
                self::warn(Stat::make('Payment due', $f['stores']['due'])->url($stores)->description('Past the date, in the grace days'), $f['stores']['due'], 'warning'),
                self::warn(Stat::make('Unpaid', $f['stores']['unpaid'])->url($stores)->description('Read-only for new entries'), $f['stores']['unpaid'], 'danger'),
                Stat::make('Support access open', $f['stores']['support_open'])->url($stores)->description('Stores Netrex can enter now'),
            ]),
            self::stats([
                self::warn(
                    Stat::make('Counters', $f['counters']['enrolled'])
                        ->description(match (true) {
                            $f['counters']['enrolled'] === 0 => 'None enrolled yet',
                            $f['counters']['not_syncing'] === 0 => 'None behind on syncing',
                            default => "{$f['counters']['not_syncing']} not synced for ".config('monitoring.unsynced_max_hours').' hours',
                        }),
                    $f['counters']['not_syncing'], 'warning',
                ),
                self::warn(
                    Stat::make('Waiting to be linked', $f['catalog']['queue'])->url($linking)
                        ->description($f['catalog']['queue_overdue'] === 0 ? 'None past its time' : "{$f['catalog']['queue_overdue']} past the same-day target"),
                    $f['catalog']['queue_overdue'], 'danger',
                ),
                Stat::make('Catalog products', number_format($f['catalog']['products']))->url($linking)
                    ->description(number_format($f['catalog']['unlinked']).' with no concept'),
                Stat::make('Concepts for the pharmacist', number_format($f['catalog']['unclassified']))->url(CatalogFilesPage::getUrl())
                    ->description('Not classified yet'),
            ]),
            Section::make('Needs attention')
                ->description('Found now by the monitoring checks on stores, servers and the linking queue.')
                ->schema([
                    TextEntry::make('attention')->hiddenLabel()->state($f['attention'])->listWithLineBreaks()->bulleted()
                        ->limitList(20)->expandableLimitedList()->placeholder('Nothing. All clear.'),
                ]),
            Section::make('Payments')
                ->description('Paid-through date past, or within '.NetrexDashboard::PAYMENT_DAYS.' days.')
                ->schema([
                    RepeatableEntry::make('payments')->hiddenLabel()->placeholder('None due.')
                        ->state(array_map(fn (array $s) => [
                            'store' => $s['name'],
                            'date' => Carbon::parse($s['paid_through_date'])->format('j M Y'),
                            'state' => ['paid' => 'Coming up', 'due' => 'Payment due', 'unpaid' => 'Unpaid: read-only'][$s['billing']],
                        ], $f['payments']))
                        ->table([TableColumn::make('Store'), TableColumn::make('Paid through'), TableColumn::make('State')])
                        ->schema([
                            TextEntry::make('store'),
                            TextEntry::make('date'),
                            TextEntry::make('state')->badge()->color(fn (string $state) => match ($state) {
                                'Coming up' => 'gray',
                                'Payment due' => 'warning',
                                default => 'danger',
                            }),
                        ]),
                ]),
        ];
    }

    /** @param  list<Stat>  $stats */
    private static function stats(array $stats): Grid
    {
        return Grid::make(['default' => 1, 'sm' => 2, 'xl' => 4])->schema($stats);
    }

    /** Colours a figure's note only when there is something to act on. */
    private static function warn(Stat $stat, int $count, string $color): Stat
    {
        return $count === 0 ? $stat : $stat->descriptionColor($color);
    }
}
