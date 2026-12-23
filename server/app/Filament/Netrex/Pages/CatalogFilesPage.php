<?php

namespace App\Filament\Netrex\Pages;

use App\Filament\Netrex\Pages\Concerns\CallsDesk;
use App\Modules\Catalog\Exceptions\WorksheetRefused;
use App\Modules\Stock\CatalogImport;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Catalog files, super admin only (Q-256): import products (CAT-1), and take the classification
 * worksheet to the pharmacist and their signed answers back (CAT-2, Q-228).
 */
class CatalogFilesPage extends Page
{
    use CallsDesk;

    protected static ?string $slug = 'catalog-files';

    protected static ?string $navigationLabel = 'Catalog files';

    protected static ?string $title = 'Catalog files';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowUp;

    protected static ?int $navigationSort = 40;

    public static function canAccess(): bool
    {
        return self::isSuperAdmin();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Products')
                ->description('Adds products and packs by GTIN. A GTIN already in the catalog is skipped.')
                ->schema([Actions::make([$this->importCatalogAction()])]),
            Section::make('Medicine classification')
                ->description('Download the worksheet, have the pharmacist fill in and sign it, then import their answers. Keep the signed copy.')
                ->schema([Actions::make([$this->downloadWorksheetAction(), $this->importWorksheetAction()])]),
        ]);
    }

    public function importCatalogAction(): Action
    {
        return Action::make('importCatalog')->label('Import products')
            ->modalDescription('A CSV whose first line is '.CatalogImport::HEADER.', optionally followed by ,pack_name.')
            ->schema([self::csvField()])
            ->action(function (array $data): void {
                $result = $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->importCatalog($by, self::contents($data['file'])));

                self::report(
                    "{$result->packs} packs added ({$result->products} new products), {$result->skipped} already in the catalog, ".count($result->rejected).' bad lines',
                    $result->rejected,
                );
            });
    }

    public function downloadWorksheetAction(): Action
    {
        return Action::make('downloadWorksheet')->label('Download worksheet')->color('gray')
            ->schema([
                Select::make('rule_version')->label('Rules')->required()->selectablePlaceholder(false)->default('PB_DR_2007')
                    ->options(fn () => $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->ruleVersions($by))),
                Toggle::make('all')->label('Include medicines already classified, with their answers'),
            ])
            ->action(function (array $data): StreamedResponse {
                $worksheet = $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->worksheet($by, (string) $data['rule_version'], (bool) ($data['all'] ?? false)));

                return response()->streamDownload(
                    function () use ($worksheet): void {
                        echo $worksheet['csv'];
                    },
                    'worksheet-'.now('Asia/Karachi')->format('Y-m-d').'.csv',
                    ['Content-Type' => 'text/csv'],
                );
            });
    }

    public function importWorksheetAction(): Action
    {
        return Action::make('importWorksheet')->label('Import signed worksheet')
            ->modalDescription('One wrong row refuses the whole file. Blank rows are skipped.')
            ->schema([
                self::csvField(),
                TextInput::make('verified_by')->label('Pharmacist')->required()->helperText('Name and registration number, as signed.'),
                DatePicker::make('verified_on')->label('Signed on')->required()->maxDate(fn () => now('Asia/Karachi')->toDateString()),
            ])
            ->action(function (array $data): void {
                try {
                    $result = $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->classify($by, self::contents($data['file']), $data['verified_by'], substr((string) $data['verified_on'], 0, 10)));
                } catch (WorksheetRefused $e) {
                    self::report($e->getMessage(), $e->lines, failed: true);

                    throw new Halt;
                }

                self::report("{$result->classified} classified, {$result->unchanged} unchanged, {$result->blank} left blank", []);
            });
    }

    private static function csvField(): FileUpload
    {
        return FileUpload::make('file')->label('CSV file')->required()->storeFiles(false)
            ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel']);
    }

    private static function contents(mixed $file): string
    {
        return $file instanceof TemporaryUploadedFile ? (string) $file->get() : '';
    }

    /** @param  array<int, string>  $badLines  line number => reason */
    private static function report(string $title, array $badLines, bool $failed = false): void
    {
        $shown = [];
        foreach (array_slice($badLines, 0, 50, true) as $line => $reason) {
            $shown[] = e("line {$line}: {$reason}");
        }
        if (count($badLines) > 50) {
            $shown[] = 'and '.(count($badLines) - 50).' more';
        }

        Notification::make()->persistent()
            ->{$failed ? 'danger' : ($badLines === [] ? 'success' : 'warning')}()
            ->title($title)
            ->body($shown === [] ? null : new HtmlString(implode('<br>', $shown)))
            ->send();
    }
}
