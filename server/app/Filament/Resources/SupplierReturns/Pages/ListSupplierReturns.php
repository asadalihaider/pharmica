<?php

namespace App\Filament\Resources\SupplierReturns\Pages;

use App\Filament\Concerns\SaysBusy;
use App\Filament\Resources\SupplierReturns\SupplierReturnResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

/** The open claims: lines sent to a distributor and not yet credited or cancelled (RET-4). */
class ListSupplierReturns extends ListRecords
{
    use SaysBusy;

    protected static string $resource = SupplierReturnResource::class;

    protected static ?string $title = 'Open claims';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Return to distributor')];
    }
}
