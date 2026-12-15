<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use App\Modules\Customers\CustomerAdmin;
use App\Modules\Customers\Exceptions\CustomerRefused;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** An owner or manager corrects a customer's name or phone, or sets their credit limit (Q-158). */
class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    /**
     * The limit shown in whole rupees (limits are set in whole rupees).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['credit_limit_rupees'] = intdiv((int) $data['credit_limit_paisa'], 100);

        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(CustomerAdmin::class)->update(
                CustomerResource::actor(),
                (int) $record->getKey(),
                (string) $data['name'],
                (string) ($data['phone'] ?? ''),
                (int) $data['credit_limit_rupees'] * 100,
            );
        } catch (CustomerRefused $e) {
            throw CustomerResource::fieldError($e);
        }

        return $record->refresh();
    }

    /** No delete: customers carry khata history. */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
