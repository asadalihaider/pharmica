<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\ListRecords;

/** Customers are created at the counter (Q-128), so the list has no create action. */
class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;
}
