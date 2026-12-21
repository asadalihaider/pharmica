<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Catalog\NewItemsSold as Items;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Provisional items sold at the counters, newest first, with name-only items marked (CAT-3,
 * Q-215). Netrex links them from its queue; nothing here changes a bill.
 */
class NewItemsSold extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'new-items-sold';

    protected static ?string $navigationLabel = 'New items sold';

    protected static ?string $title = 'New items sold';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 6;

    public function content(Schema $schema): Schema
    {
        $lines = app(Items::class)->lines($this->user());

        return $schema->components([
            Section::make('Items not in the catalog, sold at the counter')
                ->description('Name-only items should be rare: ask the cashier to scan. Netrex adds each item to the catalog.')
                ->schema([
                    self::rows('items', [
                        'date' => 'Date', 'receipt' => 'Receipt', 'counter' => 'Counter', 'code' => 'Barcode',
                        'name' => 'Name', 'kind' => 'Entered', 'mrp' => 'MRP', 'quantity' => 'Quantity',
                    ], array_map(fn (object $x) => [
                        'date' => Carbon::parse($x->business_date)->format('j M Y'),
                        'receipt' => $x->receipt_number,
                        'counter' => $x->counter,
                        'code' => $x->scan_code,
                        'name' => $x->name,
                        'kind' => $x->name_only ? 'Name only' : 'Scanned',
                        'mrp' => self::money($x->pack_mrp_paisa),
                        'quantity' => (string) $x->quantity_base_units,
                    ], $lines), 'No new items sold.'),
                ]),
        ]);
    }
}
