<?php

use App\Modules\Support\Models\Staff;
use App\Modules\Tenancy\Models\User;

return [

    'defaults' => [
        'guard' => 'web',
    ],

    // Back-office users log in with a session on their tenant's subdomain (TEN-4).
    // Devices authenticate with a per-device bearer token (App\Modules\Tenancy\DeviceTokens),
    // not through a Laravel guard.
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        // Netrex staff, only in the Netrex panel on its own host (PRM-4, Q-254).
        'staff' => [
            'driver' => 'session',
            'provider' => 'staff',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
        'staff' => [
            'driver' => 'eloquent',
            'model' => Staff::class,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
