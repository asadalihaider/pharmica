<?php

namespace App\Filament\Resources\SupplierReturns\Pages;

use App\Filament\Concerns\SaysBusy;
use App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource;
use App\Filament\Resources\SupplierReturns\SupplierReturnResource;
use App\Modules\Stock\Data\SupplierReturnData;
use App\Modules\Stock\Data\SupplierReturnLineData;
use App\Modules\Stock\Exceptions\ReturnRefused;
use App\Modules\Stock\Models\SupplierReturnLine;
use App\Modules\Stock\SupplierReturns;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Keys a return to a distributor and posts it through SupplierReturns (RET-4, Q-171). */
class CreateSupplierReturn extends CreateRecord
{
    use SaysBusy;

    protected static string $resource = SupplierReturnResource::class;

    protected static bool $canCreateAnother = false;

    protected static ?string $title = 'Return to distributor';

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $return = new SupplierReturnData(
            supplierId: (int) $data['supplier_id'],
            lines: array_values(array_map(function (array $line) {
                $lot = SupplierInvoiceResource::id($line['quarantine_lot_id'] ?? null);

                return new SupplierReturnLineData(
                    productId: (int) $line['product_id'],
                    reason: (string) $line['reason'],
                    packId: SupplierInvoiceResource::id($line['pack_id'] ?? null),
                    packs: $lot === null && filled($line['packs'] ?? null) ? (int) $line['packs'] : null,
                    batchId: SupplierInvoiceResource::id($line['batch_id'] ?? null),
                    quarantineLotId: $lot,
                );
            }, $data['lines'])),
        );

        /** @var User $user */
        $user = Filament::auth()->user();

        try {
            $documentId = app(SupplierReturns::class)->send($return, $user);
        } catch (ReturnRefused $e) {
            throw ValidationException::withMessages(['data.lines' => match ($e->reason) {
                'over_on_hand' => 'A product cannot go back in more units than are on the shelf.',
                'over_batch_delivered' => 'A batch cannot go back in more units than this distributor delivered of it, less earlier returns.',
                'lot_not_in_quarantine' => 'That quarantine lot has already left quarantine.',
                default => $e->getMessage(),
            }]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['data.lines' => $e->getMessage()]);
        }

        return SupplierReturnLine::query()
            ->whereIn('supplier_return_id', fn ($q) => $q->select('id')->from('supplier_returns')->where('document_id', $documentId))
            ->orderBy('id')->firstOrFail();
    }

    protected function getRedirectUrl(): string
    {
        return SupplierReturnResource::getUrl('index');
    }
}
