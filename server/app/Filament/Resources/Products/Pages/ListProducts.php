<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Modules\Stock\ProductActivation;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The catalog list, and the store's CSV of GTIN and trade price that activates the branch's
 * products, each at the price for the pack its GTIN names (STK-7; Q-113, Q-114).
 */
class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    /** How many of the store's active products Netrex has still to link (CAT-3, Q-216). */
    public function getSubheading(): ?string
    {
        $count = (int) DB::selectOne(
            'select count(distinct tp.product_id) as n from tenant_products tp join products p on p.id = tp.product_id
             where tp.activated_at is not null and p.concept_id is null and not p.is_suspense',
        )->n;

        return $count === 0 ? null : "{$count} active products not yet linked: they sell flagged until Netrex links them.";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('activateCsv')
                ->label('Activate from CSV')
                ->modalDescription('A CSV whose first line is '.ProductActivation::CSV_HEADER.'. Each line activates the product of that pack at that trade price for the pack, in rupees (529.50).')
                ->schema([
                    FileUpload::make('file')->label('CSV file')->required()->validationMessages(['required' => 'Choose a CSV file.'])->storeFiles(false)
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel']),
                ])
                ->action(function (array $data): void {
                    $file = $data['file'];
                    $csv = $file instanceof TemporaryUploadedFile ? (string) $file->get() : '';

                    try {
                        $result = app(ProductActivation::class)->activateCsv($csv, ProductResource::actor());
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Nothing activated')->body($e->getMessage())->send();

                        return;
                    }

                    $lines = collect($result->rejected)
                        ->map(fn (string $reason, int $line) => "line {$line}: ".ProductResource::refusal($reason))
                        ->implode("\n");

                    Notification::make()->persistent()
                        ->{$result->rejected === [] ? 'success' : 'warning'}()
                        ->title("{$result->activated} products activated, ".count($result->rejected).' lines rejected')
                        ->body($lines === '' ? null : new HtmlString(nl2br(e($lines))))
                        ->send();
                }),
        ];
    }
}
