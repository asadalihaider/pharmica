<?php

namespace App\Filament\Resources\Quarantine;

use App\Filament\Resources\Quarantine\Pages\ListQuarantine;
use App\Modules\Customers\CustomerAdmin;
use App\Modules\Returns\Models\QuarantineLot;
use App\Modules\Returns\Quarantine;
use App\Modules\Stock\Exceptions\RecallRefused;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Returned and recalled medicines waiting in quarantine (RET-1, RX-5, STK-4, PRM-2; Q-162, Q-225), for users whose role has
 * `release_quarantine` (owner and manager): each lot with its product, units, cost and the
 * return's receipt, and two actions, Release to saleable stock and Write off. Every change goes
 * through App\Modules\Returns\Quarantine; this screen only maps input.
 */
class QuarantineResource extends Resource
{
    protected static ?string $model = QuarantineLot::class;

    protected static ?string $slug = 'quarantine';

    protected static ?string $navigationLabel = 'Quarantine';

    protected static ?string $modelLabel = 'quarantined item';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = Filament::auth()->user();

        return $user instanceof User && app(RolePermissions::class)->allows($user, Permissions::RELEASE_QUARANTINE) && in_array($action, ['viewAny'], true)
            ? Response::allow()
            : Response::deny();
    }

    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<QuarantineLot> $query */
        $query = parent::getEloquentQuery();

        return $query->inQuarantine();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('product_name')->label('Medicine'),
                TextColumn::make('quantity_base_units')->label('Units'),
                TextColumn::make('cost_paisa')->label('Cost')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state)),
                TextColumn::make('receipt_number')->label('Return')->placeholder('Recall'),
                TextColumn::make('returned_at')->label('Since')->date('M j, Y', 'Asia/Karachi'),
            ])
            ->defaultSort('id')
            ->emptyStateHeading('Nothing in quarantine')
            ->recordActions([
                Action::make('release')
                    ->label('Release to stock')
                    ->requiresConfirmation()
                    ->modalDescription('The units go back to saleable stock at their cost.')
                    ->action(function (QuarantineLot $record): void {
                        try {
                            app(Quarantine::class)->release((int) $record->id, self::actor());
                        } catch (RecallRefused) {
                            Notification::make()->danger()->title('This batch is under a recall')
                                ->body('Return it to the distributor or write it off. It can be released only if the recall is withdrawn.')->send();

                            return;
                        }
                        Notification::make()->success()->title('Released to stock')->send();
                    }),
                Action::make('writeOff')
                    ->label('Write off')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The units are written off at their cost and never sold.')
                    ->action(function (QuarantineLot $record): void {
                        app(Quarantine::class)->writeOff((int) $record->id, self::actor());
                        Notification::make()->success()->title('Written off')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListQuarantine::route('/')];
    }

    private static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
