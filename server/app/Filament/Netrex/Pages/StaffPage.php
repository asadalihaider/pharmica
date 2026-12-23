<?php

namespace App\Filament\Netrex\Pages;

use App\Filament\Netrex\Pages\Concerns\CallsDesk;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use App\Modules\Support\StaffAccounts;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/** Netrex staff accounts, super admin only (PRM-1, PRM-4, Q-256). */
class StaffPage extends Page implements HasTable
{
    use CallsDesk, InteractsWithTable;

    protected static ?string $slug = 'staff';

    protected static ?string $navigationLabel = 'Staff';

    protected static ?string $title = 'Netrex staff';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 50;

    private const ROLES = ['support' => 'Support', 'super_admin' => 'Super admin'];

    public static function canAccess(): bool
    {
        return self::isSuperAdmin();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => collect($this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->staff($by)))
                ->mapWithKeys(fn (object $s) => [(string) $s->id => (array) $s])->all())
            ->columns([
                TextColumn::make('name')->label('Name')->description(fn (array $record) => $record['email']),
                TextColumn::make('role')->label('Role')->formatStateUsing(fn (string $state) => self::ROLES[$state]),
                TextColumn::make('has_app_code')->label('App code')->formatStateUsing(fn (bool $state) => $state ? 'Set up' : 'Not set up'),
                TextColumn::make('disabled')->label('Account')->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Disabled' : 'Active')
                    ->color(fn (bool $state) => $state ? 'gray' : 'success'),
            ])
            ->recordActions([
                Action::make('resetCode')->label('Reset app code')->link()
                    ->visible(fn (array $record) => $record['has_app_code'] && ! $record['disabled'])
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record) => "For a lost phone. {$record['name']} sets up a new code at the next sign-in, with the password alone, so check it is really them asking.")
                    ->action(fn (array $record) => $this->desk(
                        fn (NetrexDesk $desk, Staff $by) => $desk->resetCode($by, $record['email']),
                        "App code reset for {$record['name']}",
                    )),
                Action::make('disable')->label('Disable')->link()->color('danger')
                    ->visible(fn (array $record) => ! $record['disabled'] && $record['id'] !== self::staffMember()?->id)
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record) => "{$record['name']} is signed out here and in every store. An account cannot be enabled again.")
                    ->action(fn (array $record) => $this->desk(
                        fn (NetrexDesk $desk, Staff $by) => $desk->disableStaff($by, $record['email']),
                        "{$record['name']} disabled",
                    )),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createStaff')->label('New staff account')
                ->schema([
                    TextInput::make('name')->label('Name')->required()->maxLength(100)->helperText('Shown in audit trails.'),
                    TextInput::make('email')->label('Email')->email()->required(),
                    Select::make('role')->label('Role')->options(self::ROLES)->default('support')->required()->selectablePlaceholder(false),
                    TextInput::make('password')->label('Password')->password()->revealable()->required()->minLength(StaffAccounts::MIN_PASSWORD),
                ])
                ->action(fn (array $data) => $this->desk(
                    fn (NetrexDesk $desk, Staff $by) => $desk->createStaff($by, $data['email'], $data['name'], $data['role'], $data['password']),
                    "{$data['name']} added",
                )),
        ];
    }
}
