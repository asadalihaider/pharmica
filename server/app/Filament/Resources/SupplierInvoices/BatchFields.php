<?php

namespace App\Filament\Resources\SupplierInvoices;

use App\Modules\Stock\Data\ReceivedBatchData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\ReceiptLots;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The batch fields of the receiving screens (STK-2, Q-175): expiry typed as MM/YYYY (the end of
 * that month), printed MRP in rupees for the product's largest pack, a deliberate "not printed",
 * and the messages for the receiving refusals and warnings. Amounts are stored in paisa.
 */
final class BatchFields
{
    public const WARNINGS = [
        'batch_recalled' => 'a batch number is under a recall: do not put it on the shelf',
        'expiry_past' => 'an expiry date has already passed',
        'expiry_soon' => 'an expiry date is within 6 months',
        'expiry_far' => 'an expiry date is more than 5 years away',
        'mrp_differs_from_last_batch' => "an MRP differs from the product's last batch",
        'mrp_below_rate' => 'an MRP is below the purchase rate per unit',
    ];

    /** The batch rows repeater of an invoice line. */
    public static function repeater(): Repeater
    {
        return Repeater::make('batches')->label('Batches')->columnSpanFull()->columns(6)->minItems(1)->defaultItems(1)->schema([
            Toggle::make('not_printed')->label('Not printed')->live()->default(false),
            TextInput::make('number')->label('Batch')->maxLength(50)
                ->required(fn (Get $get) => ! $get('not_printed'))->hidden(fn (Get $get) => (bool) $get('not_printed')),
            self::expiry('expiry')->required(fn (Get $get) => ! $get('not_printed'))->hidden(fn (Get $get) => (bool) $get('not_printed')),
            self::mrp('mrp')->required(fn (Get $get) => ! $get('not_printed'))->hidden(fn (Get $get) => (bool) $get('not_printed')),
            TextInput::make('packs')->label('Packs')->required()->integer()->minValue(1),
            Toggle::make('update_batch_mrp')->label("Update this batch's MRP")->default(false)
                ->hidden(fn (Get $get) => (bool) $get('not_printed')),
        ]);
    }

    public static function expiry(string $name): TextInput
    {
        return TextInput::make($name)->label('Expiry (MM/YYYY)')->placeholder('06/2028')->regex('/^(0[1-9]|1[0-2])\/\d{4}$/');
    }

    public static function mrp(string $name): TextInput
    {
        return TextInput::make($name)->label('MRP of the largest pack (Rs)')->prefix('Rs')->regex('/^\d{1,9}(\.\d{1,2})?$/');
    }

    /** "MM/YYYY" as "YYYY-MM"; null for blank. */
    public static function month(?string $expiry): ?string
    {
        if (blank($expiry)) {
            return null;
        }
        if (preg_match('/^(0[1-9]|1[0-2])\/(\d{4})$/', trim($expiry), $m) !== 1) {
            throw ValidationException::withMessages(['data.lines' => "Expiry {$expiry} is not MM/YYYY."]);
        }

        return "{$m[2]}-{$m[1]}";
    }

    /** Rupees with at most two decimals as paisa, exactly; null for blank. */
    public static function paisa(?string $rupees): ?int
    {
        if (blank($rupees)) {
            return null;
        }
        if (preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', trim($rupees), $m) !== 1) {
            throw ValidationException::withMessages(['data.lines' => "MRP {$rupees} is not an amount in rupees."]);
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /** Paisa as rupees for a field. */
    public static function rupees(int $paisa): string
    {
        return intdiv($paisa, 100).'.'.str_pad((string) ($paisa % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return list<ReceivedBatchData>
     */
    public static function toData(array $rows): array
    {
        return array_values(array_map(fn (array $row) => (bool) ($row['not_printed'] ?? false)
            ? new ReceivedBatchData(packs: (int) $row['packs'], notPrinted: true)
            : new ReceivedBatchData(
                packs: (int) $row['packs'],
                number: filled($row['number'] ?? null) ? trim((string) $row['number']) : null,
                expiryMonth: self::month($row['expiry'] ?? null),
                mrpPaisa: self::paisa($row['mrp'] ?? null),
                updateBatchMrp: (bool) ($row['update_batch_mrp'] ?? false),
            ), $rows));
    }

    /** The form message for a slice 13a refusal, or null for another reason. */
    public static function message(ReceivingRefused $e): ?array
    {
        return match ($e->reason) {
            'batches_missing' => ['data.lines' => 'Each line needs its batches, or one row marked "Not printed".'],
            'batch_split_mismatch' => ['data.lines' => "A line's batch packs do not add up to its billed plus bonus packs."],
            'batch_incomplete' => ['data.lines' => 'A batch needs its number, expiry and MRP (on a quick-receive, number and expiry together or neither).'],
            'mrp_missing' => ['data.lines' => 'Each line needs the MRP printed on the pack.'],
            'batch_mrp_differs' => ['data.lines' => "That batch is already recorded with another MRP. Tick \"Update this batch's MRP\" if the new one is right."],
            'lot_replaced' => ['data.lines' => 'That lot has already been corrected.'],
            'warnings_unchecked' => ['data.warnings_checked' => 'Please check: '.implode('; ', array_map(fn ($c) => self::WARNINGS[$c] ?? $c, $e->details)).'. Then tick "I have checked these".'],
            default => null,
        };
    }

    /** Whether the signed-in user's store records batches at receiving (Q-176). */
    public static function on(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && (bool) DB::selectOne('select batches_at_receiving from tenants where id = ?', [(int) $user->tenant_id])?->batches_at_receiving;
    }

    /**
     * Prefills blank MRPs of $path's rows with the product's suggested MRP: its last batch's, else
     * the reference MRP of its largest pack (Q-175).
     */
    public static function prefill(mixed $productId, Get $get, Set $set, string $path): void
    {
        $user = Filament::auth()->user();
        if (! self::on() || blank($productId) || ! $user instanceof User) {
            return;
        }
        $mrp = self::rupees(app(ReceiptLots::class)->suggestedMrp((int) $productId, $user));
        $rows = $get($path);
        if (! is_array($rows)) {
            $set($path, $mrp);

            return;
        }
        foreach ($rows as $key => $row) {
            if (blank($row['mrp'] ?? null)) {
                $set("{$path}.{$key}.mrp", $mrp);
            }
        }
    }

    public static function warningsToggle(): Toggle
    {
        return Toggle::make('warnings_checked')->label('I have checked these')
            ->helperText('Needed when an expiry is past, within 6 months or more than 5 years away, or an MRP differs from the last batch or is below the purchase rate.')
            ->default(false);
    }
}
