<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\UserAdmin;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** The owner creates a user of the store, in the owner's legal entity and branch (Q-111). */
class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected static bool $canCreateAnother = false;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            $id = app(UserAdmin::class)->create((string) $data['email'], (string) $data['role'], (string) $data['password'], UserResource::actor(), $data['name'] ?? null);
        } catch (UserRefused $e) {
            throw ValidationException::withMessages([
                match ($e->reason) {
                    'bad_role' => 'data.role', 'short_password' => 'data.password', 'bad_name' => 'data.name', default => 'data.email'
                } => UserResource::refusal($e->reason),
            ]);
        }

        return User::query()->findOrFail($id);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
