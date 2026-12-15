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

/** Each customer's khata over business dates: opening, given, received, closing (ACC-1, ACC-5). */
class KhataReport extends Page
{
    use ReportHtml;

    protected static ?string $slug = 'khata-report';

    protected static ?string $navigationLabel = 'Khata report';

    protected static ?string $title = 'Khata report';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 3;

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
        $from = self::date($this->from, Carbon::parse($to)->startOfMonth()->format('Y-m-d'));
        $r = app(Reports::class)->khata($from, $to, user: $this->user());
        $row = fn (string $name, array $x) => [$name, self::money($x['opening_paisa']), self::money($x['given_paisa']), self::money($x['received_paisa']), self::money($x['closing_paisa'])];

        return '<p>'.e(self::day($from).' to '.self::day($to)).'</p>'
            .self::table(['Customer', 'Opening', 'Given', 'Received', 'Closing'], [
                ...array_map(fn ($x) => $row($x['customer'], $x), $r['rows']),
                ...($r['rows'] === [] ? [] : [$row('Total', $r['totals'])]),
            ], 'No khata in these dates.');
    }
}
