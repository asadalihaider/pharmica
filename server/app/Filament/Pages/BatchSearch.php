<?php

namespace App\Filament\Pages;

use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Modules\Stock\ReceivingAccess;
use App\Modules\Stock\StockOverview;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Batch search (STK-2; Q-173, Q-175), owner and manager only: who supplied a batch, when and how
 * much, and what went back to distributors. Batch records begin on the date shown; with no such
 * batch, the products whose name matches are shown with their purchases by supplier and date.
 */
class BatchSearch extends Page
{
    protected static ?string $slug = 'batch-search';

    protected static ?string $navigationLabel = 'Batch search';

    protected static ?string $title = 'Batch search';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    #[Url]
    public ?string $query = '';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && ReceivingAccess::allows($user);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('query')->label('Batch number, or a medicine\'s name')->live(debounce: 500),
            Html::make(fn () => $this->results()),
        ]);
    }

    private function results(): string
    {
        $query = trim((string) $this->query);
        if ($query === '') {
            return '';
        }
        /** @var User $user */
        $user = Filament::auth()->user();
        $found = app(StockOverview::class)->batchSearch($query, $user);
        $date = fn (?string $d) => $d === null ? '—' : Carbon::parse($d)->format('j M Y');

        $html = '<p>'.e($found->records_begin === null
            ? 'Batch records begin with the first delivery received with batches.'
            : 'Batch records begin on '.$date($found->records_begin).'. Earlier purchases are found by the medicine\'s name.').'</p>';

        if ($found->lots !== []) {
            $html .= self::table(['Medicine', 'Batch', 'Expiry', 'MRP', 'Supplier', 'Received', 'Units'], array_map(fn ($l) => [
                $l->product_name, $l->number, Carbon::parse($l->expiry)->format('m/Y'), 'Rs '.BatchFields::rupees((int) $l->mrp_paisa),
                $l->supplier_name, $date($l->received_on), (string) $l->units,
            ], $found->lots));
            $html .= '<h3 class="mt-4 font-semibold">Returned to distributors</h3>';
            $html .= $found->returns === [] ? '<p>None.</p>' : self::table(['Supplier', 'Returned', 'Units', 'Reason'], array_map(fn ($r) => [
                $r->supplier_name, $date($r->returned_on), (string) $r->units, ucfirst($r->reason),
            ], $found->returns));
        } elseif ($found->purchases !== []) {
            $html .= '<p>No batch '.e($query).'. Purchases of matching medicines:</p>';
            $html .= self::table(['Medicine', 'Supplier', 'Date', 'Units'], array_map(fn ($p) => [
                $p->product_name, $p->supplier_name, $date($p->date), (string) $p->units,
            ], $found->purchases));
        } else {
            $html .= '<p>Nothing found.</p>';
        }

        return $html;
    }

    /**
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     */
    private static function table(array $head, array $rows): string
    {
        $th = implode('', array_map(fn ($h) => '<th class="text-start">'.e($h).'</th>', $head));
        $tr = implode('', array_map(fn ($r) => '<tr>'.implode('', array_map(fn ($c) => '<td>'.e($c).'</td>', $r)).'</tr>', $rows));

        return '<table class="w-full text-sm"><thead><tr>'.$th.'</tr></thead><tbody>'.$tr.'</tbody></table>';
    }
}
