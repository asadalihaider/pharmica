<?php

namespace App\Filament\Resources\OpeningStocks;

use App\Filament\Resources\OpeningStocks\Pages\CreateOpeningStock;
use App\Filament\Resources\OpeningStocks\Pages\ListOpeningStocks;
use App\Filament\Resources\StockCounts\StockCountResource;

/**
 * Opening stock entry (STK-7, Q-093, Q-104, Q-107): owner and manager only. Posted at once by
 * App\Modules\Stock\CountPoster with kind opening_stock, the same way as a count; a line for a
 * product already counted is refused. Never edited (TXN-3).
 */
class OpeningStockResource extends StockCountResource
{
    protected const KIND = 'opening_stock';

    protected static ?string $slug = 'opening-stocks';

    protected static ?string $navigationLabel = 'Opening stock';

    protected static ?string $modelLabel = 'opening stock';

    public static function getPages(): array
    {
        return [
            'index' => ListOpeningStocks::route('/'),
            'create' => CreateOpeningStock::route('/create'),
        ];
    }
}
