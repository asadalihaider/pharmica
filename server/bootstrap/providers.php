<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\NetrexPanelProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    NetrexPanelProvider::class,
];
