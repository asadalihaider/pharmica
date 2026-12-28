<?php

namespace App\Filament\Resources\SupplierInvoices\Pages;

use App\Filament\Concerns\AddsNewProduct;
use App\Filament\Concerns\SaysBusy;
use App\Filament\Forms\RupeesInput;
use App\Filament\Resources\SupplierInvoices\BatchFields;
use App\Filament\Resources\SupplierInvoices\SupplierInvoiceResource;
use App\Modules\Stock\Data\PurchaseInvoiceData;
use App\Modules\Stock\Data\PurchaseLineData;
use App\Modules\Stock\Exceptions\ReceivingRefused;
use App\Modules\Stock\Models\SupplierInvoice;
use App\Modules\Stock\PurchasePoster;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Keys a supplier invoice and posts it through PurchasePoster (STK-6, Q-093). */
class CreateSupplierInvoice extends CreateRecord
{
    use AddsNewProduct;
    use SaysBusy;

    protected static string $resource = SupplierInvoiceResource::class;

    protected static bool $canCreateAnother = false;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $invoice = new PurchaseInvoiceData(
            supplierId: (int) $data['supplier_id'],
            invoiceNumber: (string) $data['invoice_number'],
            invoiceDate: (string) $data['invoice_date'],
            lines: array_values(array_map(fn (array $line) => new PurchaseLineData(
                productId: (int) $line['product_id'],
                packId: (int) $line['pack_id'],
                billedPacks: (int) $line['billed_packs'],
                bonusPacks: (int) $line['bonus_packs'],
                ratePaisa: RupeesInput::paisa($line['rate']),
                discountPaisa: RupeesInput::paisa($line['discount']),
                taxPaisa: RupeesInput::paisa($line['tax']),
                quickReceiveLineId: SupplierInvoiceResource::id($line['quick_receive_line_id'] ?? null),
                batches: BatchFields::toData($line['batches'] ?? []),
            ), $data['lines'])),
            reissueConfirmed: (bool) ($data['reissue_confirmed'] ?? false),
            warningsChecked: (bool) ($data['warnings_checked'] ?? false),
        );

        /** @var User $user */
        $user = Filament::auth()->user();

        try {
            $documentId = app(PurchasePoster::class)->post($invoice, $user);
        } catch (ReceivingRefused $e) {
            throw ValidationException::withMessages(BatchFields::message($e) ?? match ($e->reason) {
                'duplicate_invoice' => ['data.invoice_number' => 'This supplier invoice number and date is already entered. Confirm a re-issue to enter it again.'],
                'short_of_quick_receive' => ['data.lines' => 'An invoice line has fewer units than the quick-receive line it settles. Correct the shelf with a count.'],
                'quick_receive_line_settled' => ['data.lines' => 'That quick-receive line is already settled by another invoice.'],
                default => ['data.lines' => $e->getMessage()],
            });
        } catch (InvalidArgumentException) {
            // A pack or quick-receive line that does not belong to the line's product or this branch.
            throw ValidationException::withMessages([
                'data.lines' => 'A line names a pack or quick-receive line that does not belong to its product in this branch.',
            ]);
        }

        return SupplierInvoice::query()->where('document_id', $documentId)->firstOrFail();
    }
}
