<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportHtml;
use App\Modules\Reports\Reports;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The daily report by business date (ACC-5; Q-181), owner and manager only. An open day shows
 * what has posted so far; a closed day keeps its figures and lists documents that came in late.
 */
class DailyReport extends Page
{
    use ReportHtml;

    protected static ?string $slug = 'daily-report';

    protected static ?string $navigationLabel = 'Daily report';

    protected static ?string $title = 'Daily report';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    #[Url]
    public ?string $date = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('date')->label('Business date')->native(false)->displayFormat('j M Y')->maxDate(self::today())->live(),
            Html::make(fn () => $this->report()),
        ]);
    }

    private function report(): string
    {
        $date = self::date($this->date, self::today());
        $r = app(Reports::class)->daily($date, user: $this->user());

        $status = $r['status'] === 'open'
            ? 'Open: figures so far.'
            : 'Closed '.($r['closed_by'] === 'timeout' ? 'after two nights' : 'with every shift closed').'.';
        $html = '<p class="text-lg font-semibold">'.e(self::day($date)).'</p><p>'.e($status).'</p>';
        if ($r['open_shifts'] !== []) {
            $html .= '<p class="text-sm text-warning-600">Shifts still open when it closed: '.e(implode(', ', array_column($r['open_shifts'], 'counter'))).'.</p>';
        }

        $html .= self::heading('Takings');
        $html .= self::totals($r);

        $html .= self::heading('By counter');
        $html .= self::table(['Counter', 'Cashier', 'Sales', 'Net'], array_map(fn ($c) => [
            (string) $c['counter'], $c['cashier'], (string) $c['sales'], self::money($c['net_paisa']),
        ], $r['by_counter']));

        $html .= self::heading('Shift closings');
        $html .= self::table(['Counter', 'Cashier', 'Expected cash', 'Counted', 'Variance'], array_map(fn ($s) => [
            $s['counter'], $s['cashier'], self::money($s['expected_cash_paisa']), self::money($s['counted_cash_paisa']), self::money($s['variance_paisa']),
        ], $r['shifts']));

        $html .= self::heading('Flagged');
        $html .= self::table(['Document', 'Receipt', 'Flags'], array_map(fn ($f) => [
            str_replace('_', ' ', $f['doc_type']), (string) $f['receipt_number'], implode(', ', $f['codes']),
        ], $r['flagged']));

        if ($r['status'] === 'closed') {
            $html .= self::heading('Came in after the day closed');
            if ($r['late']['count'] > 0) {
                $html .= self::totals($r['late']);
            }
            $html .= self::table(['Document', 'Receipt', 'Counter', 'Posted'], array_map(fn ($d) => [
                str_replace('_', ' ', $d['doc_type']), (string) $d['receipt_number'], (string) $d['counter'], (string) $d['posted_at'],
            ], $r['late']['documents']));
        }

        return $html;
    }

    private static function totals(array $r): string
    {
        $rows = [
            ['Sales', (string) $r['sales']['count']],
            ['Gross', self::money($r['sales']['gross_paisa'])],
            ['Discounts', self::money($r['sales']['discount_paisa'])],
            ['Net sales', self::money($r['sales']['net_paisa'])],
        ];
        foreach ($r['tenders'] as $method => $amount) {
            $rows[] = ['Taken by '.$method, self::money($amount)];
        }

        return self::table(['', ''], [
            ...$rows,
            ['Returns, voids and cancellations', (string) $r['returns']['count']],
            ['Refunded in cash', self::money($r['returns']['cash_paisa'])],
            ['Taken off khata', self::money($r['returns']['khata_paisa'])],
            ['Khata given', self::money($r['khata']['given_paisa'])],
            ['Khata received', self::money($r['khata']['received_paisa'])],
            ['Pay-outs', self::money($r['payouts_paisa'])],
            ['Net takings', self::money($r['net_takings_paisa'])],
            ['Cost of sales', self::money($r['cost_of_sales_paisa'])],
            ['Margin', self::money($r['margin_paisa'])],
        ]);
    }
}
