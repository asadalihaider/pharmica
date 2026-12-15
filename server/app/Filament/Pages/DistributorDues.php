<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Modules\Reports\Reports;
use App\Modules\Stock\ReceivingAccess;
use App\Modules\Stock\SupplierPayments;
use App\Modules\Users\Permissions;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * What the store owes each distributor (ACC-1; Q-182), owner and manager only, with a statement
 * per distributor and payments recorded against them.
 */
class DistributorDues extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'distributor-dues';

    protected static ?string $navigationLabel = 'Distributor dues';

    protected static ?string $title = 'Distributor dues';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 4;

    #[Url]
    public ?string $supplier = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([Group::make()->schema(fn () => $this->report())]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('recordPayment')
                ->label('Record payment')
                ->visible(fn () => ReceivingAccess::allows($this->user(), Permissions::SUPPLIER_PAYMENTS))
                ->schema([
                    Select::make('supplier_id')->label('Distributor')->required()->searchable()
                        ->options(fn () => array_column(app(Reports::class)->dues(user: $this->user()), 'supplier', 'supplier_id'))
                        ->default(fn () => $this->supplier === null ? null : (int) $this->supplier),
                    TextInput::make('amount')->label('Amount (Rs)')->prefix('Rs')->required()->regex('/^\d{1,9}(\.\d{1,2})?$/'),
                    DatePicker::make('paid_on')->label('Paid on')->required()->native(false)->displayFormat('j M Y')->maxDate(self::today())->default(self::today()),
                    Select::make('method')->label('Paid by')->required()->options(array_combine(SupplierPayments::METHODS, array_map('ucfirst', SupplierPayments::METHODS))),
                    TextInput::make('reference')->label('Reference (cheque or transfer number)')->maxLength(100),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        app(SupplierPayments::class)->record(
                            (int) $data['supplier_id'], (int) BatchFields::paisa((string) $data['amount']), (string) $data['paid_on'],
                            (string) $data['method'], blank($data['reference'] ?? null) ? null : (string) $data['reference'], $this->user(),
                        );
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                        $action->halt();
                    }
                    Notification::make()->success()->title('Payment recorded')->send();
                }),
        ];
    }

    /** @return list<mixed> */
    private function report(): array
    {
        $reports = app(Reports::class);
        $dues = $reports->dues(user: $this->user());
        $sections = [
            Section::make('What the store owes')->schema([
                self::figures('owed', ['Total owed' => self::money(array_sum(array_column($dues, 'balance_paisa'))), 'Distributors' => (string) count($dues)], 2),
                self::rows('dues', ['supplier' => 'Distributor', 'owed' => 'Owed', 'last' => 'Last payment', 'statement' => ''], array_map(fn ($d) => [
                    'supplier' => $d['supplier'],
                    'owed' => self::money($d['balance_paisa']),
                    'last' => $d['last_payment_on'] === null ? null : self::money($d['last_payment_paisa']).' on '.self::day($d['last_payment_on']),
                    'statement' => (string) $d['supplier_id'],
                ], $dues), 'No distributors yet.')->schema([
                    TextEntry::make('supplier'),
                    TextEntry::make('owed'),
                    TextEntry::make('last')->placeholder('—'),
                    TextEntry::make('statement')->formatStateUsing(fn () => 'Statement')->color('primary')
                        ->url(fn (string $state) => self::getUrl(['supplier' => (int) $state])),
                ]),
            ]),
        ];

        $chosen = $this->supplier === null ? null : array_values(array_filter($dues, fn ($d) => $d['supplier_id'] === (int) $this->supplier))[0] ?? null;
        if ($chosen !== null) {
            $sections[] = Section::make('Statement: '.$chosen['supplier'])
                ->description('Invoices add to what is owed; credits and payments take it off.')
                ->schema([self::rows('statement', ['date' => 'Date', 'kind' => 'What', 'reference' => 'Reference', 'amount' => 'Amount', 'balance' => 'Owed after'], array_map(fn ($s) => [
                    'date' => self::day($s['date']), 'kind' => ucfirst($s['kind']), 'reference' => $s['reference'],
                    'amount' => self::money($s['amount_paisa']), 'balance' => self::money($s['balance_paisa']),
                ], $reports->statement($chosen['supplier_id'], user: $this->user())), 'Nothing yet.')]);
        }

        return $sections;
    }
}
