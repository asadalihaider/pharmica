<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportHtml;
use App\Modules\Reports\Reports;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use UnitEnum;

/** Returns, exchanges, voids and cancellations over business dates (Q-167), owner and manager only. */
class ReturnsReport extends Page
{
    use ReportHtml;

    protected static ?string $slug = 'returns-report';

    protected static ?string $navigationLabel = 'Returns report';

    protected static ?string $title = 'Returns report';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 2;

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(2)->schema([
                DatePicker::make('from')->label('From')->native(false)->displayFormat('j M Y')->live(),
                DatePicker::make('to')->label('To')->native(false)->displayFormat('j M Y')->live(),
            ]),
            Html::make(fn () => $this->report()),
        ]);
    }

    private function report(): string
    {
        $to = self::date($this->to, self::today());
        $from = self::date($this->from, Carbon::parse($to)->subDays(6)->format('Y-m-d'));
        $r = app(Reports::class)->returns($from, $to, user: $this->user());

        $html = '<p>'.e(self::day($from).' to '.self::day($to)).': '.e((string) $r['total']['count']).' documents, '.e(self::money($r['total']['refund_paisa'])).' refunded.</p>';
        $html .= self::heading('Documents');
        $html .= self::table(['Date', 'Kind', 'Receipt', 'Original', 'Counter', 'Cashier', 'Approved by', 'Cash', 'Khata', 'Flags', 'Reason'], array_map(fn ($x) => [
            self::day($x['business_date']), ucfirst($x['kind']), (string) $x['receipt_number'], (string) $x['original_receipt'], (string) $x['counter'], $x['cashier'],
            $x['approver'] ?? '—', self::money($x['refund_cash_paisa']), self::money($x['refund_khata_paisa']), implode(', ', $x['flags']), (string) $x['reason'],
        ], $r['rows']));
        $html .= self::heading('By day');
        $html .= self::table(['Date', 'Documents', 'Refunded'], array_map(fn ($d, $x) => [self::day($d), (string) $x['count'], self::money($x['refund_paisa'])], array_keys($r['by_day']), $r['by_day']));
        $html .= self::heading('By cashier');
        $html .= self::table(['Cashier', 'Documents', 'Refunded'], array_map(fn ($c, $x) => [(string) $c, (string) $x['count'], self::money($x['refund_paisa'])], array_keys($r['by_cashier']), $r['by_cashier']));

        return $html;
    }
}
