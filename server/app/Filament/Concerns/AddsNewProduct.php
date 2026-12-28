<?php

namespace App\Filament\Concerns;

use App\Filament\Forms\RupeesInput;
use App\Modules\Catalog\GtinInCatalog;
use App\Modules\Catalog\StoreProducts;
use App\Modules\Tenancy\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "New product (not in the catalog)" on the receiving pages (CAT-3, Q-212): adds an unlinked
 * product with one pack to the catalog and the linking queue, to be picked on a line at once.
 */
trait AddsNewProduct
{
    protected function getHeaderActions(): array
    {
        return [
            Action::make('newProduct')
                ->label('New product (not in the catalog)')
                ->modalDescription('Only for a product the catalog does not have. It is added now, unlinked, and Netrex links it to its medicine the same day.')
                ->schema([
                    TextInput::make('brand_name')->label('Brand name')->required()->maxLength(200),
                    TextInput::make('manufacturer')->required()->maxLength(200),
                    TextInput::make('pack_units')->label('Units per pack')->required()->integer()->minValue(1)->maxValue(1_000_000),
                    TextInput::make('pack_name')->label('Pack name (Strip, Box, Bottle)')->maxLength(50),
                    TextInput::make('gtin')->label('Barcode (GTIN)')->maxLength(50)
                        ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                            $brand = trim((string) $value) === '' ? null : DB::selectOne(
                                'select p.brand_name from packs k join products p on p.id = k.product_id where k.gtin = ? order by k.id limit 1',
                                [trim((string) $value)],
                            )?->brand_name;
                            if ($brand !== null) {
                                $fail((new GtinInCatalog($brand))->getMessage());
                            }
                        }),
                    RupeesInput::make('reference_mrp')->label('MRP per pack')->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    /** @var User $user */
                    $user = Filament::auth()->user();

                    try {
                        app(StoreProducts::class)->add(['reference_mrp_paisa' => RupeesInput::paisa($data['reference_mrp'])] + $data, $user);
                    } catch (GtinInCatalog|InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Product not added')->body($e->getMessage())->send();
                        $action->halt();
                    }

                    Notification::make()->success()
                        ->title("{$data['brand_name']} added to the catalog")
                        ->body('Pick it on a line. It sells as "not yet linked" until Netrex links it.')
                        ->send();
                }),
        ];
    }
}
