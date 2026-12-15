<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportHtml;
use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Modules\Reports\Reports;
use App\Modules\Stock\SupplierPayments;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * What the store owes each distributor (ACC-1; Q-182), owner and manager only, with a statement
 * per distributor and payments recorded against them.
 */
class DistributorDues extends Page
{
    use ReportHtml;

    protected static ?string $slug = 'distributor-dues';

    protected static ?string $navigationLabel = 'Distributor dues';

    protected static ?string $title = 'Distributor dues';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 4;

    #[Url]
    public ?string $supplier = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(fn () => $this->report())]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('recordPayment')
                ->label('Record payment')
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

    private function report(): string
    {
        $reports = app(Reports::class);
        $dues = $reports->dues(user: $this->user());
        $html = self::table(['Distributor', 'Owed', 'Last payment', ''], array_map(fn ($d) => [
            $d['supplier'], self::money($d['balance_paisa']),
            $d['last_payment_on'] === null ? '—' : self::money($d['last_payment_paisa']).' on '.self::day($d['last_payment_on']),
            new HtmlString('<a class="text-primary-600 underline" href="'.e(self::getUrl(['supplier' => $d['supplier_id']])).'">Statement</a>'),
        ], $dues), 'No distributors yet.');
        $html .= '<p class="mt-2 text-sm">Total owed: '.e(self::money(array_sum(array_column($dues, 'balance_paisa')))).'</p>';

        $chosen = $this->supplier === null ? null : array_values(array_filter($dues, fn ($d) => $d['supplier_id'] === (int) $this->supplier))[0] ?? null;
        if ($chosen !== null) {
            $html .= self::heading('Statement: '.$chosen['supplier']);
            $html .= self::table(['Date', 'What', 'Reference', 'Amount', 'Balance'], array_map(fn ($s) => [
                self::day($s['date']), ucfirst($s['kind']), (string) $s['reference'], self::money($s['amount_paisa']), self::money($s['balance_paisa']),
            ], $reports->statement($chosen['supplier_id'], user: $this->user())), 'Nothing yet.');
        }

        return $html;
    }
}
