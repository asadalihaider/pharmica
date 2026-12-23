<?php

namespace App\Providers\Filament;

use App\Filament\Netrex\Pages\AuditTrailPage;
use App\Filament\Netrex\Pages\Auth\Login;
use App\Filament\Netrex\Pages\CatalogFilesPage;
use App\Filament\Netrex\Pages\DashboardPage;
use App\Filament\Netrex\Pages\LinkingPage;
use App\Filament\Netrex\Pages\StaffPage;
use App\Filament\Netrex\Pages\StoresPage;
use App\Http\Middleware\NetrexContext;
use App\Modules\Tenancy\TenantHosts;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The super admin panel for Netrex staff (PRM-4; Q-253 to Q-256; core-tables.md section 19f "The
 * Netrex panel"), on netrex.<product domain>. Signing in takes a password and an authenticator
 * app code. Its screens call NetrexDesk only.
 */
class NetrexPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('netrex')
            ->domain(TenantHosts::netrexHost())
            ->path('')
            ->brandName('PharmicaPro Netrex')
            ->authGuard('staff')
            ->login(Login::class)
            ->multiFactorAuthentication([AppAuthentication::make()->brandName('PharmicaPro Netrex')], isRequired: true)
            ->maxContentWidth(Width::Full)
            ->colors(['primary' => Color::Indigo]) // told apart from a store's back office at a glance
            ->pages([
                DashboardPage::class, // super admin only (Q-257)
                StoresPage::class,
                LinkingPage::class,
                AuditTrailPage::class,
                CatalogFilesPage::class, // super admin only (Q-256)
                StaffPage::class, // super admin only
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                NetrexContext::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
