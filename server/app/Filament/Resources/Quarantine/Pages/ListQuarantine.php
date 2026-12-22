<?php

namespace App\Filament\Resources\Quarantine\Pages;

use App\Filament\Concerns\SaysBusy;
use App\Filament\Resources\Quarantine\QuarantineResource;
use Filament\Resources\Pages\ListRecords;

/** Lots arrive from counter returns and recall pulls, so the list has no create action. */
class ListQuarantine extends ListRecords
{
    use SaysBusy;

    protected static string $resource = QuarantineResource::class;

    protected static ?string $title = 'Quarantine';
}
