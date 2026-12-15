<?php

namespace App\Filament\Pages;

use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use App\Modules\Users\RolePermissions;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * What each role may do (PRM-1, PRM-2; Q-186), owner only. The owner ticks permissions for
 * managers, qualified persons and cashiers; the owner always has every permission. Store settings,
 * users and roles, permissions, support access and the audit log stay with the owner. Every change
 * goes through App\Modules\Users\RolePermissions and is an audit event.
 */
class PermissionsPage extends Page
{
    protected static ?string $slug = 'permissions';

    protected static ?string $navigationLabel = 'Permissions';

    protected static ?string $title = 'Permissions';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    protected static ?int $navigationSort = 80;

    private const ROLE_LABELS = ['manager' => 'Manager', 'qp' => 'Qualified person', 'cashier' => 'Cashier'];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role === 'owner' && ! $user->isDisabled();
    }

    public function mount(): void
    {
        $this->form->fill(app(RolePermissions::class)->matrix($this->user()));
    }

    public function form(Schema $schema): Schema
    {
        $lists = [];
        foreach (Permissions::EDITABLE_ROLES as $role) {
            $lists[] = Section::make(self::ROLE_LABELS[$role])
                ->schema([
                    CheckboxList::make($role)->hiddenLabel()->options(Permissions::LABELS)->columns(2)->bulkToggleable(),
                ]);
        }

        return $schema
            ->components([
                Section::make('Owner')
                    ->description('The owner can do everything, including store settings, users, permissions, support access and the audit log. These are not given to other roles.'),
                ...$lists,
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label('Save')->submit('save')]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();
        foreach (Permissions::EDITABLE_ROLES as $role) {
            app(RolePermissions::class)->setRole($role, array_values((array) ($data[$role] ?? [])), $this->user());
        }

        Notification::make()->success()->title('Saved')->send();
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
