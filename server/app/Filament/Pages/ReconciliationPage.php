<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Stock\ReceivingAccess;
use App\Modules\Users\Permissions;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * The latest reconciliation run (ACC-2; Q-037, Q-183), owner and manager only: each check with
 * its differences, expected from the source documents against what is stored. Nothing is
 * corrected here. The owner can run it now.
 */
class ReconciliationPage extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'reconciliation';

    protected static ?string $navigationLabel = 'Reconciliation';

    protected static ?string $title = 'Reconciliation';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 5;

    public function content(Schema $schema): Schema
    {
        return $schema->components([Group::make()->schema(fn () => $this->report())]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runNow')
                ->label('Run now')
                ->visible(fn () => ReceivingAccess::allows($this->user(), Permissions::RUN_RECONCILIATION))
                ->requiresConfirmation()
                ->modalDescription('Checks stock, khata, distributors and shift closings against their documents. It reports differences and corrects nothing.')
                ->action(function () {
                    app(Reconciliation::class)->runNow($this->user());
                    Notification::make()->success()->title('Reconciliation finished')->send();
                }),
        ];
    }

    /** @return list<mixed> */
    private function report(): array
    {
        $run = app(Reconciliation::class)->latest($this->user());
        if ($run === null) {
            return [Section::make('No run yet')->description('Reconciliation runs every night at 2:30.')];
        }

        $sections = [
            Section::make(($run['trigger'] === 'manual' ? 'Run by the owner, ' : 'Nightly run, ').Carbon::parse($run['started_at'])->setTimezone('Asia/Karachi')->format('j M Y, g:i a'))
                ->description('Each check compares what is stored with what its documents add up to. Nothing is corrected here.')
                ->schema([
                    TextEntry::make('result')->hiddenLabel()->badge()
                        ->state($run['difference_count'] === 0 ? 'Everything reconciles' : "{$run['difference_count']} difference(s)")
                        ->color($run['difference_count'] === 0 ? 'success' : 'danger'),
                ]),
        ];
        foreach (Reconciliation::CHECKS as $check) {
            $rows = array_values(array_filter($run['differences'], fn ($d) => $d->check_name === $check));
            $sections[] = Section::make(Reconciliation::LABELS[$check])
                ->icon($rows === [] ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedExclamationTriangle)
                ->iconColor($rows === [] ? 'success' : 'danger')
                ->collapsed($rows === [])
                ->collapsible()
                ->schema([self::rows("check_{$check}", ['name' => 'Name', 'subject' => 'What', 'expected' => 'From the documents', 'found' => 'Stored'], array_map(fn ($d) => [
                    'name' => $d->name, 'subject' => $d->subject, 'expected' => $d->expected, 'found' => $d->found,
                ], $rows), 'No differences.')]);
        }

        return $sections;
    }
}
