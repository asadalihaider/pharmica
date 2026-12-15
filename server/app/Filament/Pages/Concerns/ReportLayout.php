<?php

namespace App\Filament\Pages\Concerns;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\Carbon;

/**
 * What the report pages share: access with the reports permission (by default owners and managers), amounts as "Rs 1,234.50", dates, and
 * Filament's own components for figures and tables.
 */
trait ReportLayout
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && ReceivingAccess::allows($user, Permissions::REPORTS);
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    protected static function money(?int $paisa): string
    {
        if ($paisa === null) {
            return '—';
        }
        $abs = abs($paisa);

        return ($paisa < 0 ? '-' : '').'Rs '.number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    protected static function day(?string $date): string
    {
        return $date === null ? '—' : Carbon::parse($date)->format('j M Y');
    }

    /** Today's business date (Asia/Karachi). */
    protected static function today(): string
    {
        return Carbon::now('Asia/Karachi')->format('Y-m-d');
    }

    /** A valid Y-m-d date (a date picker may add a time), or the fallback. */
    protected static function date(?string $value, string $fallback): string
    {
        $value = is_string($value) ? substr($value, 0, 10) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value : $fallback;
    }

    /**
     * Labelled figures in a grid.
     *
     * @param  array<string, string>  $figures  label => value
     */
    protected static function figures(string $name, array $figures, int $columns = 4, ?string $heading = null): Grid|Fieldset
    {
        $entries = [];
        $i = 0;
        foreach ($figures as $label => $value) {
            $entries[] = TextEntry::make("{$name}_".$i++)->label($label)->state($value)->size(TextSize::Large)->weight(FontWeight::SemiBold);
        }

        $grid = Grid::make(['default' => 2, 'md' => $columns])->schema($entries);

        return $heading === null ? $grid : Fieldset::make($heading)->columns(1)->schema([$grid]);
    }

    /**
     * A table of rows already formatted as text. Put it full width: a narrow table shows as cards.
     *
     * @param  array<string, string>  $columns  row key => heading
     * @param  list<array<string, string|null>>  $rows
     */
    protected static function rows(string $name, array $columns, array $rows, string $empty = 'None.'): RepeatableEntry
    {
        return RepeatableEntry::make($name)
            ->hiddenLabel()
            ->state($rows)
            ->placeholder($empty)
            ->table(array_map(fn (string $heading) => TableColumn::make($heading), array_values($columns)))
            ->schema(array_map(fn (string $key) => TextEntry::make($key)->placeholder('—'), array_keys($columns)));
    }
}
