<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\SaysBusy;
use App\Filament\Pages\Concerns\ReportLayout;
use App\Modules\Stock\Data\RecallData;
use App\Modules\Stock\Exceptions\RecallRefused;
use App\Modules\Stock\Recalls;
use App\Modules\Stock\ReceivingAccess;
use App\Modules\Stock\ReceivingOptions;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Recalls (RX-5, SAF-1; Q-222 to Q-227), for users whose role has `recalls`: record a notice, work
 * through the numbers to pull, see the bills that sold them, and withdraw a recall. Every change
 * goes through App\Modules\Stock\Recalls; this page only maps input.
 */
class RecallsPage extends Page
{
    use ReportLayout, SaysBusy {
        ReportLayout::canAccess as private canSeeReports;
    }

    private const ISSUERS = ['drap' => 'DRAP', 'manufacturer' => 'Manufacturer', 'distributor' => 'Distributor', 'other' => 'Other'];

    protected static ?string $slug = 'recalls';

    protected static ?string $navigationLabel = 'Recalls';

    protected static ?string $title = 'Recalls';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && ReceivingAccess::allows($user, Permissions::RECALLS);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Group::make()->schema(fn () => $this->sections())]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->recordAction()];
    }

    public function recordAction(): Action
    {
        return Action::make('record')
            ->label('Record a recall')
            ->modalDescription('Counters stop selling these batch numbers from their next sync. Packs sold without a scan must still be checked by hand.')
            ->schema([
                Select::make('product_id')->label('Medicine')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => app(ReceivingOptions::class)->searchProducts($search))
                    ->getOptionLabelUsing(fn ($value) => app(ReceivingOptions::class)->productName((int) $value)),
                Textarea::make('numbers')->label('Batch numbers')->required()->rows(4)
                    ->helperText('One per line, as in the notice. A number the store never received can be entered too.'),
                Select::make('issued_by')->label('Issued by')->options(self::ISSUERS)->required(),
                DatePicker::make('issued_on')->label('Date of the notice')->required()->maxDate(fn () => self::today()),
                TextInput::make('reference')->label('Notice number')->maxLength(100),
                TextInput::make('reason')->label('Reason')->required()->maxLength(500),
            ])
            ->action(function (array $data): void {
                $numbers = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $data['numbers']) ?: []), fn (string $n) => $n !== ''));
                if ($numbers === []) {
                    throw self::fieldError('numbers', 'Enter at least one batch number.');
                }
                try {
                    app(Recalls::class)->record(new RecallData(
                        (int) $data['product_id'], $numbers, (string) $data['issued_by'], substr((string) $data['issued_on'], 0, 10), (string) $data['reason'], $data['reference'] ?? null,
                    ), $this->user());
                } catch (RecallRefused $e) {
                    throw self::fieldError('numbers', 'Already under a recall of this medicine: '.implode(', ', $e->details).'.');
                }
                Notification::make()->success()->title('Recall recorded')->body('Now check the shelf for each batch number.')->send();
            });
    }

    public function pullAction(): Action
    {
        return Action::make('pull')
            ->label('Enter units found')
            ->modalHeading(fn (array $arguments) => $this->hintText($arguments))
            ->modalDescription('Check every pack on the shelf and in the store room. The units found move to quarantine. Enter 0 if there are none.')
            ->schema(fn (array $arguments) => [
                TextInput::make('units')->label('Units found')->required()->integer()->minValue(0)
                    ->helperText('Single units, not packs: a full pack is '.app(Recalls::class)->pullHint((int) $arguments['batch'], $this->user())->pack_units.' units.'),
            ])
            ->action(function (array $data, array $arguments): void {
                try {
                    app(Recalls::class)->pull((int) $arguments['batch'], (int) $data['units'], $this->user());
                } catch (RecallRefused $e) {
                    throw self::fieldError('units', $e->reason === 'over_on_hand'
                        ? 'That is more than the stock on record. Count this medicine first, then enter the units.'
                        : 'This recall has been withdrawn.');
                }
                Notification::make()->success()->title((int) $data['units'] === 0 ? 'Marked as none found' : 'Moved to quarantine')->send();
            });
    }

    public function billsAction(): Action
    {
        return Action::make('bills')
            ->label('Bills')
            ->color('gray')
            ->modalHeading(fn (array $arguments) => 'Bills: '.$this->hintText($arguments))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->schema(fn (array $arguments) => $this->bills((int) $arguments['batch']));
    }

    public function withdrawAction(): Action
    {
        return Action::make('withdraw')
            ->label('Withdraw')
            ->color('danger')
            ->modalHeading('Withdraw this recall')
            ->modalDescription('Counters can sell these batches again from their next sync. The record stays, marked as withdrawn.')
            ->schema([TextInput::make('reason')->label('Reason')->required()->maxLength(500)])
            ->action(function (array $data, array $arguments): void {
                try {
                    app(Recalls::class)->withdraw((int) $arguments['recall'], (string) $data['reason'], $this->user());
                } catch (RecallRefused) {
                    throw self::fieldError('reason', 'This recall has already been withdrawn.');
                }
                Notification::make()->success()->title('Recall withdrawn')->send();
            });
    }

    private static function fieldError(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages(["mountedActions.0.data.{$field}" => $message]);
    }

    private function hintText(array $arguments): string
    {
        $hint = app(Recalls::class)->pullHint((int) $arguments['batch'], $this->user());

        return "{$hint->product_name}, batch {$hint->number}";
    }

    /** @return list<mixed> */
    private function sections(): array
    {
        $recalls = app(Recalls::class)->rows($this->user());
        if ($recalls === []) {
            return [Section::make('No recalls recorded')->description('Record a recall when DRAP, a manufacturer or a distributor sends a notice.')];
        }

        return array_map(fn (object $r) => $this->section($r), $recalls);
    }

    private function section(object $r): Section
    {
        $time = fn (string $at) => Carbon::parse($at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a');
        $notice = self::ISSUERS[$r->issued_by].', '.self::day($r->issued_on).($r->reference === null ? '' : ", {$r->reference}");
        $withdrawn = $r->withdrawn_at !== null;

        $rows = [TextEntry::make("reason_{$r->id}")->hiddenLabel()->state("Reason: {$r->reason}. Recorded {$time($r->recorded_at)} by {$r->recorded_by}.")];
        if ($withdrawn) {
            $rows[] = TextEntry::make("withdrawn_{$r->id}")->hiddenLabel()->color('gray')
                ->state("Withdrawn {$time($r->withdrawn_at)} by {$r->withdrawn_by}: {$r->withdrawn_reason}");
        }
        foreach ($r->batches as $b) {
            $found = $b->units_found === null ? null : ($b->units_found === 0 ? 'None found' : "{$b->units_found} units pulled");
            [$state, $color] = match (true) {
                $withdrawn => [$found ?? 'Not checked', 'gray'],
                $b->to_pull => ['To pull'.($found === null ? '' : " again ({$found} before)"), 'danger'],
                default => [$found, 'success'],
            };
            $rows[] = Flex::make([
                TextEntry::make("number_{$b->id}")->hiddenLabel()->state($b->number.($b->on_record ? '' : ' (never received by number)')),
                TextEntry::make("state_{$b->id}")->hiddenLabel()->badge()->color($color)->state($state),
                Actions::make([
                    ...($withdrawn ? [] : [($this->pullAction)(['batch' => $b->id])]),
                    ($this->billsAction)(['batch' => $b->id]),
                ])->grow(false),
            ])->from('md');
        }

        return Section::make($r->product_name)
            ->description($notice)
            ->collapsed($withdrawn)
            ->headerActions($withdrawn ? [] : [($this->withdrawAction)(['recall' => $r->id])])
            ->schema($rows);
    }

    /** @return list<mixed> */
    private function bills(int $recallBatchId): array
    {
        $sold = app(Recalls::class)->bills($recallBatchId, $this->user());

        return [
            self::rows('bills', ['receipt' => 'Bill', 'date' => 'Date', 'units' => 'Units', 'customer' => 'Customer', 'phone' => 'Phone'], array_map(fn (object $b) => [
                'receipt' => $b->receipt_number,
                'date' => Carbon::parse($b->occurred_at)->setTimezone('Asia/Karachi')->format('j M Y, g:i a'),
                'units' => (string) $b->units,
                'customer' => $b->customer_name,
                'phone' => $b->customer_phone,
            ], $sold->bills), 'No bill names this batch.'),
            TextEntry::make('unconfirmed')->hiddenLabel()->state($sold->unconfirmed_units === null
                ? 'The store has no record of receiving this batch number.'
                : "{$sold->unconfirmed_units} units of this medicine were sold without a batch since this batch first arrived. They may include this batch."),
        ];
    }
}
