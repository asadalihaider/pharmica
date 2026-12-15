<?php

namespace App\Providers;

use App\Modules\Devices\Console\CreateEnrolmentCode;
use App\Modules\Engineering\ChecksummedMigrationRepository;
use App\Modules\Engineering\ChecksummedMigrator;
use App\Modules\Engineering\Console\CheckRules;
use App\Modules\Engineering\Console\MigrationChecksumsCommand;
use App\Modules\Posting\Console\SweepInbox;
use App\Modules\Reconciliation\Console\ReconcileNightly;
use App\Modules\Stock\Console\FlagUnmatchedQuickReceives;
use App\Modules\Stock\Console\ImportCatalog;
use App\Modules\Stock\Console\RecomputeBalances;
use App\Modules\Tenancy\Console\CreateTenant;
use App\Modules\Tenancy\Console\SetPaidThrough;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Console\SetCashierPin;
use Illuminate\Auth\Events\Authenticated;
use App\Modules\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantTransaction::class);

        // The audit log's second connection (AUD-1): the default connection's settings, so refusals
        // are written as the same application role in a transaction of their own.
        config(['database.connections.'.Audit::CONNECTION => config('database.connections.'.config('database.default'))]);

        // Migrations are checksummed and forward-repair only (ENG-5).
        $this->app->extend('migration.repository', fn ($repository, $app) => new ChecksummedMigrationRepository(
            $app['db'],
            $app['config']['database.migrations.table'],
        ));
        $this->app->extend('migrator', fn ($migrator, $app) => new ChecksummedMigrator(
            $app['migration.repository'],
            $app['db'],
            $app['files'],
            $app['events'],
        ));
    }

    public function boot(): void
    {
        DB::prohibitDestructiveCommands();

        // Once the session user is known, bind them to the tenant transaction and set their role (TEN-2).
        // A disabled user is never bound: TenantWebContext ends their session instead (Q-119).
        Event::listen(Authenticated::class, function (Authenticated $event): void {
            if (! ($event->user instanceof User && $event->user->isDisabled())) {
                $this->app->make(TenantTransaction::class)->bindUser($event->user);
            }
        });

        // Livewire form posts (the Filament login) run inside the tenant transaction too,
        // as real route middleware rather than Livewire's re-applied "persistent" middleware.
        Livewire::setUpdateRoute(fn ($handle, $path) => Route::post($path, $handle)->middleware(['web', 'tenant.web']));

        if ($this->app->runningInConsole()) {
            $this->commands([CheckRules::class, MigrationChecksumsCommand::class, SweepInbox::class, RecomputeBalances::class, ReconcileNightly::class, FlagUnmatchedQuickReceives::class, CreateEnrolmentCode::class, SetCashierPin::class, CreateTenant::class, SetPaidThrough::class, ImportCatalog::class]);
        }
    }
}
