<?php

namespace App\Filament\Netrex\Pages;

use App\Filament\Forms\PasswordInput;
use App\Filament\Netrex\Pages\Concerns\CallsDesk;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use App\Modules\Tenancy\StoreOperations;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/**
 * Every store's account: billing, activity summary and whether its owner has opened support access
 * (PRM-4, PRM-6, Q-255). A super admin creates stores and changes them; support only looks.
 */
class StoresPage extends Page implements HasTable
{
    use CallsDesk, InteractsWithTable;

    protected static ?string $slug = 'stores';

    protected static ?string $navigationLabel = 'Stores';

    protected static ?string $title = 'Stores';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 10;

    private const SUMMARIES = ['off' => 'Off', 'daily' => 'Daily', 'weekly' => 'Weekly'];

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search): array {
                $stores = collect($this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->stores($by)))->keyBy('slug');
                $search = mb_strtolower(trim((string) $search));

                return $stores->filter(fn (array $s) => $search === '' || str_contains(mb_strtolower($s['name'].' '.$s['slug']), $search))->all();
            })
            ->searchable()
            ->columns([
                TextColumn::make('name')->label('Store')->description(fn (array $record) => $record['slug']),
                TextColumn::make('paid_through_date')->label('Paid through')
                    ->formatStateUsing(fn (string $state) => Carbon::parse($state)->format('j M Y'))->placeholder('Not set'),
                TextColumn::make('billing')->label('Billing')->badge()
                    ->formatStateUsing(fn (string $state) => ['paid' => 'OK', 'due' => 'Payment due', 'unpaid' => 'Unpaid: read-only'][$state])
                    ->color(fn (string $state) => ['paid' => 'success', 'due' => 'warning', 'unpaid' => 'danger'][$state]),
                TextColumn::make('activity_summary')->label('Activity summary')->formatStateUsing(fn (string $state) => self::SUMMARIES[$state]),
                TextColumn::make('support_until')->label('Support access')
                    ->formatStateUsing(fn (string $state, array $record) => 'Until '.self::time($state).($record['support_changes'] ? ' (changes allowed)' : ' (read-only)'))
                    ->placeholder('Closed')->wrap(),
            ])
            ->recordActions([ActionGroup::make([
                Action::make('openStore')->label('Open back office')
                    ->visible(fn (array $record) => $record['support_until'] !== null)
                    ->url(fn (array $record) => request()->getScheme().'://'.$record['slug'].'.'.config('tenancy.product_domain').'/admin', shouldOpenInNewTab: true),
                Action::make('paidThrough')->label('Set paid-through date')
                    ->visible(fn () => self::isSuperAdmin())
                    ->modalDescription(fn (array $record) => "{$record['name']}: the store becomes read-only for new entries after this date and the grace days.")
                    ->fillForm(fn (array $record) => ['date' => $record['paid_through_date']])
                    ->schema([DatePicker::make('date')->label('Paid through')->required()])
                    ->action(fn (array $record, array $data) => $this->desk(
                        fn (NetrexDesk $desk, Staff $by) => $desk->setPaidThrough($by, $record['slug'], substr((string) $data['date'], 0, 10)),
                        "{$record['name']}: paid-through date saved",
                    )),
                Action::make('activitySummary')->label('Set activity summary')
                    ->visible(fn () => self::isSuperAdmin())
                    ->fillForm(fn (array $record) => ['frequency' => $record['activity_summary']])
                    ->schema([
                        Select::make('frequency')->label('Email the owners')->required()->selectablePlaceholder(false)
                            ->options(array_intersect_key(self::SUMMARIES, array_flip(StoreOperations::FREQUENCIES))),
                    ])
                    ->action(fn (array $record, array $data) => $this->desk(
                        fn (NetrexDesk $desk, Staff $by) => $desk->setActivitySummary($by, $record['slug'], (string) $data['frequency']),
                        "{$record['name']}: activity summary saved",
                    )),
            ])], position: RecordActionsPosition::BeforeColumns)
            ->emptyStateHeading('No stores');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createStore')->label('New store')
                ->visible(fn () => self::isSuperAdmin())
                ->modalDescription('Creates the store with its first branch and owner. The owner signs in at the address below with this email and password.')
                ->schema([
                    TextInput::make('name')->label('Store name')->required()->maxLength(100),
                    TextInput::make('slug')->label('Address')->required()->minLength(3)->maxLength(30)->regex('/\A(?!-)[a-z0-9-]+(?<!-)\z/')
                        ->suffix('.'.config('tenancy.product_domain'))
                        ->helperText('Small letters, digits and hyphens, not starting or ending with a hyphen. It cannot be changed later.'),
                    TextInput::make('branch_code')->label('Branch code')->default('B1')->required()->maxLength(10)->helperText('Printed on receipts.'),
                    TextInput::make('owner_email')->label("Owner's email")->email()->required(),
                    PasswordInput::make('password', "Owner's password"),
                ])
                ->action(fn (array $data) => $this->desk(
                    fn (NetrexDesk $desk, Staff $by) => $desk->createStore($by, $data['slug'], $data['branch_code'], $data['owner_email'], $data['password'], $data['name']),
                    "{$data['name']} created",
                )),
        ];
    }
}
