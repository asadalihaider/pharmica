<?php

namespace App\Filament\Resources\PromoCodes\Pages;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Modules\Promotions\Exceptions\PromoCodeRefused;
use App\Modules\Promotions\Models\PromoCode;
use App\Modules\Promotions\PromoCodes;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** An owner or manager creates a promo code; the cap is typed in whole rupees (Q-129). */
class CreatePromoCode extends CreateRecord
{
    protected static string $resource = PromoCodeResource::class;

    protected static bool $canCreateAnother = false;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            $id = app(PromoCodes::class)->create(
                PromoCodeResource::actor(),
                (string) $data['code'],
                (int) $data['percent_off'],
                (int) $data['cap_rupees'] * 100,
                (string) $data['valid_from'],
                (string) $data['valid_to'],
                (bool) ($data['active'] ?? false),
            );
        } catch (PromoCodeRefused $e) {
            throw PromoCodeResource::fieldError($e);
        }

        return PromoCode::query()->findOrFail($id);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
