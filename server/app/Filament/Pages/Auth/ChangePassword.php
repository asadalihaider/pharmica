<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Forms\PasswordInput;
use App\Filament\Resources\Users\UserResource;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Exceptions\UserRefused;
use App\Modules\Users\StorePasswords;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Every store user changes their own password with the current one (PRM-1, Q-262). Opened from the
 * user menu. This session goes on; the user's other sessions end.
 *
 * @property-read Schema $form
 */
class ChangePassword extends Page
{
    use WithRateLimiting;

    protected static ?string $slug = 'change-password';

    protected static ?string $title = 'Change password';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role !== 'support';
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('current')->label('Current password')->password()->revealable()->autocomplete('current-password')->required(),
                PasswordInput::make('password', 'New password')
                    ->same('again')
                    ->validationMessages(['same' => 'The two new passwords are not the same.', 'min' => 'Use at least '.StorePasswords::MIN_LENGTH.' characters.']),
                TextInput::make('again')->label('New password again')->password()->revealable()->autocomplete('new-password')->required()->dehydrated(false),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Change password')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $e) {
            throw ValidationException::withMessages(['data.current' => "Too many attempts. Try again in {$e->secondsUntilAvailable} seconds."]);
        }

        /** @var User $user */
        $user = Filament::auth()->user();

        try {
            app(StorePasswords::class)->changeOwn($user, (string) $data['current'], (string) $data['password']);
        } catch (UserRefused $e) {
            throw ValidationException::withMessages([
                ($e->reason === 'wrong_password' ? 'data.current' : 'data.password') => UserResource::refusal($e->reason),
            ]);
        }

        // This session carries the new password's fingerprint; every other one ends at its next request.
        $user->refresh();
        session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()));

        $this->form->fill();
        Notification::make()->success()->title('Password changed')->body('You are signed out everywhere else.')->send();
    }
}
