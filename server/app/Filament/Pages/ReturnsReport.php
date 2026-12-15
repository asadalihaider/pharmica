<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Reports\Reports;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use UnitEnum;

/** Returns, exchanges, voids and cancellations over business dates (Q-167), owner and manager only. */
class ReturnsReport extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'returns-report';

    protected static ?string $navigationLabel = 'Returns report';

    protected static ?string $title = 'Returns report';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 2;

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    public function mount(): void
    {
        $this->to = self::date($this->to, self::today());
        $this->from = self::date($this->from, Carbon::parse($this->to)->subDays(6)->format('Y-m-d'));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                Grid::make(2)->schema([
                    DatePicker::make('from')->label('From')->native(false)->displayFormat('j M Y')->closeOnDateSelection()->live(),
                    DatePicker::make('to')->label('To')->native(false)->displayFormat('j M Y')->closeOnDateSelection()->live(),
                ]),
            ]),
            Group::make()->schema(fn () => $this->report()),
        ]);
    }

    /** @return list<mixed> */
    private function report(): array
    {
        $to = self::date($this->to, self::today());
        $from = self::date($this->from, $to);
        $r = app(Reports::class)->returns($from, $to, user: $this->user());

        $groups = fn (array $group, string $heading) => array_map(fn ($key, $x) => [
            ($heading === 'Date' ? 'key' : 'who') => $heading === 'Date' ? self::day((string) $key) : (string) $key, 'count' => (string) $x['count'], 'refund' => self::money($x['refund_paisa']),
        ], array_keys($group), $group);

        return [
            Section::make(self::day($from).' to '.self::day($to))->schema([
                self::figures('total', [
                    'Documents' => (string) $r['total']['count'],
                    'Refunded' => self::money($r['total']['refund_paisa']),
                    'Customers paid on exchanges' => self::money($r['total']['paid_paisa']),
                ], 3),
            ]),
            Section::make('Documents')->schema([
                self::rows('documents', [
                    'date' => 'Date', 'kind' => 'Kind', 'receipt' => 'Receipt', 'original' => 'Original bill', 'who' => 'Counter · cashier',
                    'approver' => 'Approved by', 'refund' => 'Refunded', 'paid' => 'Customer paid', 'flags' => 'Flags', 'reason' => 'Reason',
                ], array_map(fn ($x) => [
                    'date' => Carbon::parse($x['business_date'])->format('j M'),
                    'kind' => ucfirst($x['kind']),
                    'receipt' => $x['receipt_number'],
                    'original' => $x['original_receipt'],
                    'who' => trim(($x['counter'] ?? '').' · '.$x['cashier'], ' ·'),
                    'approver' => $x['approver'],
                    'refund' => self::refund($x['refund_cash_paisa'], $x['refund_khata_paisa']),
                    'paid' => $x['paid_paisa'] === 0 ? null : self::money($x['paid_paisa']),
                    'flags' => $x['flags'] === [] ? null : implode(', ', $x['flags']),
                    'reason' => $x['reason'],
                ], $r['rows']), 'No returns in these dates.'),
            ]),
            Section::make('By day')->collapsible()->schema([self::rows('by_day', ['key' => 'Date', 'count' => 'Documents', 'refund' => 'Refunded'], $groups($r['by_day'], 'Date'))]),
            Section::make('By cashier')->collapsible()->schema([self::rows('by_cashier', ['who' => 'Cashier', 'count' => 'Documents', 'refund' => 'Refunded'], $groups($r['by_cashier'], 'Cashier'))]),
        ];
    }

    /** Money paid back and khata taken off, together; null when neither. */
    private static function refund(int $money, int $khata): ?string
    {
        $parts = array_filter([
            $money === 0 ? null : self::money($money),
            $khata === 0 ? null : self::money($khata).' off khata',
        ]);

        return $parts === [] ? null : implode(' + ', $parts);
    }
}
