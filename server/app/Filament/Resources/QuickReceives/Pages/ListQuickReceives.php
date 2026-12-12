<?php

namespace App\Filament\Resources\QuickReceives\Pages;

use App\Filament\Resources\QuickReceives\QuickReceiveResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListQuickReceives extends ListRecords
{
    protected static string $resource = QuickReceiveResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
