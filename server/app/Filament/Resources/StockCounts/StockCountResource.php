<?php

namespace App\Filament\Resources\StockCounts;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\StockCounts\Pages\CreateStockCount;
use App\Filament\Resources\StockCounts\Pages\ListStockCounts;
use App\Modules\Stock\Models\StockCount;
use App\Modules\Stock\ReceivingOptions;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Stock count entry (STK-10, Q-093, Q-098): owner and manager only. Posted at once by
 * App\Modules\Stock\CountPoster with kind stock_count; never edited (TXN-3). Counted units are
 * saleable base units.
 */
class StockCountResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny', 'create'];

    protected const KIND = 'stock_count';

    protected static ?string $model = StockCount::class;

    protected static ?string $slug = 'stock-counts';

    protected static ?string $navigationLabel = 'Stock counts';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    public static function form(Schema $schema): Schema
    {
        $options = app(ReceivingOptions::class);

        return $schema->components([
            Repeater::make('lines')->required()->minItems(1)->columns(2)->columnSpanFull()->schema([
                Select::make('product_id')->label('Product')->required()->searchable()->distinct()->live()
                    ->getSearchResultsUsing(fn (string $search) => $options->searchProducts($search))
                    ->getOptionLabelUsing(fn ($value) => $options->productName((int) $value)),
                TextInput::make('counted_units')->label('Units counted')->required()->integer()->minValue(0)
                    ->helperText(fn (Get $get) => $options->unitsHint(((int) $get('product_id')) ?: null)),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('counted_at')->dateTime('Y-m-d H:i', 'Asia/Karachi')->sortable(),
                TextColumn::make('started_at')->dateTime('Y-m-d H:i', 'Asia/Karachi'),
            ])
            ->defaultSort('id', 'desc');
    }

    /** @return Builder<StockCount> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->ofKind(static::KIND);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockCounts::route('/'),
            'create' => CreateStockCount::route('/create'),
        ];
    }
}
