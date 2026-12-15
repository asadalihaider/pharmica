<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Audit\AuditViewer;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * The audit log (AUD-1; Q-184, Q-185), owner only: the latest events, newest first, with who did
 * them (and the Netrex staff member, under support access), and each closed day's chain hash.
 * Check chain recomputes every window from the rows as they are now.
 */
class AuditLog extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'audit-log';

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $title = 'Audit log';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role === 'owner' && ! $user->isDisabled();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Group::make()->schema(fn () => $this->sections())]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkChain')
                ->label('Check chain')
                ->action(function () {
                    $broken = app(AuditViewer::class)->check($this->user());
                    if ($broken === null) {
                        Notification::make()->success()->title('Audit chain intact')
                            ->body('Every closed day still matches its fingerprint.')->send();
                    } else {
                        Notification::make()->danger()->title('Audit chain broken')
                            ->body('The log no longer matches its fingerprint from '.self::day($broken).'. Tell Netrex at once.')->persistent()->send();
                    }
                }),
        ];
    }

    /** @return list<mixed> */
    private function sections(): array
    {
        $viewer = app(AuditViewer::class);
        $time = fn (string $at) => Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i:s a');

        $events = array_map(fn (object $e) => [
            'at' => $time($e->occurred_at),
            'who' => trim(($e->who ?? ($e->device === null ? '' : "Counter {$e->device}")).($e->staff === null ? '' : " (Netrex: {$e->staff})")) ?: '—',
            'action' => $e->action,
            'outcome' => $e->outcome === 'done' ? 'Done' : 'Refused',
            'subject' => $e->subject_type === null ? null : "{$e->subject_type} {$e->subject_id}",
            'change' => trim(($e->before === null ? '' : "{$e->before} → ").($e->after ?? '')) ?: null,
            'reason' => $e->reason,
        ], $viewer->events($this->user()));

        $windows = array_map(fn (object $w) => [
            'date' => self::day($w->window_date),
            'hash' => $w->hash,
            'events' => (string) $w->audit_count,
            'documents' => (string) $w->inbox_count,
        ], $viewer->windows($this->user()));

        return [
            Section::make('Events')
                ->description('The latest 300, newest first. Nothing here can be changed or deleted.')
                ->schema([self::rows('events', [
                    'at' => 'When', 'who' => 'Who', 'action' => 'What', 'outcome' => 'Outcome',
                    'subject' => 'On', 'change' => 'Change', 'reason' => 'Reason',
                ], $events, 'No events yet.')]),
            Section::make('Daily fingerprints')
                ->description('Each closed day\'s fingerprint of the log and the counters\' documents, chained to the day before. The owners\' digest email carries the same values.')
                ->schema([self::rows('windows', [
                    'date' => 'Day', 'hash' => 'Fingerprint (SHA-256)', 'events' => 'Audit events', 'documents' => 'Counter documents',
                ], $windows, 'No day closed yet. Days close every night at 2:15.')]),
        ];
    }
}
