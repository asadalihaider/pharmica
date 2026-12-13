<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Modules\Stock\ProductActivation;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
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

    protected function getHeaderActions(): array
    {
        return [
            Action::make('activateCsv')
                ->label('Activate from CSV')
                ->modalDescription('A CSV whose first line is '.ProductActivation::CSV_HEADER.'. Each line activates the product of that pack at that trade price for the pack.')
                ->schema([
                    FileUpload::make('file')->label('CSV file')->required()->storeFiles(false)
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
