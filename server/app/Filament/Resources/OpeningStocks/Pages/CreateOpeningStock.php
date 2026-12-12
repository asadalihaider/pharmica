<?php

namespace App\Filament\Resources\OpeningStocks\Pages;

use App\Filament\Concerns\PostsCount;
use App\Filament\Resources\OpeningStocks\OpeningStockResource;
use Filament\Resources\Pages\CreateRecord;

/** Keys an opening stock document and posts it through CountPoster with kind opening_stock (STK-7, Q-093). */
class CreateOpeningStock extends CreateRecord
{
    use PostsCount;

    protected const KIND = 'opening_stock';

    protected static string $resource = OpeningStockResource::class;

    protected static bool $canCreateAnother = false;
}
