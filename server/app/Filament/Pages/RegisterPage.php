<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Prescriptions\PrescriptionAccess;
use App\Modules\Register\RegisterBook;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The controlled register (SAF-4, SAF-5, STK-7, PRM-5; Q-245, Q-246), for the QP, managers and the
 * owner: the entries without patient details, the controlled medicines never counted, and the
 * print page. Everything goes through App\Modules\Register\RegisterBook.
 */
class RegisterPage extends Page implements HasTable
{
    use InteractsWithTable, ReportLayout {
        ReportLayout::canAccess as private canSeeReports;
    }

    protected static ?string $slug = 'controlled-register';

    protected static ?string $navigationLabel = 'Controlled register';

    protected static ?string $title = 'Controlled register';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && PrescriptionAccess::allows($user);
    }

    public function content(Schema $schema): Schema
    {
        $uncounted = app(RegisterBook::class)->uncounted($this->user());

        return $schema->components([
            Text::make('Every movement of a controlled medicine, numbered as it posts. Your paper register stays the legal record. Patient details are on the printout only, and each printout is logged.'),
            ...($uncounted === [] ? [] : [
                Section::make('Controlled medicines never counted')
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->iconColor('warning')
                    ->description('Count these before you rely on their balance: '.implode(', ', $uncounted).'.'),
            ]),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (int $page, int|string $recordsPerPage, array $filters): LengthAwarePaginator {
                $medicine = $filters['medicine']['value'] ?? null;
                $found = app(RegisterBook::class)->page($this->user(), $page, (int) $recordsPerPage, is_numeric($medicine) ? (int) $medicine : null);

                return $found->setCollection($found->getCollection()->mapWithKeys(fn (object $r) => [$r->id => (array) $r]));
            })
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('medicine')->label('Medicine')->options(fn () => app(RegisterBook::class)->medicines($this->user())),
            ])
            ->columns([
                TextColumn::make('number')->label('No.'),
                TextColumn::make('occurred_at')->label('Date')->formatStateUsing(fn (string $state) => self::time($state))
                    ->description(fn (array $record) => implode(', ', array_filter([
                        $record['late'] ? 'Late, entered '.self::time($record['numbered_at']) : null,
                        $record['reissued'] ? 'Reissued after a restore' : null,
                    ])) ?: null),
                TextColumn::make('medicine')->label('Medicine')->wrap(),
                TextColumn::make('what')->label('Entry')->wrap()
                    ->color(fn (array $record) => $record['kind'] === 'discrepancy' ? 'danger' : null)
                    ->description(fn (array $record) => $record['receipt_number'] ?? (trim("{$record['supplier']} {$record['invoice_number']}") ?: null)),
                TextColumn::make('batch')->label('Batch')->placeholder('—'),
                TextColumn::make('quantity_base_units')->label('Units')->alignEnd()
                    ->formatStateUsing(fn (int|string $state) => (int) $state > 0 ? "+{$state}" : (string) $state),
                TextColumn::make('balance_base_units')->label('Balance')->alignEnd()
                    ->description(fn (array $record) => $record['counted'] ? null : 'Not counted'),
            ])
            ->emptyStateHeading('No controlled medicine has moved yet');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printRegister')
                ->label('Print')
                ->icon(Heroicon::OutlinedPrinter)
                ->modalDescription('Entries by the day they were numbered, so a day that is over always prints the same. The printout shows patient details and is logged.')
                ->modalSubmitActionLabel('Open print page')
                ->schema([
                    DatePicker::make('from')->label('From')->required()->default(self::today())->maxDate(self::today()),
                    DatePicker::make('to')->label('To')->required()->default(self::today())->maxDate(self::today())->afterOrEqual('from'),
                    Select::make('product')->label('Medicine')->placeholder('All controlled medicines')
                        ->options(fn () => app(RegisterBook::class)->medicines($this->user())),
                ])
                ->action(function (array $data): void {
                    [$from, $to] = [self::date($data['from'], self::today()), self::date($data['to'], self::today())];
                    if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) >= RegisterBook::MAX_PRINT_DAYS) {
                        throw ValidationException::withMessages(['mountedActions.0.data.to' => 'Print up to '.RegisterBook::MAX_PRINT_DAYS.' days at a time.']);
                    }
                    $this->redirect(url('/admin/controlled-register/print').'?'.http_build_query(array_filter(['from' => $from, 'to' => $to, 'product' => $data['product'] ?? null])));
                }),
        ];
    }

    private static function time(string $at): string
    {
        return Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a');
    }
}
