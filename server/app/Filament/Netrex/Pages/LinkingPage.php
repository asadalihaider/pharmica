<?php

namespace App\Filament\Netrex\Pages;

use App\Filament\Netrex\Pages\Concerns\CallsDesk;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * The catalog linking queue (CAT-3; Q-211, Q-213, Q-215, Q-216), for every staff member (Q-256):
 * link a product to its medicine concept, name the catalog product a provisional item is, add a
 * concept, and list a store's products still unlinked.
 */
class LinkingPage extends Page implements HasTable
{
    use CallsDesk, InteractsWithTable;

    protected static ?string $slug = 'linking';

    protected static ?string $navigationLabel = 'Linking queue';

    protected static ?string $title = 'Linking queue';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static ?int $navigationSort = 20;

    private const SOURCES = ['import' => 'Catalog import', 'purchase_entry' => 'New at a store', 'sale' => 'Sold, not in the catalog'];

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => collect($this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->queue($by)))
                ->mapWithKeys(fn (object $r) => [(string) $r->id => (array) $r])->all())
            ->columns([
                TextColumn::make('item')->label('Item')->wrap(),
                TextColumn::make('source')->label('From')->formatStateUsing(fn (string $state) => self::SOURCES[$state] ?? $state),
                TextColumn::make('store')->label('Store')->placeholder('—'),
                TextColumn::make('requested_at')->label('Requested'),
                TextColumn::make('due_at')->label('Due'),
            ])
            ->recordActions([
                Action::make('link')->label('Link to a concept')->link()
                    ->visible(fn (array $record) => $record['kind'] === 'product')
                    ->modalDescription(fn (array $record) => $record['item'])
                    ->schema([$this->conceptField()])
                    ->action(fn (array $record, array $data) => $this->desk(
                        fn (NetrexDesk $desk, Staff $by) => $desk->link($by, (int) $record['product_id'], (int) $data['concept_id']),
                        'Product linked',
                    )),
                Action::make('linkProvisional')->label('Choose the product')->link()
                    ->visible(fn (array $record) => $record['kind'] === 'provisional')
                    ->modalDescription(fn (array $record) => "{$record['item']}: records which catalog product it is. Bills already made do not change.")
                    ->schema([$this->productField()])
                    ->action(fn (array $record, array $data) => $this->desk(
                        fn (NetrexDesk $desk, Staff $by) => $desk->linkProvisional($by, (int) $record['id'], (int) $data['product_id']),
                        'Item linked',
                    )),
            ], position: RecordActionsPosition::BeforeColumns)
            ->emptyStateHeading('Nothing waiting to be linked');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createConcept')->label('New concept')
                ->modalDescription('Type it from the pack label. The pharmacist classifies it later.')
                ->schema([
                    TextInput::make('ingredients')->label('Salt')->required()->placeholder('amoxicillin, clavulanic acid'),
                    TextInput::make('strength')->label('Strength')->required()->placeholder('500mg/125mg'),
                    TextInput::make('form')->label('Form')->required()->placeholder('tablet'),
                ])
                ->action(fn (array $data) => $this->desk(
                    fn (NetrexDesk $desk, Staff $by) => $desk->createConcept($by, $data['ingredients'], $data['strength'], $data['form']),
                    'Concept added',
                )),
            Action::make('linkProduct')->label('Link any product')->color('gray')
                ->modalDescription('For a product that is not in the queue, or one linked to the wrong concept.')
                ->schema([$this->productField(), $this->conceptField()])
                ->action(fn (array $data) => $this->desk(
                    fn (NetrexDesk $desk, Staff $by) => $desk->link($by, (int) $data['product_id'], (int) $data['concept_id']),
                    'Product linked',
                )),
            Action::make('unlinked')->label("A store's unlinked products")->color('gray')
                ->modalDescription('Every active product must be linked before the store\'s first sale.')
                ->schema([
                    Select::make('store')->label('Store')->required()->searchable()
                        ->options(fn () => array_column($this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->stores($by)), 'name', 'slug')),
                ])
                ->action(function (array $data): void {
                    $rows = $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->unlinked($by, (string) $data['store']));
                    $count = count($rows);
                    $lines = array_map(fn (object $r) => e("{$r->brand_name} ({$r->manufacturer}) [{$r->product_id}]"), array_slice($rows, 0, 100));
                    if ($count > 100) {
                        $lines[] = 'and '.($count - 100).' more';
                    }

                    Notification::make()->persistent()
                        ->{$count === 0 ? 'success' : 'warning'}()
                        ->title($count === 0 ? 'Every active product is linked' : "{$count} active product".($count === 1 ? '' : 's').' not linked')
                        ->body(new HtmlString(implode('<br>', $lines)))
                        ->send();
                }),
        ];
    }

    private function conceptField(): Select
    {
        return Select::make('concept_id')->label('Concept')->required()->searchable()
            ->options(fn () => $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->searchConcepts($by, '')))
            ->getSearchResultsUsing(fn (string $search) => $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->searchConcepts($by, $search)));
    }

    private function productField(): Select
    {
        return Select::make('product_id')->label('Product')->required()->searchable()
            ->options(fn () => $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->searchProducts($by, '')))
            ->getSearchResultsUsing(fn (string $search) => $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->searchProducts($by, $search)));
    }
}
