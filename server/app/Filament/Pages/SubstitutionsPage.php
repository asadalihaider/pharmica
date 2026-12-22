<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Catalog\Substitutions;
use App\Modules\Prescriptions\PrescriptionAccess;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Brands sold in place of the one asked for, newest first (SAF-3, PRM-3; Q-252), for the QP,
 * managers and the owner. Read-only.
 */
class SubstitutionsPage extends Page
{
    use ReportLayout {
        ReportLayout::canAccess as private canSeeReports;
    }

    protected static ?string $slug = 'substitutions';

    protected static ?string $navigationLabel = 'Substitutions';

    protected static ?string $title = 'Substitutions';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && PrescriptionAccess::allows($user);
    }

    public function content(Schema $schema): Schema
    {
        $found = app(Substitutions::class)->latest($this->user());

        return $schema->components([
            Section::make('Brands sold in place of the one asked for')
                ->description('Same ingredients, strength and form, confirmed at the counter by a qualified person. The latest '.Substitutions::LIMIT.' are shown.')
                ->schema([
                    self::rows('substitutions', [
                        'date' => 'Date', 'receipt' => 'Receipt', 'requested' => 'Asked for', 'sold' => 'Sold',
                        'confirmed' => 'Confirmed by', 'dispensed' => 'Dispensed by',
                    ], array_map(fn (object $x) => [
                        'date' => Carbon::parse($x->occurred_at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a'),
                        'receipt' => $x->receipt_number.($x->voided ? ' (voided)' : ''),
                        'requested' => $x->requested ?? 'Unknown product',
                        'sold' => $x->sold,
                        'confirmed' => ($x->confirmed_by ?? 'Unknown user').($x->not_confirmed ? ' (Not a qualified person)' : ''),
                        'dispensed' => $x->dispensed_by ?? 'Unknown user',
                    ], $found), 'No substitutes sold yet.'),
                ]),
        ]);
    }
}
