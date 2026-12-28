<?php

namespace App\Filament\Resources\Users;

use App\Filament\Concerns\RoleAbilities;
use App\Filament\Forms\PasswordInput;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\OwnProfile;
use App\Modules\Users\Permissions;
use App\Modules\Users\StorePasswords;
use App\Modules\Users\UserAdmin;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The store's users (TEN-2, SYN-7; Q-111, Q-115, Q-119): the owner creates users, changes roles and
 * disables users; the owner and managers set or clear PINs of cashiers and QPs. Every change goes
 * through App\Modules\Users\UserAdmin; this screen only maps input.
 */
class UserResource extends Resource
{
    use RoleAbilities;

    protected const ABILITIES = [
        'viewAny' => Permissions::SET_PINS,
        'create' => 'owner_only',
        'update' => 'owner_only',
    ];

    public const ROLE_LABELS = [
        'owner' => 'Owner',
        'manager' => 'Manager',
        'qp' => 'Qualified person',
        'cashier' => 'Cashier',
    ];

    protected static ?string $model = User::class;

    protected static ?string $navigationLabel = 'Users';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Name')->maxLength(OwnProfile::MAX_NAME_CHARACTERS)->helperText('Shown on the counters. They can change it there.'),
            TextInput::make('email')->email()->required()->maxLength(254)->visibleOn('create'),
            Select::make('role')->options(self::ROLE_LABELS)->required(),
            PasswordInput::make()->visibleOn('create'),
        ]);
    }

    /** The support user is Netrex's, not one of the store's users (PRM-4, Q-187). */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('role', '<>', 'support');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->placeholder('-')->searchable(),
                TextColumn::make('email')->searchable()->sortable(),
                TextColumn::make('role')->formatStateUsing(fn (string $state) => self::ROLE_LABELS[$state] ?? $state)->sortable(),
                IconColumn::make('has_pin')->label('PIN')->boolean()
                    ->state(fn (User $record) => $record->pin_hash !== null),
                TextColumn::make('disabled_at')->label('Disabled')->dateTime('Y-m-d H:i', 'Asia/Karachi')->placeholder('-'),
            ])
            ->defaultSort('email')
            ->recordActions([
                EditAction::make(),
                Action::make('setPin')
                    ->label('Set PIN')
                    ->visible(fn (User $record) => ! $record->isDisabled() && UserAdmin::maySetPin(self::actor(), $record->role))
                    ->schema([
                        TextInput::make('pin')->label('PIN (4 to 6 digits)')->password()->required()->regex('/\A[0-9]{4,6}\z/')
                            ->validationMessages(['regex' => 'A PIN is 4 to 6 digits.']),
                    ])
                    ->action(fn (User $record, array $data) => self::change(
                        fn (UserAdmin $admin) => $admin->setPin($record->id, (string) $data['pin'], self::actor()),
                        'PIN set',
                    )),
                Action::make('clearPin')
                    ->label('Clear PIN')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (User $record) => $record->pin_hash !== null && UserAdmin::maySetPin(self::actor(), $record->role))
                    ->action(fn (User $record) => self::change(
                        fn (UserAdmin $admin) => $admin->clearPin($record->id, self::actor()),
                        'PIN cleared',
                    )),
                Action::make('setPassword')
                    ->label('Set password')
                    ->modalHeading(fn (User $record) => 'Set password for '.($record->name ?? $record->email))
                    ->modalDescription('Tell them the new password yourself. They are signed out everywhere, and can change it from their own menu.')
                    ->modalSubmitActionLabel('Set password')
                    ->visible(fn (User $record) => ! $record->isDisabled() && self::actor()->role === 'owner' && $record->id !== self::actor()->id)
                    ->schema([PasswordInput::make('password', 'New password')])
                    ->action(fn (User $record, array $data) => self::change(
                        fn () => app(StorePasswords::class)->reset($record->id, (string) $data['password'], self::actor()),
                        'Password set',
                    )),
                Action::make('disable')
                    ->label('Disable')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The user can no longer log in, their PIN is cleared and any open session ends.')
                    ->visible(fn (User $record) => ! $record->isDisabled() && self::actor()->role === 'owner' && $record->id !== self::actor()->id)
                    ->action(fn (User $record) => self::change(
                        fn (UserAdmin $admin) => $admin->disable($record->id, self::actor()),
                        'User disabled',
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }

    public static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    public static function refusal(string $reason): string
    {
        return match ($reason) {
            'unknown_user' => 'No such user in this store.',
            'email_taken' => 'A user with this email already exists in this store.',
            'bad_role' => 'Choose one of the roles.',
            'bad_pin' => 'A PIN is 4 to 6 digits.',
            'disabled_user' => 'This user is disabled.',
            'own_account' => 'You cannot disable your own account or change your own role.',
            'short_password' => 'Use at least '.StorePasswords::MIN_LENGTH.' characters.',
            'wrong_password' => 'That is not your current password.',
            'own_password' => 'Change your own password from your menu.',
            'bad_link' => 'This link no longer works. Ask for a new one on the sign-in page.',
            'bad_name' => 'A name has at most '.OwnProfile::MAX_NAME_CHARACTERS.' characters.',
            'last_owner' => 'The store must keep at least one enabled owner.',
            default => $reason,
        };
    }

    /** @param \Closure(UserAdmin): void $change */
    private static function change(\Closure $change, string $done): void
    {
        try {
            $change(app(UserAdmin::class));
        } catch (UserRefused $e) {
            Notification::make()->danger()->title('Not changed')->body(self::refusal($e->reason))->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }
}
