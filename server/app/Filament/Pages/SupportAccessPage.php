<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Support\SupportAccess;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Netrex support access (PRM-4, Q-187), owner only: give access for 1 hour to 7 days, read-only
 * unless changes are allowed; end it early; and see every sign-in, page and change Netrex staff
 * made, with their names.
 */
class SupportAccessPage extends Page
{
    use ReportLayout;

    protected static ?string $slug = 'support-access';

    protected static ?string $navigationLabel = 'Support access';

    protected static ?string $title = 'Netrex support access';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    protected static ?int $navigationSort = 85;

    private const LENGTHS = [1 => '1 hour', 4 => '4 hours', 24 => '1 day', 72 => '3 days', 168 => '7 days'];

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
            Action::make('grant')
                ->label('Give access')
                ->schema([
                    Select::make('hours')->label('For')->options(self::LENGTHS)->default(4)->required()->selectablePlaceholder(false),
                    Toggle::make('allow_changes')->label('Allow changes')
                        ->helperText('Off: Netrex can look but cannot change anything.'),
                    TextInput::make('reason')->label('Reason')->maxLength(200),
                ])
                ->action(function (array $data) {
                    app(SupportAccess::class)->grant((int) $data['hours'], (bool) ($data['allow_changes'] ?? false), $data['reason'] ?? null, $this->user());
                    Notification::make()->success()->title('Support access given')->send();
                }),
            Action::make('end')
                ->label('End access now')
                ->color('danger')
                ->visible(fn () => $this->activeGrants() !== [])
                ->schema([
                    Select::make('grant_id')->label('Access')->options(fn () => $this->activeGrants())->required(),
                ])
                ->action(function (array $data) {
                    app(SupportAccess::class)->end((int) $data['grant_id'], $this->user());
                    Notification::make()->success()->title('Support access ended')->send();
                }),
        ];
    }

    /** @return array<int, string> */
    private function activeGrants(): array
    {
        $active = [];
        foreach (app(SupportAccess::class)->history($this->user())['grants'] as $grant) {
            if ($grant->active) {
                $active[(int) $grant->id] = 'Until '.self::time($grant->ends_at).($grant->reason === null ? '' : " ({$grant->reason})");
            }
        }

        return $active;
    }

    private static function time(string $at): string
    {
        return Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a');
    }

    /** @return list<mixed> */
    private function sections(): array
    {
        $history = app(SupportAccess::class)->history($this->user());

        $grants = array_map(fn (object $g) => [
            'given' => self::time($g->granted_at).' by '.$g->granted_by,
            'until' => self::time($g->ended_at ?? $g->ends_at).($g->ended_at === null ? '' : ' (ended early)'),
            'changes' => $g->allow_changes ? 'Allowed' : 'Read-only',
            'reason' => $g->reason,
            'state' => $g->active ? 'Active' : 'Ended',
        ], $history['grants']);

        $activity = array_map(function (object $e) {
            $after = $e->after === null ? [] : (array) json_decode($e->after, true);

            return [
                'at' => self::time($e->occurred_at),
                'staff' => $e->staff_name ?? '—',
                'action' => $e->action.($e->outcome === 'refused' ? ' (refused)' : ''),
                'detail' => $after['path'] ?? ($e->subject_type === null ? null : "{$e->subject_type} {$e->subject_id}"),
            ];
        }, $history['activity']);

        return [
            Section::make('Access given')
                ->description('Netrex staff can sign in only while access is active, and only with their own account.')
                ->schema([self::rows('grants', ['given' => 'Given', 'until' => 'Until', 'changes' => 'Changes', 'reason' => 'Reason', 'state' => 'State'], $grants, 'Netrex has never had access.')]),
            Section::make('What Netrex staff did')
                ->description('Every sign-in, page opened and change, newest first.')
                ->schema([self::rows('activity', ['at' => 'When', 'staff' => 'Staff', 'action' => 'What', 'detail' => 'Where'], $activity, 'Nothing yet.')]),
        ];
    }
}
