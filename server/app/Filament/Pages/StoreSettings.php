<?php

namespace App\Filament\Pages;

use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TaxProfiles;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * The owner's store screen: the tax profile only (D10, STK-3, TEN-2; Q-094, Q-110). Saved through
 * App\Modules\Tenancy\TaxProfiles; it applies to invoices posted afterwards.
 *
 * @property-read Schema $form
 */
class StoreSettings extends Page
{
    protected static ?string $slug = 'store-settings';

    protected static ?string $navigationLabel = 'Store';

    protected static ?string $title = 'Store';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role === 'owner';
    }

    public function mount(): void
    {
        $this->form->fill(['tax_profile' => app(TaxProfiles::class)->current($this->user())]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('tax_profile')
                    ->label('Sales tax registration')
                    ->options([
                        'unregistered' => 'Unregistered: purchase tax is part of cost',
                        'registered' => 'Registered: purchase tax is input tax',
                    ])
                    ->helperText('Applies to purchase invoices posted from now on; posted invoices keep theirs.')
                    ->required()
                    ->selectablePlaceholder(false),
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

        app(TaxProfiles::class)->set((string) $data['tax_profile'], $this->user());

        Notification::make()->success()->title('Saved')->send();
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
