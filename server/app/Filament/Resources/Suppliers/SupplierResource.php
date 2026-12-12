<?php

namespace App\Filament\Resources\Suppliers;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\Suppliers\Pages\CreateSupplier;
use App\Filament\Resources\Suppliers\Pages\EditSupplier;
use App\Filament\Resources\Suppliers\Pages\ListSuppliers;
use App\Modules\Stock\Models\Supplier;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Suppliers of the tenant, kept by an owner or manager (STK-6, Q-093). */
class SupplierResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny', 'create', 'update'];

    protected static ?string $model = Supplier::class;

    protected static ?string $navigationLabel = 'Suppliers';

    protected static string|UnitEnum|null $navigationGroup = 'Receiving';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(200)->unique(ignoreRecord: true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')->searchable()->sortable()])
            ->defaultSort('name')
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSuppliers::route('/'),
            'create' => CreateSupplier::route('/create'),
            'edit' => EditSupplier::route('/{record}/edit'),
        ];
    }
}
