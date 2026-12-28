<?php

namespace App\Providers;

use App\Modules\Audit\Audit;
use App\Modules\Audit\Console\AuditTrail;
use App\Modules\Audit\Console\ChainAudit;
use App\Modules\Audit\Console\VerifyAudit;
use App\Modules\Audit\SignIns;
use App\Modules\Catalog\Console\ClassifyConcepts;
use App\Modules\Catalog\Console\CreateConcept;
use App\Modules\Catalog\Console\LinkProduct;
use App\Modules\Catalog\Console\LinkProvisional;
use App\Modules\Catalog\Console\ListUnlinked;
use App\Modules\Catalog\Console\ShowQueue;
use App\Modules\Catalog\Console\WriteWorksheet;
use App\Modules\Devices\Console\CreateEnrolmentCode;
use App\Modules\Engineering\ChecksummedMigrationRepository;
use App\Modules\Engineering\ChecksummedMigrator;
use App\Modules\Engineering\Console\CheckRules;
use App\Modules\Engineering\Console\MigrationChecksumsCommand;
use App\Modules\Monitoring\Console\MonitorCheck;
use App\Modules\Posting\Console\SweepInbox;
use App\Modules\Reconciliation\Console\ReconcileNightly;
use App\Modules\Stock\Console\FlagUnmatchedQuickReceives;
use App\Modules\Stock\Console\ImportCatalog;
use App\Modules\Stock\Console\RecomputeBalances;
use App\Modules\Support\Console\CreateStaff;
use App\Modules\Support\Console\DisableStaff;
use App\Modules\Support\Console\ResetStaffCode;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\OperatorStaff;
use App\Modules\Tenancy\Console\CreateTenant;
use App\Modules\Tenancy\Console\SetActivitySummary;
use App\Modules\Tenancy\Console\SetPaidThrough;
use App\Modules\Tenancy\Exceptions\StoreUnpaid;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Console\SetCashierPin;
use App\Modules\Users\RolePermissions;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantTransaction::class);
        $this->app->singleton(OperatorStaff::class);
        $this->app->singleton(RolePermissions::class);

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

        // "The PIN field is required", not "The pIN field": a label that starts with a word in capitals
        // keeps them in a form's messages.
        Field::configureUsing(fn (Field $field) => $field->validationAttribute(function (Field $component): ?string {
            $label = $component->getLabel();

            return is_string($label) && preg_match('/\A\p{Lu}{2}|\A\p{Lu}[^\p{L}]/u', $label) === 1 ? $label : null;
        }));

        // A row's buttons come before its columns, so a narrow window never hides them.
        Table::configureUsing(fn (Table $table) => $table->recordActionsPosition(RecordActionsPosition::BeforeColumns));

        // A back-office document refused because the store is unpaid is shown, not an error page (PRM-6, Q-219).
        Livewire::listen('exception', function ($component, \Throwable $e, callable $stopPropagation): void {
            if ($e instanceof StoreUnpaid) {
                Notification::make()->danger()->title($e->getMessage())->send();
                $stopPropagation();
            }
        });

        // Once the session user is known, bind them to the tenant transaction and set their role (TEN-2).
        // A disabled user is never bound: TenantWebContext ends their session instead (Q-119).
        Event::listen(Authenticated::class, function (Authenticated $event): void {
            if ($event->user instanceof User && ! $event->user->isDisabled()) {
                $this->app->make(TenantTransaction::class)->bindUser($event->user);
            }
        });

        // Sign-ins and failed sign-ins are audit events (AUD-1, Q-184).
        Event::listen(Login::class, fn (Login $event) => $this->app->make(SignIns::class)->signedIn($event));
        Event::listen(Failed::class, fn (Failed $event) => $this->app->make(SignIns::class)->failed($event));

        // Sign-ins to the Netrex panel belong to no store, so they go to the application log (Q-254).
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof Staff) {
                Log::info('Netrex panel sign-in', ['staff_user_id' => $event->user->id]);
            }
        });
        Event::listen(Failed::class, function (Failed $event): void {
            if ($event->guard === 'staff') {
                Log::warning('Netrex panel sign-in failed', ['staff_user_id' => $event->user?->getAuthIdentifier(), 'email' => mb_substr((string) ($event->credentials['email'] ?? ''), 0, 254)]);
            }
        });

        // Livewire form posts (the Filament login) run inside the tenant transaction too, or on the
        // Netrex panel's host in its own context (WebContext),
        // as real route middleware rather than Livewire's re-applied "persistent" middleware.
        Livewire::setUpdateRoute(fn ($handle, $path) => Route::post($path, $handle)->middleware(['web', 'web.context']));

        if ($this->app->runningInConsole()) {
            $this->commands([CheckRules::class, MigrationChecksumsCommand::class, SweepInbox::class, RecomputeBalances::class, ReconcileNightly::class, FlagUnmatchedQuickReceives::class, CreateEnrolmentCode::class, SetCashierPin::class, CreateTenant::class, SetPaidThrough::class, ImportCatalog::class, CreateStaff::class, DisableStaff::class, ResetStaffCode::class, ChainAudit::class, VerifyAudit::class, AuditTrail::class, SetActivitySummary::class, MonitorCheck::class, CreateConcept::class, LinkProduct::class, LinkProvisional::class, ShowQueue::class, ListUnlinked::class, WriteWorksheet::class, ClassifyConcepts::class]);
        }
    }
}
