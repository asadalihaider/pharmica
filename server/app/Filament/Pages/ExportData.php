<?php

namespace App\Filament\Pages;

use App\Modules\Tenancy\DataExport;
use App\Modules\Tenancy\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * The owner's Export data page (PRM-6, Q-220): CSV downloads through App\Modules\Tenancy\DataExport,
 * available whether or not the store is paid.
 */
class ExportData extends Page
{
    protected static ?string $slug = 'export-data';

    protected static ?string $navigationLabel = 'Export data';

    protected static ?string $title = 'Export data';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role === 'owner';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Download your store\'s data')
                ->schema([
                    Text::make('Each download is a CSV file (opens in Excel) for every branch: amounts in paisa, quantities in base units. Export works even when the store is unpaid.'),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')
                ->label('Download CSV')
                ->schema([
                    Select::make('dataset')->label('Data')->options(DataExport::DATASETS)->required()->live(),
                    DatePicker::make('from')->label('From')->native()->format('Y-m-d')
                        ->visible(fn (Get $get) => in_array($get('dataset'), DataExport::RANGED, true))->required(),
                    DatePicker::make('to')->label('To')->native()->format('Y-m-d')
                        ->visible(fn (Get $get) => in_array($get('dataset'), DataExport::RANGED, true))->required(),
                ])
                ->action(function (array $data): ?StreamedResponse {
                    $user = Filament::auth()->user();
                    $dataset = (string) $data['dataset'];

                    try {
                        $csv = app(DataExport::class)->csv($user, $dataset, $data['from'] ?? null, $data['to'] ?? null);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Nothing exported')->body($e->getMessage())->send();

                        return null;
                    }

                    $slug = DB::selectOne('select slug from tenants where id = ?', [$user->tenant_id])->slug;
                    $name = "{$slug}-{$dataset}-".CarbonImmutable::now('Asia/Karachi')->toDateString().'.csv';

                    return response()->streamDownload(function () use ($csv): void {
                        echo $csv;
                    }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }
}
