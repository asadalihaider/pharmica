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

/** Each customer's khata over business dates: opening, given, received, closing (ACC-1, ACC-5). */
class KhataReport extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'khata-report';

    protected static ?string $navigationLabel = 'Khata report';

    protected static ?string $title = 'Khata report';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 3;

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    public function mount(): void
    {
        $this->to = self::date($this->to, self::today());
        $this->from = self::date($this->from, Carbon::parse($this->to)->startOfMonth()->format('Y-m-d'));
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
        $r = app(Reports::class)->khata($from, $to, user: $this->user());

        return [
            Section::make(self::day($from).' to '.self::day($to))->schema([
                self::figures('totals', [
                    'Owed at the start' => self::money($r['totals']['opening_paisa']),
                    'Given on khata' => self::money($r['totals']['given_paisa']),
                    'Received' => self::money($r['totals']['received_paisa']),
                    'Owed at the end' => self::money($r['totals']['closing_paisa']),
                ]),
            ]),
            Section::make('Customers')->schema([
                self::rows('customers', ['customer' => 'Customer', 'opening' => 'Owed at the start', 'given' => 'Given', 'received' => 'Received', 'closing' => 'Owed at the end'], array_map(fn ($x) => [
                    'customer' => $x['customer'], 'opening' => self::money($x['opening_paisa']), 'given' => self::money($x['given_paisa']),
                    'received' => self::money($x['received_paisa']), 'closing' => self::money($x['closing_paisa']),
                ], $r['rows']), 'No khata in these dates.'),
            ]),
        ];
    }
}
