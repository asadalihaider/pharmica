<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportHtml;
use App\Modules\Reconciliation\Reconciliation;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * The latest reconciliation run (ACC-2; Q-037, Q-183), owner and manager only: each check with
 * its differences, expected from the source documents against what is stored. Nothing is
 * corrected here. The owner can run it now.
 */
class ReconciliationPage extends Page
{
    use ReportHtml;

    protected static ?string $slug = 'reconciliation';

    protected static ?string $navigationLabel = 'Reconciliation';

    protected static ?string $title = 'Reconciliation';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 5;

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(fn () => $this->report())]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runNow')
                ->label('Run now')
                ->visible(fn () => $this->user()->role === 'owner')
                ->requiresConfirmation()
                ->modalDescription('Checks stock, khata, distributors and shift closings against their documents. It reports differences and corrects nothing.')
                ->action(function () {
                    app(Reconciliation::class)->runNow($this->user());
                    Notification::make()->success()->title('Reconciliation finished')->send();
                }),
        ];
    }

    private function report(): string
    {
        $run = app(Reconciliation::class)->latest($this->user());
        if ($run === null) {
            return '<p>No run yet. Reconciliation runs every night at 2:30.</p>';
        }

        $html = '<p>'.e(($run['trigger'] === 'manual' ? 'Run by the owner' : 'Nightly run').', '.Carbon::parse($run['started_at'])->setTimezone('Asia/Karachi')->format('j M Y, g:i a')).': '
            .e($run['difference_count'] === 0 ? 'everything reconciles.' : "{$run['difference_count']} difference(s).").'</p>';
        foreach (Reconciliation::CHECKS as $check) {
            $rows = array_values(array_filter($run['differences'], fn ($d) => $d->check_name === $check));
            $html .= self::heading(Reconciliation::LABELS[$check]);
            $html .= self::table(['What', 'From the documents', 'Stored'], array_map(fn ($d) => [$d->subject, $d->expected, $d->found], $rows), 'No differences.');
        }

        return $html;
    }
}
