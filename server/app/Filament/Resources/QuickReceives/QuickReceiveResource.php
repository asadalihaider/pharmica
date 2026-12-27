<?php

namespace App\Filament\Resources\QuickReceives;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\QuickReceives\Pages\CreateQuickReceive;
use App\Filament\Resources\QuickReceives\Pages\ListQuickReceives;
use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource;
use App\Modules\Stock\Models\QuickReceive;
use App\Modules\Stock\ReceivingOptions;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Quick-receive entry (STK-6, Q-093): stock on the shelf at the last trade price before the
 * invoice is keyed. Owner and manager only; posted at once by App\Modules\Stock\QuickReceivePoster,
 * which chooses the rate. Never edited (TXN-3).
 */
class QuickReceiveResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny', 'create'];

    protected static ?string $model = QuickReceive::class;

    protected static ?string $navigationLabel = 'Quick-receives';

    protected static string|UnitEnum|null $navigationGroup = 'Receiving';

    public static function form(Schema $schema): Schema
    {
        $options = app(ReceivingOptions::class);

        return $schema->components([
            Select::make('supplier_id')->label('Supplier')->required()->searchable()
                ->options(fn () => $options->suppliers()),
            BatchFields::warningsToggle()->visible(fn () => BatchFields::on()),
            Repeater::make('lines')->required()->minItems(1)->columns(3)->columnSpanFull()->schema([
                Select::make('product_id')->label('Product')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => $options->searchProducts($search))
                    ->getOptionLabelUsing(fn ($value) => $options->productName((int) $value))
                    ->afterStateUpdated(fn ($state, Get $get, Set $set) => BatchFields::prefill($state, $get, $set, 'mrp')),
                Select::make('pack_id')->label('Pack')->required()
                    ->options(fn (Get $get) => $options->packs(SupplierInvoiceResource::id($get('product_id')))),
                TextInput::make('packs')->required()->integer()->minValue(1),
                // MRP is required, batch and expiry optional (Q-175).
                BatchFields::mrp('mrp')->required()->visible(fn () => BatchFields::on()),
                TextInput::make('batch_number')->label('Batch (optional)')->maxLength(50)->visible(fn () => BatchFields::on()),
                BatchFields::expiry('expiry')->label('Expiry (MM/YYYY, optional)')->visible(fn () => BatchFields::on()),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('received_at')->dateTime('Y-m-d H:i', 'Asia/Karachi')->sortable(),
                TextColumn::make('supplier.name')->label('Supplier'),
                TextColumn::make('unmatched_flagged_at')->label('Flagged unmatched')->dateTime('Y-m-d H:i', 'Asia/Karachi'),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuickReceives::route('/'),
            'create' => CreateQuickReceive::route('/create'),
        ];
    }
}
