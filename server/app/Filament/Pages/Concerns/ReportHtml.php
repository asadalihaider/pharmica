<?php

namespace App\Filament\Pages\Concerns;

use App\Modules\Stock\ReceivingAccess;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/** What the report pages share: owner and manager access, amounts as "Rs 1,234.50", dates and plain tables. */
trait ReportHtml
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && ReceivingAccess::allows($user);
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

    /** A valid Y-m-d date, or the fallback. */
    protected static function date(?string $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value : $fallback;
    }

    protected static function heading(string $text): string
    {
        return '<h3 class="mt-6 mb-2 text-base font-semibold">'.e($text).'</h3>';
    }

    /**
     * @param  list<string>  $head
     * @param  list<list<string|HtmlString>>  $rows  an HtmlString cell is markup already escaped
     */
    protected static function table(array $head, array $rows, string $empty = 'None.'): string
    {
        if ($rows === []) {
            return '<p class="text-sm text-gray-500">'.e($empty).'</p>';
        }
        $th = implode('', array_map(fn ($h) => '<th class="py-1 pe-4 text-start">'.e($h).'</th>', $head));
        $tr = implode('', array_map(fn ($r) => '<tr class="border-t border-gray-200 dark:border-white/10">'.implode('', array_map(fn ($c) => '<td class="py-1 pe-4">'.($c instanceof HtmlString ? $c->toHtml() : e($c)).'</td>', $r)).'</tr>', $rows));

        return '<table class="w-full text-sm"><thead><tr>'.$th.'</tr></thead><tbody>'.$tr.'</tbody></table>';
    }
}
