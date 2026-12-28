<?php

namespace App\Providers\Filament;

use App\Filament\BillingNotice;
use App\Filament\LeaseNotice;
use App\Filament\Pages\Auth\ChangePassword;
use App\Filament\Pages\Auth\ForgotPassword;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\NewPassword;
use App\Filament\Pages\BatchSearch;
use App\Filament\Pages\DailyReport;
use App\Filament\Pages\DistributorDues;
use App\Filament\Pages\ExportData;
use App\Filament\Pages\KhataReport;
use App\Filament\Pages\NewItemsSold;
use App\Filament\Pages\PermissionsPage;
use App\Filament\Pages\PrescriptionsPage;
use App\Filament\Pages\RecallsPage;
use App\Filament\Pages\ReconciliationPage;
use App\Filament\Pages\RegisterPage;
use App\Filament\Pages\ReturnsReport;
use App\Filament\Pages\Stock;
use App\Filament\Pages\StoreDashboard;
use App\Filament\Pages\StoreSettings;
use App\Filament\Pages\SubstitutionsPage;
use App\Filament\Pages\SupportAccessPage;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Resources\OpeningStocks\OpeningStockResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Filament\Resources\Quarantine\QuarantineResource;
use App\Filament\Resources\QuickReceives\QuickReceiveResource;
use App\Filament\Resources\ReceiptLots\ReceiptLotResource;
use App\Filament\Resources\StockCounts\StockCountResource;
use App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource;
use App\Filament\Resources\SupplierReturns\SupplierReturnResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\Users\UserResource;
use App\Http\Controllers\PrescriptionPhotoController;
use App\Http\Controllers\RegisterPrintController;
use App\Http\Middleware\TenantWebContext;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->passwordReset(ForgotPassword::class, NewPassword::class) // an owner locked out (Q-262)
            ->userMenuItems([
                Action::make('changePassword')->label('Change password')->icon('heroicon-o-key')
                    ->url(fn () => ChangePassword::getUrl())->visible(fn () => ChangePassword::canAccess()),
            ])
            // Netrex support without "allow changes" (PRM-4, Q-187); see bootstrap/app.php.
            ->registerErrorNotification('Your access is read-only', 'Nothing was saved. The store owner can allow changes on the Support access page.', 423)
            ->colors([
                'primary' => Color::Amber,
            ])
            ->pages([
                StoreDashboard::class, // every user, each figure by its permission (Q-258 to Q-260)
                StoreSettings::class, // owner only (Q-110)
                Stock::class, // owner and manager (Q-174)
                BatchSearch::class,
                DailyReport::class,
                ReturnsReport::class,
                KhataReport::class,
                DistributorDues::class,
                ReconciliationPage::class,
                NewItemsSold::class, // owner and manager (CAT-3, Q-215)
                RecallsPage::class, // by default owner and manager (RX-5, Q-227)
                PrescriptionsPage::class, // QP, manager and owner, always (PRM-5, Q-240)
                RegisterPage::class, // the same (SAF-4, Q-246)
                SubstitutionsPage::class, // the same (SAF-3, Q-252)
                ExportData::class, // owner only, paid or unpaid (PRM-6, Q-220)
                PermissionsPage::class, // owner only (Q-186)
                SupportAccessPage::class, // owner only (Q-187)
                ChangePassword::class, // every store user, from the user menu (Q-262)
            ])
            // Receiving, opening stock and counts, owner and manager only (STK-6, STK-7, STK-10, Q-093).
            ->resources([
                SupplierResource::class,
                SupplierInvoiceResource::class,
                QuickReceiveResource::class,
                SupplierReturnResource::class,
                ReceiptLotResource::class,
                OpeningStockResource::class,
                StockCountResource::class,
                // Store setup (TEN-2, SYN-7, STK-7; Q-111 to Q-114).
                UserResource::class,
                DeviceResource::class,
                ProductResource::class,
                PromoCodeResource::class,
                CustomerResource::class,
                QuarantineResource::class,
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                TenantWebContext::class, // one tenant transaction per request, for the subdomain's tenant (TEN-2, TEN-4)
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authenticatedRoutes(function (): void {
                Route::get('/prescriptions/photos/{photo}', PrescriptionPhotoController::class)->whereNumber('photo')->name('prescriptions.photo');
                Route::get('/controlled-register/print', RegisterPrintController::class)->name('register.print');
            })
            ->authMiddleware([
                Authenticate::class,
            ])
            // Payment due or the store unpaid, for owners and managers (PRM-6, Q-221).
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => app(BillingNotice::class)->render())
            // Counters whose licence lease ends within 3 days, for owners and managers (REC-5, Q-191, Q-206).
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => app(LeaseNotice::class)->render());
    }
}
