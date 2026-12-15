<?php

namespace App\Filament\Pages;

use App\Modules\Tenancy\DiscountLimit;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\RefundCap;
use App\Modules\Tenancy\StoreName;
use App\Modules\Tenancy\TaxProfiles;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * The owner's store screen: the store's name (Q-146), the tax profile (D10, STK-3, TEN-2; Q-094,
 * Q-110), the bill discount limit (PRM-2, Q-127) and the offline refund cap (RET-1, Q-162). Saved through App\Modules\Tenancy\StoreName,
 * TaxProfiles and DiscountLimit; the tax profile applies to invoices posted afterwards.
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
        $this->form->fill([
            'name' => app(StoreName::class)->current($this->user()),
            'tax_profile' => app(TaxProfiles::class)->current($this->user()),
            'max_discount_percent' => app(DiscountLimit::class)->current($this->user()),
            'offline_refund_cap_rupees' => app(RefundCap::class)->current($this->user()),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Store name')
                    ->helperText('Shown on the counters\' top bar and lock screen.')
                    ->required()
                    ->maxLength(StoreName::MAX_LENGTH),
                Select::make('tax_profile')
                    ->label('Sales tax registration')
                    ->options([
                        'unregistered' => 'Unregistered: purchase tax is part of cost',
                        'registered' => 'Registered: purchase tax is input tax',
                    ])
                    ->helperText('Applies to purchase invoices posted from now on; posted invoices keep theirs.')
                    ->required()
                    ->selectablePlaceholder(false),
                TextInput::make('max_discount_percent')
                    ->label('Largest bill discount at the counter (%)')
                    ->helperText('A whole percent from 0 to 100. 0 means no discount at the counter.')
                    ->required()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(100),
                TextInput::make('offline_refund_cap_rupees')
                    ->label('Cash refunds per shift while a counter is offline (Rs)')
                    ->helperText('Whole rupees. Online refunds have no cap. 0 means no cash refunds while offline.')
                    ->required()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(RefundCap::MAX_RUPEES)
                    ->prefix('Rs'),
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

        app(StoreName::class)->set((string) $data['name'], $this->user());
        app(TaxProfiles::class)->set((string) $data['tax_profile'], $this->user());
        app(DiscountLimit::class)->set((int) $data['max_discount_percent'], $this->user());
        app(RefundCap::class)->set((int) $data['offline_refund_cap_rupees'], $this->user());

        Notification::make()->success()->title('Saved')->send();
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
