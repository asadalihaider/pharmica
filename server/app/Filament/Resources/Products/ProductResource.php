<?php

namespace App\Filament\Resources\Products;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Modules\Stock\CounterProducts;
use App\Modules\Stock\Exceptions\ActivationRefused;
use App\Modules\Stock\Models\Product;
use App\Modules\Stock\ProductActivation;
use App\Modules\Stock\ReceivingOptions;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The global catalog, for activating products in the user's branch with a trade price for a chosen
 * pack (STK-7; Q-113, Q-114), through App\Modules\Stock\ProductActivation. Owner and manager. The
 * suspense product is not offered. Searchable by brand name and by pack GTIN.
 */
class ProductResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny'];

    protected static ?string $model = Product::class;

    protected static ?string $navigationLabel = 'Products';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('brand_name')->label('Product')->searchable()->sortable(),
                TextColumn::make('manufacturer'),
                TextColumn::make('gtins')->label('GTINs')
                    ->state(fn (Product $record) => $record->packs->pluck('gtin')->filter()->implode(', '))
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas(
                        'packs',
                        fn (Builder $packs) => $packs->where('gtin', 'like', '%'.addcslashes($search, '%_\\').'%'),
                    )),
                TextColumn::make('activation')->label('In this branch')
                    ->state(fn (Product $record) => self::activation((int) $record->getKey())),
                // CAT-3 (Q-216): Netrex links each product to its medicine concept before go-live.
                TextColumn::make('linked')->label('Linked')
                    ->state(fn (Product $record) => $record->concept_id === null ? 'Not yet linked' : 'linked'),
                TextColumn::make('counter')->label('On counter')
                    ->state(fn (Product $record) => self::pinned((int) $record->getKey()) ? 'shown' : ''),
            ])
            ->defaultSort('brand_name')
            ->recordActions([
                Action::make('showOnCounter')
                    ->label('Show on counter')
                    ->visible(fn (Product $record) => ! self::pinned((int) $record->getKey()))
                    ->action(function (Product $record): void {
                        app(CounterProducts::class)->pin((int) $record->getKey(), self::actor());
                        Notification::make()->success()->title("{$record->brand_name} shown on the counter")->send();
                    }),
                Action::make('hideFromCounter')
                    ->label('Hide from counter')
                    ->visible(fn (Product $record) => self::pinned((int) $record->getKey()))
                    ->action(function (Product $record): void {
                        app(CounterProducts::class)->unpin((int) $record->getKey(), self::actor());
                        Notification::make()->success()->title("{$record->brand_name} hidden from the counter")->send();
                    }),
                Action::make('activate')
                    ->label('Activate')
                    ->schema([
                        Select::make('pack_id')->label('Pack the trade price is for')
                            ->options(fn (Product $record) => app(ReceivingOptions::class)->packs((int) $record->getKey()))
                            ->required(),
                        TextInput::make('trade_price_paisa')->label('Trade price for that pack (paisa)')
                            ->required()->integer()->minValue(0),
                    ])
                    ->action(function (Product $record, array $data): void {
                        try {
                            app(ProductActivation::class)->activate((int) $record->getKey(), (int) $data['pack_id'], (int) $data['trade_price_paisa'], self::actor());
                        } catch (ActivationRefused $e) {
                            throw ValidationException::withMessages([
                                $e->reason === 'pack_not_of_product' ? 'mountedActions.0.data.pack_id' : 'mountedActions.0.data.trade_price_paisa' => self::refusal($e->reason),
                            ]);
                        }

                        Notification::make()->success()->title("{$record->brand_name} activated")->send();
                    }),
            ]);
    }

    /** @return Builder<Product> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->catalog()->with('packs');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
        ];
    }

    public static function refusal(string $reason): string
    {
        return match ($reason) {
            'unknown_product' => 'This product is not in the catalog.',
            'pack_not_of_product' => 'Choose one of this product\'s packs.',
            'trade_price_required' => 'A trade price of 0 or more is required.',
            'unknown_gtin' => 'No pack in the catalog has this GTIN.',
            default => $reason,
        };
    }

    public static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    private static function pinned(int $productId): bool
    {
        return DB::selectOne(
            'select 1 from tenant_products where branch_id = ? and product_id = ? and pinned_at is not null',
            [(int) self::actor()->branch_id, $productId],
        ) !== null;
    }

    private static function activation(int $productId): string
    {
        $row = DB::selectOne(
            'select activated_at, trade_price_paisa, trade_price_units from tenant_products where branch_id = ? and product_id = ?',
            [(int) self::actor()->branch_id, $productId],
        );

        if ($row === null || $row->activated_at === null) {
            return 'not active';
        }

        return sprintf('active, TP %d paisa per %d units', $row->trade_price_paisa, $row->trade_price_units);
    }
}
