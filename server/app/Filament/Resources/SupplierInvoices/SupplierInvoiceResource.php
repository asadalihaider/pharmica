<?php

namespace App\Filament\Resources\SupplierInvoices;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Forms\RupeesInput;
use App\Filament\Resources\SupplierInvoices\Pages\CreateSupplierInvoice;
use App\Filament\Resources\SupplierInvoices\Pages\ListSupplierInvoices;
use App\Modules\Stock\Models\SupplierInvoice;
use App\Modules\Stock\ReceivingOptions;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Purchase invoice entry (STK-6, Q-093 to Q-096): owner and manager only. Posted at once by
 * App\Modules\Stock\PurchasePoster; posted invoices are never edited (TXN-3). Amounts are typed
 * in rupees and stored in paisa (Q-264).
 */
class SupplierInvoiceResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny', 'create'];

    protected static ?string $model = SupplierInvoice::class;

    protected static ?string $navigationLabel = 'Purchase invoices';

    protected static string|UnitEnum|null $navigationGroup = 'Receiving';

    public static function form(Schema $schema): Schema
    {
        $options = app(ReceivingOptions::class);

        return $schema->components([
            Select::make('supplier_id')->label('Supplier')->required()->searchable()
                ->options(fn () => $options->suppliers()),
            TextInput::make('invoice_number')->required()->maxLength(100),
            DatePicker::make('invoice_date')->required()->native(false)->format('Y-m-d'),
            Toggle::make('reissue_confirmed')
                ->label('Confirm re-issue of an invoice already entered')
                ->helperText('Only when the supplier has re-issued the same invoice number and date (STK-6).')
                ->default(false),
            BatchFields::warningsToggle()->visible(fn () => BatchFields::on()),
            Repeater::make('lines')->required()->minItems(1)->columns(4)->columnSpanFull()->schema([
                Select::make('product_id')->label('Product')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => $options->searchProducts($search))
                    ->getOptionLabelUsing(fn ($value) => $options->productName((int) $value))
                    ->afterStateUpdated(fn ($state, Get $get, Set $set) => BatchFields::prefill($state, $get, $set, 'batches')),
                Select::make('pack_id')->label('Pack')->required()
                    ->options(fn (Get $get) => $options->packs(self::id($get('product_id')))),
                TextInput::make('billed_packs')->required()->integer()->minValue(1),
                TextInput::make('bonus_packs')->required()->integer()->minValue(0)->default(0),
                RupeesInput::make('rate')->label('Rate per pack')->required()->live(onBlur: true)
                    ->helperText(fn (Get $get) => $options->aboveMrp(self::id($get('product_id')), self::id($get('pack_id')), $get('rate'), self::actor())),
                RupeesInput::make('discount')->label('Discount on the line')->required()->default('0'),
                RupeesInput::make('tax')->label('Tax on the line')->required()->default('0'),
                Select::make('quick_receive_line_id')->label('Settles quick-receive line')->nullable()
                    ->options(fn (Get $get) => $options->openQuickReceiveLines(self::id($get('product_id')), (int) Filament::auth()->user()?->branch_id)),
                BatchFields::repeater()->visible(fn () => BatchFields::on()),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('invoice_date')->date()->sortable(),
                TextColumn::make('invoice_number')->searchable(),
                TextColumn::make('supplier.name')->label('Supplier'),
                TextColumn::make('tax_profile'),
                TextColumn::make('reissue_confirmed_by_user_id')->label('Re-issue confirmed by'),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupplierInvoices::route('/'),
            'create' => CreateSupplierInvoice::route('/create'),
        ];
    }

    private static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    public static function id(mixed $value): ?int
    {
        return filled($value) ? (int) $value : null;
    }
}
