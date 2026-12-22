<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Prescriptions\Exceptions\PhotoRefused;
use App\Modules\Prescriptions\PrescriptionAccess;
use App\Modules\Prescriptions\Prescriptions;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * Prescriptions (RX-4, SAF-5, PRM-5; Q-236, Q-240), for the QP, managers and the owner: the list
 * without patient details, a record opened on its own, a search by patient name, and photos.
 * Everything goes through App\Modules\Prescriptions\Prescriptions, which logs each access. The
 * patient's name is never put in the address.
 */
class PrescriptionsPage extends Page implements HasTable
{
    use InteractsWithTable, ReportLayout {
        ReportLayout::canAccess as private canSeeReports;
    }

    private const LEVELS = ['prescription_reference' => 'Prescription', 'full_record' => 'Controlled'];

    protected static ?string $slug = 'prescriptions';

    protected static ?string $navigationLabel = 'Prescriptions';

    protected static ?string $title = 'Prescriptions';

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    /** The patient name searched for. Set only by the search, which is logged. */
    #[Locked]
    public ?string $patient = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && PrescriptionAccess::allows($user);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('Opening a record, a photo or a patient search is logged. Keep the original prescriptions in your register.'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (int $page, int|string $recordsPerPage): LengthAwarePaginator {
                $found = app(Prescriptions::class)->page($this->user(), $page, (int) $recordsPerPage, $this->patient);

                return $found->setCollection($found->getCollection()->mapWithKeys(fn (object $r) => [$r->id => (array) $r]));
            })
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('occurred_at')->label('Date')->formatStateUsing(fn (string $state) => self::time($state)),
                TextColumn::make('receipt_number')->label('Bill')
                    ->description(fn (array $record) => $record['voided'] ? 'Voided' : null),
                TextColumn::make('medicines')->label('Medicine')->wrap(),
                TextColumn::make('prescriber_name')->label('Prescriber')->placeholder('—')->wrap(),
                TextColumn::make('level')->label('Record')->badge()
                    ->formatStateUsing(fn (string $state) => self::LEVELS[$state])
                    ->color(fn (string $state) => $state === 'full_record' ? 'danger' : 'gray'),
                TextColumn::make('photos')->label('Photos'),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Open')
                    ->modalHeading(fn (array $record) => "Bill {$record['receipt_number']}")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->mountUsing(fn (array $record) => app(Prescriptions::class)->logOpen((int) $record['id'], $this->user()))
                    ->schema(fn (array $record) => $this->recordSchema((int) $record['id'])),
                Action::make('addPhoto')
                    ->label('Add photo')
                    ->color('gray')
                    ->modalDescription('A photo of the prescription for this record. It does not replace the original.')
                    ->schema([
                        FileUpload::make('photo')->label('Photo')->required()->storeFiles(false)
                            ->acceptedFileTypes(['image/jpeg', 'image/png'])
                            ->maxSize(intdiv(Prescriptions::MAX_PHOTO_BYTES, 1024))
                            ->helperText('JPEG or PNG, up to 8 MB. On a phone you can use the camera.'),
                    ])
                    ->action(fn (array $data, array $record) => $this->savePhoto((int) $record['id'], $data['photo'] ?? null)),
            ])
            ->emptyStateHeading(fn () => $this->patient === null ? 'No prescriptions recorded yet' : 'No record of a patient with this name');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('findPatient')
                ->label('Find by patient')
                ->modalSubmitActionLabel('Find')
                ->schema([TextInput::make('patient')->label('Patient name')->required()->maxLength(200)])
                ->action(function (array $data): void {
                    app(Prescriptions::class)->logPatientSearch($this->user());
                    $this->patient = (string) $data['patient'];
                    $this->resetPage();
                }),
            Action::make('clearPatient')
                ->label('Show all')
                ->color('gray')
                ->visible(fn () => $this->patient !== null)
                ->action(function (): void {
                    $this->patient = null;
                    $this->resetPage();
                }),
        ];
    }

    private function savePhoto(int $id, mixed $file): void
    {
        $refuse = fn (string $message) => ValidationException::withMessages(['mountedActions.0.data.photo' => $message]);
        if (! $file instanceof TemporaryUploadedFile) {
            throw $refuse('Choose a photo.');
        }

        try {
            app(Prescriptions::class)->addPhoto($id, (string) $file->get(), $this->user());
        } catch (PhotoRefused $e) {
            throw $refuse($e->getMessage());
        } finally {
            // No second copy stays in the upload folder (SAF-5).
            $file->delete();
        }
        Notification::make()->success()->title('Photo added')->send();
    }

    /** @return list<mixed> */
    private function recordSchema(int $id): array
    {
        $r = app(Prescriptions::class)->record($id, $this->user());
        $entry = fn (string $name, string $label, ?string $state) => TextEntry::make($name)->label($label)->state($state)->placeholder('—');
        $controlled = $r->level === 'full_record';

        return [
            $entry('date', 'Date', self::time($r->occurred_at).($r->voided ? ' (Voided)' : '')),
            $entry('prescriber', 'Prescriber', $r->prescriber_name),
            ...($controlled ? [
                $entry('registration', 'Registration number', $r->registration_number),
                $entry('patient', 'Patient', $r->patient_name),
                $entry('address', 'Address', $r->patient_address),
                $entry('original', 'Original prescription', $r->original_reference),
            ] : [$entry('number', 'Prescription number or date', $r->prescription_number)]),
            self::rows('lines', ['medicine' => 'Medicine', 'units' => 'Units', 'batch' => 'Batch', ...($controlled ? ['directions' => 'Directions', 'dispensed_by' => 'Dispensed by'] : [])],
                array_map(fn (object $l) => [
                    'medicine' => $l->medicine,
                    'units' => (string) $l->quantity_base_units,
                    'batch' => $l->batch,
                    'directions' => $l->directions,
                    'dispensed_by' => $l->dispensed_by ?? ($l->dispensed_by_user_id === null ? null : "Unknown user {$l->dispensed_by_user_id}"),
                ], $r->lines)),
            ...array_map(fn (object $p, int $i) => TextEntry::make("photo_{$p->id}")->hiddenLabel()
                ->state('Photo '.($i + 1).', added '.self::time($p->added_at)." by {$p->added_by}")
                ->url(url("/admin/prescriptions/photos/{$p->id}"), shouldOpenInNewTab: true)->color('primary'),
                $r->photos, array_keys($r->photos)),
        ];
    }

    private static function time(string $at): string
    {
        return Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a');
    }
}
