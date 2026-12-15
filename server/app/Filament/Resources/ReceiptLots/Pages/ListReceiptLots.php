<?php

namespace App\Filament\Resources\ReceiptLots\Pages;

use App\Filament\Resources\ReceiptLots\ReceiptLotResource;
use Filament\Resources\Pages\ListRecords;

/** Lots come from receiving, so the list has no create action. */
class ListReceiptLots extends ListRecords
{
    protected static string $resource = ReceiptLotResource::class;

    protected static ?string $title = 'Received batches';
}
