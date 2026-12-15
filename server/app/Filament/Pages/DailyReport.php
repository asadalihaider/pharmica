<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Reports\Reports;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The daily report by business date (ACC-5; Q-181), owner and manager only. An open day shows
 * what has posted so far; a closed day keeps its figures and lists documents that came in late.
 */
class DailyReport extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'daily-report';

    protected static ?string $navigationLabel = 'Daily report';

    protected static ?string $title = 'Daily report';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 1;

    #[Url]
    public ?string $date = null;

    public function mount(): void
    {
        $this->date = self::date($this->date, self::today());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    DatePicker::make('date')->label('Business date')->native(false)->displayFormat('j M Y')->closeOnDateSelection()->maxDate(self::today())->live(),
                    TextEntry::make('status')->label('Day')->badge()
                        ->state(fn () => $this->status())
                        ->color(fn (string $state) => str_starts_with($state, 'Open') ? 'warning' : 'success'),
                ]),
            ]),
            Group::make()->schema(fn () => $this->report()),
        ]);
    }

    private function data(): array
    {
        return app(Reports::class)->daily(self::date($this->date, self::today()), user: $this->user());
    }

    private function status(): string
    {
        $r = $this->data();
        if ($r['status'] === 'open') {
            return 'Open: figures so far';
        }

        return 'Closed '.($r['closed_by'] === 'timeout' ? 'after two nights' : 'with every shift closed');
    }

    /** @return list<mixed> */
    private function report(): array
    {
        $date = self::date($this->date, self::today());
        $r = $this->data();
        $sections = [];

        if ($r['open_shifts'] !== []) {
            $sections[] = Section::make('Shifts still open when the day closed')
                ->description('Their documents for this day are listed under "Came in after the day closed" when they arrive.')
                ->schema([TextEntry::make('open_shifts')->hiddenLabel()->state(implode(', ', array_column($r['open_shifts'], 'counter')))]);
        }

        $sections[] = Section::make(self::day($date))->schema(self::totals('day', $r));

        array_push($sections, ...[
            Section::make('By counter')->schema([self::rows('by_counter', ['counter' => 'Counter', 'cashier' => 'Cashier', 'sales' => 'Sales', 'net' => 'Net'], array_map(fn ($c) => [
                'counter' => $c['counter'], 'cashier' => $c['cashier'], 'sales' => (string) $c['sales'], 'net' => self::money($c['net_paisa']),
            ], $r['by_counter']), 'No sales.')]),
            Section::make('Shift closings')->schema([self::rows('shifts', ['counter' => 'Counter', 'cashier' => 'Cashier', 'expected' => 'Expected cash', 'counted' => 'Counted', 'variance' => 'Variance'], array_map(fn ($s) => [
                'counter' => $s['counter'], 'cashier' => $s['cashier'], 'expected' => self::money($s['expected_cash_paisa']),
                'counted' => self::money($s['counted_cash_paisa']), 'variance' => self::money($s['variance_paisa']),
            ], $r['shifts']), 'No shift closed yet.')]),
        ]);

        $sections[] = Section::make('Flagged documents')->schema([self::rows('flagged', ['type' => 'Document', 'receipt' => 'Receipt', 'flags' => 'Flags'], array_map(fn ($f) => [
            'type' => ucfirst(str_replace('_', ' ', $f['doc_type'])), 'receipt' => $f['receipt_number'], 'flags' => implode(', ', $f['codes']),
        ], $r['flagged']), 'Nothing flagged.')]);

        if ($r['status'] === 'closed') {
            $sections[] = Section::make('Came in after the day closed')
                ->description('Dated this day but posted after it closed, so not in the figures above.')
                ->collapsible()
                ->schema([
                    ...($r['late']['count'] > 0 ? self::totals('late', $r['late']) : []),
                    self::rows('late_documents', ['type' => 'Document', 'receipt' => 'Receipt', 'counter' => 'Counter', 'posted' => 'Posted'], array_map(fn ($d) => [
                        'type' => ucfirst(str_replace('_', ' ', $d['doc_type'])), 'receipt' => $d['receipt_number'], 'counter' => $d['counter'], 'posted' => (string) $d['posted_at'],
                    ], $r['late']['documents']), 'None.'),
                ]);
        }

        return $sections;
    }

    /** @return list<mixed> the figures of a set of documents */
    private static function totals(string $name, array $r): array
    {
        $tenders = [];
        foreach ($r['tenders'] as $method => $amount) {
            $tenders[ucfirst($method)] = self::money($amount);
        }

        return [
            self::figures("{$name}_sales", [
                'Sales' => (string) $r['sales']['count'],
                'Gross' => self::money($r['sales']['gross_paisa']),
                'Discounts' => self::money($r['sales']['discount_paisa']),
                'Net sales' => self::money($r['sales']['net_paisa']),
            ], heading: 'Sales'),
            ...($tenders === [] ? [] : [self::figures("{$name}_tenders", $tenders, heading: 'Paid by')]),
            self::figures("{$name}_returns", [
                'Returns, voids, cancellations' => (string) $r['returns']['count'],
                'Refunded' => self::money($r['returns']['cash_paisa']),
                'Taken off khata' => self::money($r['returns']['khata_paisa']),
                'Customers paid on exchanges' => self::money($r['returns']['paid_paisa']),
            ], heading: 'Returns'),
            self::figures("{$name}_money", [
                'Khata given' => self::money($r['khata']['given_paisa']),
                'Khata received' => self::money($r['khata']['received_paisa']),
                'Pay-outs' => self::money($r['payouts_paisa']),
                'Net takings' => self::money($r['net_takings_paisa']),
            ], heading: 'Khata and cash'),
            self::figures("{$name}_margin", [
                'Cost of sales' => self::money($r['cost_of_sales_paisa']),
                'Margin' => self::money($r['margin_paisa']),
            ], heading: 'Profit'),
        ];
    }
}
