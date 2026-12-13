<?php

namespace App\Filament\Resources\Devices\Pages;

use App\Filament\Resources\Devices\DeviceResource;
use App\Modules\Devices\DeviceScreen;
use App\Modules\Devices\EnrolmentCodes;
use App\Modules\Devices\Exceptions\EnrolmentRefused;
use App\Modules\Tenancy\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The devices list and the one-time enrolment code (SYN-7; Q-023, Q-024, Q-112, Q-117). The code
 * is created by EnrolmentCodes and shown once, in a notification; only its peppered hash is stored.
 * An owner enrols into any branch, a manager only into their own (checked here, on the screen).
 */
class ListDevices extends ListRecords
{
    protected static string $resource = DeviceResource::class;

    protected function getHeaderActions(): array
    {
        $screen = app(DeviceScreen::class);

        return [
            Action::make('createEnrolmentCode')
                ->label('Enrolment code')
                ->modalHeading('Create a one-time enrolment code')
                ->modalDescription('Type the code on the counter within 15 minutes. It is shown once.')
                ->schema([
                    Select::make('branch_id')->label('Branch')
                        ->options(fn () => $screen->branches($this->user()))
                        ->default(fn () => (int) $this->user()->branch_id)
                        ->required()
                        ->live(),
                    Select::make('device_id')->label('Re-enrol an existing counter (optional)')
                        ->options(fn (Get $get) => $screen->devices($this->user(), self::positiveId($get('branch_id'))))
                        ->placeholder('A new counter'),
                ])
                ->action(function (array $data, Action $action) use ($screen): void {
                    $user = $this->user();
                    $branchId = (int) $data['branch_id'];
                    $deviceId = self::positiveId($data['device_id'] ?? null);

                    if (! $screen->mayEnrolInto($user, $branchId)) {
                        Notification::make()->danger()->title('You can enrol counters only into your own branch.')->send();
                        $action->halt();
                    }

                    try {
                        $code = app(EnrolmentCodes::class)->create((int) $user->tenant_id, $branchId, (int) $user->id, $deviceId);
                    } catch (EnrolmentRefused $e) {
                        Notification::make()->danger()->title('No code created')->body($e->getMessage())->send();
                        $action->halt();
                    }

                    Notification::make()->success()->persistent()
                        ->title("Enrolment code: {$code}")
                        ->body('Single use, valid for 15 minutes. It will not be shown again.')
                        ->send();
                }),
        ];
    }

    private static function positiveId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
