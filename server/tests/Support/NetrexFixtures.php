<?php

namespace Tests\Support;

use App\Modules\Support\Models\Staff;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

/**
 * Slice 23, the Netrex panel (PRM-4; core-tables.md section 19f "The Netrex panel"). Used with
 * AuditFixtures (staffUser, grantSupport).
 */
trait NetrexFixtures
{
    /** A base32 authenticator secret. */
    protected const APP_SECRET = 'JBSWY3DPEHPK3PXP';

    /** A staff member whose authenticator app is already set up. */
    protected function staffMember(string $email, string $role): Staff
    {
        $id = $this->staffUser($email, $role);
        $this->fixture()->update('update staff_users set app_code_secret = ? where id = ?', [Crypt::encryptString(self::APP_SECRET), $id]);

        return Staff::query()->findOrFail($id);
    }

    protected function superAdmin(string $email = 'sana@netrex.example'): Staff
    {
        return $this->staffMember($email, 'super_admin');
    }

    protected function supportStaff(string $email = 'ali@netrex.example'): Staff
    {
        return $this->staffMember($email, 'support');
    }

    protected function netrexUrl(string $path = '/'): string
    {
        return $this->tenantUrl('netrex', $path);
    }

    /** Runs a Livewire test of a Netrex panel page as the staff member. */
    protected function onNetrex(Staff $staff, Closure $test): mixed
    {
        Auth::forgetGuards();
        $this->actingAs($staff, 'staff');
        Filament::setCurrentPanel('netrex');

        return $test();
    }

    /** The HTTP response to a GET on the Netrex host, signed in as the staff member in a fresh session. */
    protected function netrexGet(?Staff $staff, string $path)
    {
        session()->invalidate();
        Auth::forgetGuards();

        return $this->withSession($staff === null ? [] : [Auth::guard('staff')->getName() => $staff->id])->get($this->netrexUrl($path));
    }

    protected function staffRow(int $id): object
    {
        return $this->fixture()->selectOne('select * from staff_users where id = ?', [$id]);
    }
}
