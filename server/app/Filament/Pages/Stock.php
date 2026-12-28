<?php

namespace App\Filament\Pages;

use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\ReceivingAccess;
use App\Modules\Stock\ReceivingOptions;
use App\Modules\Stock\StockMarks;
use App\Modules\Stock\StockOverview;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnitEnum;

/**
 * The web Stock screen (STK-2, STK-4, SAF-2; Q-174 to Q-176), owner and manager only: one row per
 * product with stock in each state, the estimated nearest expiry and a status; the date expiry is
 * known from; the products priced below their newest batch, with the reason; each product's
 * movements; and a shelf check's three facts (batch gone, old stock gone, batch seen). Figures
 * come from App\Modules\Stock\StockOverview and marks go through StockMarks.
 */
class Stock extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'stock';

    protected static ?string $navigationLabel = 'Stock';

    protected static ?string $title = 'Stock';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    public const STATUSES = ['uncounted' => 'Uncounted', 'negative' => 'Negative', 'out' => 'Out', 'expiring' => 'Expires within the margin'];

    public const REASONS = ['uncounted' => 'Uncounted', 'old_stock' => 'Old stock', 'not_printed' => 'Not printed', 'older_batch' => 'Older batch'];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && ReceivingAccess::allows($user);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, int $page, int|string $recordsPerPage): LengthAwarePaginator {
                $rows = app(StockOverview::class)->page($this->user(), (string) $search, $page, (int) $recordsPerPage);

                return $rows->setCollection($rows->getCollection()->mapWithKeys(fn (object $r) => [$r->product_id => (array) $r]));
            })
            ->searchable()
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('name')->label('Medicine'),
                TextColumn::make('on_hand')->label('On hand'),
                TextColumn::make('in_packs')->label('In packs')
                    ->state(fn (array $record) => $record['on_hand'] > 0 ? "{$record['in_packs']} × {$record['pack_units']} + {$record['loose_units']}" : '—'),
                TextColumn::make('quarantine')->label('Quarantine'),
                TextColumn::make('with_supplier')->label('With supplier'),
                TextColumn::make('nearest_expiry')->label('Nearest expiry (estimated)')->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => $state === null ? null : Carbon::parse($state)->format('m/Y')),
                TextColumn::make('status')->label('Status')->placeholder('—')->badge()
                    ->formatStateUsing(fn (?string $state) => self::STATUSES[$state] ?? $state)
                    ->color(fn (?string $state) => match ($state) {
                        'negative', 'out' => 'danger',
                        'expiring', 'uncounted' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('movements')
                    ->label('Movements')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalHeading(fn (array $record) => $record['name'])
                    ->schema(fn (array $record) => [Html::make(self::movementsHtml(app(StockOverview::class)->movements((int) $record['product_id'], $this->user())))]),
            ])
            ->emptyStateHeading(fn () => filled($this->getTableSearch()) ? 'No medicine with this name' : 'No products activated yet');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(function () {
                $from = app(StockOverview::class)->expiryKnownFrom($this->user());

                return $from === null
                    ? 'Expiry is not known yet: batches are recorded from the first delivery received with batches.'
                    : 'Expiry is known from '.Carbon::parse($from)->format('j M Y').'. Nearest expiry and presumed gone are estimated from stock on hand.';
            }),
            EmbeddedTable::make(),
            Section::make('Priced below newest batch')
                ->description('The counters charge the lower price below until a shelf check marks the old stock or batch gone, or the product is counted.')
                ->schema([Html::make(fn () => self::pricedBelowHtml(app(StockOverview::class)->pricedBelowNewest($this->user())))]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        $options = app(ReceivingOptions::class);
        $product = fn () => Select::make('product_id')->label('Product')->required()->searchable()->live()
            ->getSearchResultsUsing(fn (string $search) => $options->searchProducts($search))
            ->getOptionLabelUsing(fn ($value) => $options->productName((int) $value));

        return [
            Action::make('markBatchGone')
                ->label('Batch gone')
                ->modalDescription('A shelf check found none of this batch. Its earlier deliveries stop counting; a new delivery of it counts again.')
                ->schema([
                    $product(),
                    Select::make('batch_id')->label('Batch')->required()
                        ->options(fn (Get $get) => self::batches(SupplierInvoiceResource::id($get('product_id')))),
                ])
                ->action(fn (array $data, Action $action) => $this->mark($action, fn (StockMarks $m, User $u) => $m->batchGone((int) $data['product_id'], (int) $data['batch_id'], $u))),
            Action::make('markOldStockGone')
                ->label('Old stock gone')
                ->modalDescription('A shelf check found none of the stock from before batches were recorded. The reference price stops counting for this product.')
                ->schema([$product()])
                ->action(fn (array $data, Action $action) => $this->mark($action, fn (StockMarks $m, User $u) => $m->oldStockGone((int) $data['product_id'], $u))),
            Action::make('batchSeen')
                ->label('Batch seen')
                ->modalDescription('A batch found on the shelf. It adds nothing to stock; its MRP counts until the quantity seen is sold.')
                ->schema([
                    $product(),
                    TextInput::make('number')->label('Batch')->required()->maxLength(50),
                    BatchFields::expiry('expiry')->required(),
                    BatchFields::mrp('mrp')->required(),
                    TextInput::make('units')->label('Units seen (tablets, ml…)')->required()->integer()->minValue(1),
                ])
                ->action(fn (array $data, Action $action) => $this->mark($action, fn (StockMarks $m, User $u) => $m->batchSeen(
                    (int) $data['product_id'],
                    (string) $data['number'],
                    (string) BatchFields::month((string) $data['expiry']),
                    (int) BatchFields::paisa((string) $data['mrp']),
                    (int) $data['units'],
                    $u,
                ))),
        ];
    }

    private function mark(Action $action, \Closure $call): void
    {
        try {
            $call(app(StockMarks::class), $this->user());
        } catch (ReceivingRefused $e) {
            Notification::make()->danger()->title($e->reason === 'batch_mrp_differs'
                ? 'That batch is recorded with another MRP. Correct it on the Received batches screen first.'
                : $e->getMessage())->send();
            $action->halt();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();
        }
        Notification::make()->success()->title('Shelf check recorded')->send();
    }

    /** @return array<int, string> */
    private static function batches(?int $productId): array
    {
        if ($productId === null) {
            return [];
        }

        return DB::table('batches')->where('product_id', $productId)->orderByDesc('expiry')
            ->get(['id', 'number', 'expiry'])
            ->mapWithKeys(fn ($b) => [(int) $b->id => $b->number.' (exp '.Carbon::parse($b->expiry)->format('m/Y').')'])->all();
    }

    /** @param list<object> $list */
    private static function pricedBelowHtml(array $list): string
    {
        if ($list === []) {
            return '<p>None: every product is priced at its newest batch.</p>';
        }
        $rows = array_map(fn (object $r) => '<tr><td>'.e($r->name).'</td><td>Rs '.e(BatchFields::rupees($r->price_paisa)).'</td><td>Rs '
            .e(BatchFields::rupees($r->newest_mrp_paisa)).'</td><td>'.e(self::REASONS[$r->reason] ?? $r->reason).'</td></tr>', $list);

        return '<table class="w-full text-sm"><thead><tr><th class="text-start">Medicine</th><th class="text-start">Counter price</th>'
            .'<th class="text-start">Newest batch MRP</th><th class="text-start">Why</th></tr></thead><tbody>'.implode('', $rows).'</tbody></table>';
    }

    /** @param list<object> $movements */
    private static function movementsHtml(array $movements): string
    {
        if ($movements === []) {
            return '<p>No movements yet.</p>';
        }
        $rows = array_map(fn (object $m) => '<tr><td>'.e(Carbon::parse($m->occurred_at)->timezone('Asia/Karachi')->format('Y-m-d H:i')).'</td><td>'
            .e(str_replace('_', ' ', $m->doc_type)).'</td><td>'.e(str_replace('_', ' ', $m->stock_state)).'</td><td>'
            .e((string) $m->quantity_base_units).'</td><td>'.e($m->batch_number ?? '—').'</td></tr>', $movements);

        return '<table class="w-full text-sm"><thead><tr><th class="text-start">When</th><th class="text-start">Document</th>'
            .'<th class="text-start">State</th><th class="text-start">Units</th><th class="text-start">Batch</th></tr></thead><tbody>'.implode('', $rows).'</tbody></table>';
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
