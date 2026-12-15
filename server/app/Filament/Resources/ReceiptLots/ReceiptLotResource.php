<?php

namespace App\Filament\Resources\ReceiptLots;

use App\Filament\Concerns\OwnerOrManagerOnly;
use App\Filament\Resources\ReceiptLots\Pages\ListReceiptLots;
use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\Models\ReceiptLot;
use App\Modules\Stock\ReceiptLots;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Received batches (STK-2, Q-175, Q-176): each live receipt lot with its product, batch, expiry,
 * MRP, units, supplier and receipt time, for owners and managers. Two corrections, recorded and
 * never changing the posted invoice (TXN-3): split or relabel a lot's batches, and correct a
 * batch's printed MRP, which reaches counters as a receipt does. Every change goes through
 * App\Modules\Stock\ReceiptLots; this screen only maps input.
 */
class ReceiptLotResource extends Resource
{
    use OwnerOrManagerOnly;

    protected const ACTIONS = ['viewAny'];

    protected static ?string $model = ReceiptLot::class;

    protected static ?string $slug = 'receipt-lots';

    protected static ?string $navigationLabel = 'Received batches';

    protected static ?string $modelLabel = 'received batch';

    protected static string|UnitEnum|null $navigationGroup = 'Receiving';

    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<ReceiptLot> $query */
        $query = parent::getEloquentQuery();

        return $query->live();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('product_name')->label('Medicine')->searchable(query: fn (Builder $query, string $search) => $query->whereRaw(
                    'exists (select 1 from products p where p.id = receipt_lots.product_id and p.brand_name ilike ?)', ['%'.$search.'%'],
                )),
                TextColumn::make('batch_number')->label('Batch')
                    ->placeholder('—')
                    ->state(fn (ReceiptLot $record) => $record->not_printed ? 'Not printed' : $record->getAttribute('batch_number')),
                TextColumn::make('batch_expiry')->label('Expiry')->date('m/Y')->placeholder('—'),
                TextColumn::make('mrp_paisa')->label('MRP')->placeholder('—')
                    ->formatStateUsing(fn ($state) => $state === null ? null : 'Rs '.BatchFields::rupees((int) $state)),
                TextColumn::make('units_base_units')->label('Units'),
                TextColumn::make('supplier_name')->label('Supplier'),
                TextColumn::make('received_at')->label('Received')->dateTime('Y-m-d H:i', 'Asia/Karachi'),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No batches received yet')
            ->recordActions([
                Action::make('correct')
                    ->label('Correct batches')
                    ->modalDescription(fn (ReceiptLot $record) => "Split or relabel these {$record->units_base_units} units, in packs of {$record->margin_pack_units}. The posted invoice does not change.")
                    ->schema([BatchFields::repeater()->name('rows')->statePath('rows')->label('Batches')])
                    ->action(function (ReceiptLot $record, array $data, Action $action): void {
                        try {
                            app(ReceiptLots::class)->correct((int) $record->id, BatchFields::toData($data['rows'] ?? []), self::actor());
                        } catch (ReceivingRefused $e) {
                            $message = BatchFields::message($e);
                            Notification::make()->danger()->title($message === null ? $e->getMessage() : (string) reset($message))->send();
                            $action->halt();
                        }
                        Notification::make()->success()->title('Batches corrected')->send();
                    }),
                Action::make('correctMrp')
                    ->label('Correct MRP')
                    ->visible(fn (ReceiptLot $record) => $record->batch_id !== null)
                    ->modalDescription('Changes the MRP of this batch everywhere it was received. Counters get it at their next sync.')
                    ->schema([BatchFields::mrp('mrp')->required()])
                    ->action(function (ReceiptLot $record, array $data): void {
                        app(ReceiptLots::class)->correctBatchMrp((int) $record->batch_id, (int) BatchFields::paisa($data['mrp']), self::actor());
                        Notification::make()->success()->title('MRP corrected')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReceiptLots::route('/')];
    }

    private static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
