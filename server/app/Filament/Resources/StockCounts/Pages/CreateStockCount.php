<?php

namespace App\Filament\Resources\StockCounts\Pages;

use App\Filament\Concerns\PostsCount;
use App\Filament\Resources\StockCounts\StockCountResource;
use Filament\Resources\Pages\CreateRecord;

/** Keys a stock count and posts it through CountPoster with kind stock_count (STK-10, Q-093). */
class CreateStockCount extends CreateRecord
{
    use PostsCount;

    protected const KIND = 'stock_count';

    protected static string $resource = StockCountResource::class;

    protected static bool $canCreateAnother = false;
}
