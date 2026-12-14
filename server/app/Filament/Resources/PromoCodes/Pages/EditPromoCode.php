<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Modules\Promotions\Exceptions\PromoCodeRefused;
use App\Modules\Promotions\PromoCodes;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** An owner or manager changes a promo code; the code itself stays as created (Q-129). */
class EditPromoCode extends EditRecord
{
    protected static string $resource = PromoCodeResource::class;

    /**
     * The cap shown in rupees.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $cap = (int) $data['cap_paisa'];
        $data['cap_rupees'] = $cap % 100 === 0 ? intdiv($cap, 100) : $cap / 100;

        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(PromoCodes::class)->update(
                PromoCodeResource::actor(),
                (int) $record->getKey(),
                (int) $data['percent_off'],
                (int) $data['cap_rupees'] * 100,
                (string) $data['valid_from'],
                (string) $data['valid_to'],
                (bool) ($data['active'] ?? false),
            );
        } catch (PromoCodeRefused $e) {
            throw PromoCodeResource::fieldError($e);
        }

        return $record->refresh();
    }

    /** No delete: a code is retired by turning it off (Q-129). */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
