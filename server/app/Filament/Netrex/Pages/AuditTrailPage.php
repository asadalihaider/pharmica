<?php

namespace App\Filament\Netrex\Pages;

use App\Filament\Netrex\Pages\Concerns\CallsDesk;
use App\Modules\Support\Models\Staff;
use App\Modules\Support\NetrexDesk;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;

/**
 * A store's audit trail (AUD-1, PRM-4, Q-188), only while its owner has support access open. The
 * trail is read when "Show" is pressed, never by opening the page, and each reading is itself
 * recorded in the store's trail.
 */
class AuditTrailPage extends Page
{
    use CallsDesk;

    protected static ?string $slug = 'audit-trail';

    protected static ?string $navigationLabel = 'Audit trail';

    protected static ?string $title = 'Audit trail';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 30;

    private const LIMIT = 200;

    private const COLUMNS = ['at' => 'When', 'who' => 'Who', 'action' => 'Action', 'on' => 'On', 'before' => 'Before', 'after' => 'After'];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var list<array<string, ?string>>|null null until shown */
    #[Locked]
    public ?array $events = null;

    #[Locked]
    public ?string $shownStore = null;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Select::make('store')->label('Store')->required()->searchable()
                ->options(fn () => collect($this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->stores($by)))
                    ->mapWithKeys(fn (array $s) => [$s['slug'] => $s['name'].($s['support_until'] === null ? ' (support access closed)' : '')])->all()),
            TextInput::make('action')->label('Only actions starting with')->placeholder('sign_in'),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('show')
                ->footer([Actions::make([Action::make('show')->label('Show')->submit('show')])]),
            Section::make(fn () => 'Latest '.self::LIMIT.' events, newest first')
                ->description(fn () => $this->shownStore === null ? null : "Store: {$this->shownStore}. Times are in Karachi.")
                ->visible(fn () => $this->events !== null)
                ->schema([
                    RepeatableEntry::make('events_list')->hiddenLabel()
                        ->state(fn () => $this->events ?? [])
                        ->placeholder('No events.')
                        ->table(array_map(fn (string $heading) => TableColumn::make($heading), array_values(self::COLUMNS)))
                        ->schema(array_map(fn (string $key) => TextEntry::make($key)->placeholder('—'), array_keys(self::COLUMNS))),
                ]),
        ]);
    }

    public function show(): void
    {
        $data = $this->form->getState();
        $this->events = null;
        $this->shownStore = null;

        try {
            $trail = $this->desk(fn (NetrexDesk $desk, Staff $by) => $desk->trail($by, (string) $data['store'], $data['action'] ?? null, self::LIMIT));
        } catch (Halt) {
            return; // the refusal is shown, and what an earlier grant showed is gone
        }

        $this->shownStore = (string) $data['store'];
        $this->events = array_map(fn (object $e) => [
            'at' => self::time($e->occurred_at),
            'who' => implode(', ', array_filter([$e->who, $e->device === null ? null : "counter {$e->device}", $e->staff === null ? null : "{$e->staff} (Netrex)"])),
            'action' => $e->action.($e->outcome === 'done' ? '' : " {$e->outcome}").($e->reason === null ? '' : ": {$e->reason}"),
            'on' => $e->subject_type === null ? null : "{$e->subject_type} {$e->subject_id}",
            'before' => $e->before,
            'after' => $e->after,
        ], $trail);
    }
}
