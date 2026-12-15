<?php

namespace App\Filament\Resources\Devices;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Modules\Devices\DeviceScreen;
use App\Modules\Tenancy\Models\Device;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * The counters (SYN-7, SYN-2, STK-10; Q-106, Q-112): a read-only list of the devices of a manager's
 * own branch (the owner's: every branch) with last sync and journal status, and one-time enrolment
 * codes (ListDevices). No device is edited or retired here.
 */
class DeviceResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny'];

    protected const PERMISSION = Permissions::DEVICES;

    protected static ?string $model = Device::class;

    protected static ?string $navigationLabel = 'Devices';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('branch_code')->label('Branch'),
                TextColumn::make('code')->label('Device'),
                TextColumn::make('last_synced_at')->label('Last sync')->dateTime('Y-m-d H:i', 'Asia/Karachi')->placeholder('never'),
                TextColumn::make('shell_version')->label('Version')->placeholder('not reported'),
                // Without the price fix a counter gets no batches and charges the reference MRP (Q-176).
                TextColumn::make('price_fix')->label('Batch prices')
                    ->state(fn ($record) => $record->shelf_mrp_since_xid === null ? 'Needs update' : 'Up to date')
                    ->badge()
                    ->color(fn (string $state) => $state === 'Needs update' ? 'warning' : 'success'),
                TextColumn::make('journal_status')->label('Journal')->placeholder('not reported')
                    ->badge()->color(fn (string $state) => match ($state) {
                        'ok' => 'success',
                        'missing' => 'warning',
                        default => 'danger',
                    }),
            ])
            ->defaultSort('code');
    }

    /** @return Builder<Device> */
    public static function getEloquentQuery(): Builder
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $scope = app(DeviceScreen::class)->branchScope($user);

        return parent::getEloquentQuery()
            ->select('devices.*')
            ->addSelect(['branch_code' => DB::table('branches')->select('code')
                ->whereColumn('branches.tenant_id', 'devices.tenant_id')
                ->whereColumn('branches.id', 'devices.branch_id')])
            ->when($scope !== null, fn (Builder $q) => $q->whereIn('devices.branch_id', $scope));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDevices::route('/'),
        ];
    }
}
