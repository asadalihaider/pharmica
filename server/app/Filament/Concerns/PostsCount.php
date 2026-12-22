<?php

namespace App\Filament\Concerns;

use App\Modules\Stock\CountPoster;
use App\Modules\Stock\CountScreen;
use App\Modules\Stock\Data\StockCountData;
use App\Modules\Stock\Data\StockCountLineData;
use App\Modules\Stock\Exceptions\CountRefused;
use App\Modules\Stock\Models\StockCount;
use App\Modules\Stock\ReceivingOptions;
use App\Modules\Tenancy\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/**
 * The create page of an opening stock or stock count (STK-7, STK-10, Q-093, Q-106, Q-107): the
 * count starts when the page is opened (server time), the page shows how many products of the
 * branch are uncounted and which devices have not synced since the count started (an opening stock
 * records marks and is adjusted by late bills like any count), and posting goes through
 * CountPoster with the page's KIND.
 */
trait PostsCount
{
    use SaysBusy;

    /** Server time the page was opened; not settable by the browser. */
    #[Locked]
    public ?string $startedAt = null;

    public function mount(): void
    {
        parent::mount();

        $this->startedAt = app(CountScreen::class)->now();
    }

    public function getSubheading(): ?string
    {
        $screen = app(CountScreen::class);
        $branchId = (int) $this->user()->branch_id;
        $uncounted = $screen->uncountedProducts($branchId);

        $text = "{$uncounted} uncounted ".Str::plural('product', $uncounted).' in this branch.';

        if ($this->startedAt !== null) {
            $stale = $screen->devicesNotSyncedSince($branchId, $this->startedAt);

            if ($stale !== []) {
                $text .= ' '.implode(', ', $stale).': not synced since the count started. Bills they made before the count will adjust it when they sync.';
            }
        }

        return $text;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $count = new StockCountData(
            kind: static::KIND,
            startedAt: CarbonImmutable::parse($this->startedAt ?? app(CountScreen::class)->now()),
            lines: array_values(array_map(fn (array $line) => new StockCountLineData(
                productId: (int) $line['product_id'],
                countedUnits: (int) $line['counted_units'],
            ), $data['lines'])),
        );

        try {
            $documentId = app(CountPoster::class)->post($count, $this->user());
        } catch (CountRefused $e) {
            throw ValidationException::withMessages([
                'data.lines' => match ($e->reason) {
                    'product_already_counted' => 'A product is already counted: change its stock with a stock count instead.',
                    'product_without_cost' => 'No trade price yet for '.implode(', ', array_map(app(ReceivingOptions::class)->productName(...), $e->productIds))
                        .'. Open Products and choose Activate to set it, then count again.',
                    default => $e->getMessage(),
                },
            ]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['data.lines' => $e->getMessage()]);
        }

        return StockCount::query()->where('document_id', $documentId)->firstOrFail();
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
