<?php

namespace App\Filament\Resources\QuickReceives\Pages;

use App\Filament\Resources\QuickReceives\QuickReceiveResource;
use App\Modules\Stock\Data\QuickReceiveData;
use App\Modules\Stock\Data\QuickReceiveLineData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\Models\QuickReceive;
use App\Modules\Stock\QuickReceivePoster;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Keys a quick-receive and posts it through QuickReceivePoster (STK-6, Q-093). */
class CreateQuickReceive extends CreateRecord
{
    protected static string $resource = QuickReceiveResource::class;

    protected static bool $canCreateAnother = false;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $receive = new QuickReceiveData(
            supplierId: (int) $data['supplier_id'],
            lines: array_values(array_map(fn (array $line) => new QuickReceiveLineData(
                productId: (int) $line['product_id'],
                packId: (int) $line['pack_id'],
                packs: (int) $line['packs'],
            ), $data['lines'])),
        );

        /** @var User $user */
        $user = Filament::auth()->user();

        try {
            $documentId = app(QuickReceivePoster::class)->post($receive, $user);
        } catch (ReceivingRefused $e) {
            throw ValidationException::withMessages([
                'data.lines' => $e->reason === 'no_trade_price'
                    ? 'A product has no trade price in this branch and no catalog trade price: enter its invoice instead.'
                    : $e->getMessage(),
            ]);
        } catch (InvalidArgumentException) {
            // A pack or batch that does not belong to the line's product in this branch.
            throw ValidationException::withMessages([
                'data.lines' => 'A line names a pack or batch that does not belong to its product in this branch.',
            ]);
        }

        return QuickReceive::query()->where('document_id', $documentId)->firstOrFail();
    }
}
