<?php

namespace App\Filament\Resources\SupplierReturns;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource;
use App\Filament\Resources\SupplierReturns\Pages\CreateSupplierReturn;
use App\Filament\Resources\SupplierReturns\Pages\ListSupplierReturns;
use App\Modules\Stock\Exceptions\ReturnRefused;
use App\Modules\Stock\Models\SupplierReturnLine;
use App\Modules\Stock\ReceivingOptions;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Returns to a distributor (RET-4; Q-171, Q-172, Q-177 to Q-179), owner and manager only. The
 * list is the open claims, each with its age and value, and two actions: Record credit (credit
 * note number, date and total; for a registered store, the sales tax in it) and Cancel (units back
 * where they came from). The create page sends stock from the shelf or a whole quarantine lot.
 * Every change goes through App\Modules\Stock\SupplierReturns; this screen only maps input.
 */
class SupplierReturnResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny', 'create'];

    protected const PERMISSION = Permissions::SUPPLIER_RETURNS;

    protected static ?string $model = SupplierReturnLine::class;

    protected static ?string $slug = 'supplier-returns';

    protected static ?string $navigationLabel = 'Returns to distributor';

    protected static ?string $modelLabel = 'return to distributor';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    public const REASONS = ['saleable' => 'Saleable', 'expired' => 'Expired', 'damaged' => 'Damaged', 'recalled' => 'Recalled'];

    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<SupplierReturnLine> $query */
        $query = parent::getEloquentQuery();

        return $query->openClaims();
    }

    public static function form(Schema $schema): Schema
    {
        $options = app(ReceivingOptions::class);

        return $schema->components([
            Select::make('supplier_id')->label('Distributor')->required()->searchable()
                ->options(fn () => $options->suppliers()),
            Repeater::make('lines')->required()->minItems(1)->columns(3)->columnSpanFull()->schema([
                Select::make('product_id')->label('Product')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => $options->searchProducts($search))
                    ->getOptionLabelUsing(fn ($value) => $options->productName((int) $value)),
                Select::make('reason')->label('Reason')->required()->options(self::REASONS),
                Select::make('quarantine_lot_id')->label('From quarantine (whole lot)')->placeholder('From the shelf')->live()
                    ->options(fn (Get $get) => self::quarantineLots(SupplierInvoiceResource::id($get('product_id')))),
                Select::make('pack_id')->label('Pack')
                    ->required(fn (Get $get) => blank($get('quarantine_lot_id')))
                    ->hidden(fn (Get $get) => filled($get('quarantine_lot_id')))
                    ->options(fn (Get $get) => $options->packs(SupplierInvoiceResource::id($get('product_id')))),
                TextInput::make('packs')->label('Packs')->integer()->minValue(1)
                    ->required(fn (Get $get) => blank($get('quarantine_lot_id')))
                    ->hidden(fn (Get $get) => filled($get('quarantine_lot_id'))),
                Select::make('batch_id')->label('Batch (optional)')
                    ->options(fn (Get $get) => self::batches(SupplierInvoiceResource::id($get('product_id')))),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('supplier_name')->label('Distributor'),
                TextColumn::make('product_name')->label('Medicine'),
                TextColumn::make('reason')->label('Reason')->formatStateUsing(fn (string $state) => self::REASONS[$state] ?? $state),
                TextColumn::make('batch_number')->label('Batch')->placeholder('—'),
                TextColumn::make('open_units')->label('Units'),
                TextColumn::make('open_cost_paisa')->label('Value at cost')->formatStateUsing(fn ($state) => 'Rs '.BatchFields::rupees((int) $state)),
                TextColumn::make('age_days')->label('Age')->formatStateUsing(fn ($state) => ((int) $state).' days'),
            ])
            ->defaultSort('returned_at')
            ->emptyStateHeading('No open claims')
            ->recordActions([
                Action::make('credit')
                    ->label('Record credit')
                    ->schema([
                        TextInput::make('credit_note_number')->label('Credit note number')->required()->maxLength(50),
                        DatePicker::make('credit_note_date')->label('Credit note date')->required(),
                        BatchFields::mrp('credit')->label('Credit note total for this line (Rs)')->required()
                            ->default(fn (SupplierReturnLine $record) => BatchFields::rupees(app(SupplierReturns::class)->suggestedCredit((int) $record->id, self::actor())))
                            ->helperText('Suggested from the net billed cost. Enter 0 if the distributor rejected it.'),
                        BatchFields::mrp('tax')->label('Of which sales tax (Rs)')->default('0')
                            ->visible(fn () => self::registered()),
                    ])
                    ->action(function (SupplierReturnLine $record, array $data, Action $action): void {
                        self::run($action, fn () => app(SupplierReturns::class)->credit(
                            (int) $record->id,
                            (int) BatchFields::paisa((string) $data['credit']),
                            (int) BatchFields::paisa((string) ($data['tax'] ?? '0')),
                            (string) $data['credit_note_number'],
                            (string) $data['credit_note_date'],
                            self::actor(),
                        ), 'Credit recorded');
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->color('gray')
                    ->modalDescription('The units go back where they came from at the cost held. A quarantine lot goes back whole.')
                    ->schema([
                        TextInput::make('units')->label('Units (tablets, ml…)')->required()->integer()->minValue(1)
                            ->default(fn (SupplierReturnLine $record) => (int) $record->getAttribute('open_units')),
                    ])
                    ->action(function (SupplierReturnLine $record, array $data, Action $action): void {
                        self::run($action, fn () => app(SupplierReturns::class)->cancel((int) $record->id, (int) $data['units'], self::actor()), 'Cancelled');
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupplierReturns::route('/'),
            'create' => CreateSupplierReturn::route('/create'),
        ];
    }

    /** @return array<int, string> the product's lots still in quarantine */
    private static function quarantineLots(?int $productId): array
    {
        if ($productId === null) {
            return [];
        }

        return DB::table('return_lines')->where('product_id', $productId)->where('state', 'quarantine')->orderBy('id')
            ->get(['id', 'quantity_base_units'])
            ->mapWithKeys(fn ($l) => [(int) $l->id => "Lot {$l->id}: {$l->quantity_base_units} units"])->all();
    }

    /** @return array<int, string> the product's batches */
    private static function batches(?int $productId): array
    {
        if ($productId === null) {
            return [];
        }

        return DB::table('batches')->where('product_id', $productId)->orderByDesc('expiry')
            ->get(['id', 'number', 'expiry'])
            ->mapWithKeys(fn ($b) => [(int) $b->id => $b->number.' (exp '.substr((string) $b->expiry, 5, 2).'/'.substr((string) $b->expiry, 0, 4).')'])->all();
    }

    private static function registered(): bool
    {
        return DB::selectOne('select tax_profile from tenants where id = ?', [(int) self::actor()->tenant_id])?->tax_profile === 'registered';
    }

    private static function run(Action $action, \Closure $call, string $done): void
    {
        try {
            $call();
        } catch (ReturnRefused $e) {
            Notification::make()->danger()->title(match ($e->reason) {
                'over_open_units' => 'That is more than is still open on this line.',
                'part_of_lot' => 'A quarantine lot comes back whole.',
                'tax_over_credit' => 'The sales tax cannot be more than the credit.',
                'tax_unregistered' => 'An unregistered store enters no sales tax.',
                'line_closed' => 'This line is already closed.',
                default => $e->getMessage(),
            })->send();
            $action->halt();
        }
        Notification::make()->success()->title($done)->send();
    }

    private static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
