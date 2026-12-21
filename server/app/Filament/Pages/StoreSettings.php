<?php

namespace App\Filament\Pages;

use App\Modules\Tenancy\BatchesAtReceiving;
use App\Modules\Tenancy\BranchCode;
use App\Modules\Tenancy\DiscountLimit;
use App\Modules\Tenancy\ExpiryMargin;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\RefundCap;
use App\Modules\Tenancy\ReturnWindow;
use App\Modules\Tenancy\SellThrough;
use App\Modules\Tenancy\StoreName;
use App\Modules\Tenancy\TaxProfiles;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * The owner's store screen: the store's name (Q-146), the tax profile (D10, STK-3, TEN-2; Q-094,
 * Q-110), the bill discount limit (PRM-2, Q-127), the offline refund cap (RET-1, Q-162), the
 * return window (RET-1, Q-163) and the branch code that starts receipt numbers (SYN-3, Q-164). Saved through App\Modules\Tenancy\StoreName,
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
            'return_window_days' => app(ReturnWindow::class)->current($this->user()),
            'branch_code' => app(BranchCode::class)->current($this->user()),
            'batches_at_receiving' => app(BatchesAtReceiving::class)->current($this->user()),
            'sell_through' => app(SellThrough::class)->current($this->user()),
            'expiry_margin_days' => app(ExpiryMargin::class)->current($this->user()),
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
                    ->helperText(fn (Get $get) => $get('tax_profile') === 'registered'
                        ? 'Applies to purchase invoices posted from now on; posted invoices keep theirs. Sales still record no output tax: that comes in a later update, before a registered store goes live.'
                        : 'Applies to purchase invoices posted from now on; posted invoices keep theirs.')
                    ->live()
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
                TextInput::make('return_window_days')
                    ->label('Returns accepted within (days)')
                    ->helperText('Whole days from 1 to 90 after the sale. Older bills cannot be returned at the counter.')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(ReturnWindow::MAX_DAYS)
                    ->suffix('days'),
                TextInput::make('branch_code')
                    ->label('Receipt number prefix')
                    ->helperText('1 to 6 letters or digits, e.g. B1 or DHA. Receipts made after a counter\'s next sync start with it; earlier receipts keep their numbers.')
                    ->required()
                    ->maxLength(6)
                    ->regex('/^[A-Za-z0-9]{1,6}$/')
                    ->dehydrateStateUsing(fn (?string $state) => strtoupper(trim((string) $state)))
                    ->visible(fn () => app(BranchCode::class)->current($this->user()) !== null),
                Toggle::make('batches_at_receiving')
                    ->label('Batches at receiving')
                    ->helperText('Purchase invoices and quick-receives ask for batch, expiry and printed MRP. Counters price from them once they run the version with the price fix; the Devices screen shows any counter that needs an update, and it keeps charging the reference price until then.'),
                TextInput::make('expiry_margin_days')
                    ->label('Expiry margin (days)')
                    ->helperText('Whole days from 0 to 365. Counters ask the cashier to scan or pick the batch of a medicine with a batch that expires within this many days, and never sell an expired one. Stock received without batches is not covered.')
                    ->required()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(ExpiryMargin::MAX_DAYS)
                    ->suffix('days'),
                Toggle::make('sell_through')
                    ->label('Sell beyond stock')
                    ->helperText('Online counters may sell a counted medicine below zero without a manager\'s override. Such sales are flagged for review. Medicines never counted are never stopped.'),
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
        app(ReturnWindow::class)->set((int) $data['return_window_days'], $this->user());
        app(BatchesAtReceiving::class)->set((bool) ($data['batches_at_receiving'] ?? false), $this->user());
        app(SellThrough::class)->set((bool) ($data['sell_through'] ?? false), $this->user());
        app(ExpiryMargin::class)->set((int) $data['expiry_margin_days'], $this->user());
        if (array_key_exists('branch_code', $data) && $data['branch_code'] !== null) {
            app(BranchCode::class)->set((string) $data['branch_code'], $this->user());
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
