<?php

namespace App\Http\Controllers;

use App\Modules\Prescriptions\Prescriptions;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Response;

/** A prescription's photo, for a signed-in QP, manager or owner (SAF-5, Q-236): each view is logged. */
final class PrescriptionPhotoController extends Controller
{
    public function __invoke(int $photo, Prescriptions $prescriptions): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $file = $prescriptions->openPhoto($photo, $user);
        abort_if($file === null, 404);

        return response($file->contents, 200, [
            'Content-Type' => $file->mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
