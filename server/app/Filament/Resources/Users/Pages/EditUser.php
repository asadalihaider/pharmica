<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\UserAdmin;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** The owner changes a user's name and role (Q-111, Q-262). */
class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(UserAdmin::class)->rename((int) $record->getKey(), $data['name'] ?? null, UserResource::actor());
            if ($data['role'] !== $record->role) {
                app(UserAdmin::class)->changeRole((int) $record->getKey(), (string) $data['role'], UserResource::actor());
            }
        } catch (UserRefused $e) {
            throw ValidationException::withMessages([($e->reason === 'bad_name' ? 'data.name' : 'data.role') => UserResource::refusal($e->reason)]);
        }

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
