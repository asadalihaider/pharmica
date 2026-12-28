<?php

namespace App\Modules\Users;

use App\Mail\PasswordLink;
use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Exceptions\MissingTenantContext;
use App\Modules\Tenancy\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use App\Modules\Users\Exceptions\UserRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Store users' passwords (TEN-4, PRM-1; Q-261, Q-262). Everyone changes their own with the current
 * one; the owner sets anyone else's in the store; an owner who is locked out gets a link by email.
 * Runs inside the back-office request's tenant transaction, so row-level security keeps every read
 * and write to that store. Each change is an audit event `user.password` without the password. A
 * changed password ends the user's other sessions (Filament's AuthenticateSession).
 *
 * The link's token is kept, hashed, in the cache: one per user, for 60 minutes. It stops working
 * once it is used, a newer one is sent, the password changes another way, or the user is disabled
 * or is no longer an owner.
 */
final class StorePasswords
{
    public const MIN_LENGTH = 8;

    public const LINK_MINUTES = 60;

    /** Links sent to one owner in an hour; more are dropped without a word. */
    private const LINKS_PER_HOUR = 5;

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly RolePermissions $permissions,
        private readonly Audit $audit,
    ) {}

    public static function longEnough(#[SensitiveParameter] string $password): bool
    {
        return mb_strlen($password) >= self::MIN_LENGTH;
    }

    /**
     * @throws AuthorizationException the Netrex support user
     * @throws UserRefused short_password, wrong_password
     */
    public function changeOwn(User $by, #[SensitiveParameter] string $current, #[SensitiveParameter] string $new): void
    {
        $this->context();
        if ($by->role === 'support' || $by->isDisabled()) {
            throw new AuthorizationException('Only the store\'s own users have a password here.');
        }
        self::check($new);

        $hash = (string) DB::selectOne('select password_hash from users where id = ?', [(int) $by->id])->password_hash;
        if (! Hash::check($current, $hash)) {
            $this->audit->refused('user.password', 'wrong current password', 'user', (int) $by->id);

            throw new UserRefused('wrong_password');
        }

        $this->write((int) $by->id, $new);
        $this->audit->record('user.password', 'user', (int) $by->id, after: ['by' => 'self']);
    }

    /**
     * @throws AuthorizationException not the owner
     * @throws UserRefused unknown_user, own_password, disabled_user, short_password
     */
    public function reset(int $userId, #[SensitiveParameter] string $new, User $by): void
    {
        $this->context();
        $this->permissions->authorizeOwner($by, 'user.password', 'set another user\'s password');

        $user = DB::selectOne("select id, disabled_at from users where id = ? and role <> 'support'", [$userId]) ?? throw new UserRefused('unknown_user');
        if ($userId === (int) $by->id) {
            throw new UserRefused('own_password');
        }
        if ($user->disabled_at !== null) {
            throw new UserRefused('disabled_user');
        }
        self::check($new);

        $this->write($userId, $new);
        $this->audit->record('user.password', 'user', $userId, after: ['by' => 'owner']);
    }

    /** Emails a link to the address when it is an enabled owner of this store; says nothing either way. */
    public function sendLink(string $email): void
    {
        $tenantId = $this->context()->tenantId;
        $owner = DB::selectOne(
            "select id, email, password_hash from users where lower(email) = lower(?) and role = 'owner' and disabled_at is null",
            [trim($email)],
        );
        if ($owner === null || ! RateLimiter::attempt("store-password-links:{$tenantId}:{$owner->id}", self::LINKS_PER_HOUR, fn () => true, 3600)) {
            return;
        }

        $secret = Str::random(48);
        Cache::put(self::key($tenantId, (int) $owner->id), ['token' => hash('sha256', $secret), 'password' => hash('sha256', $owner->password_hash)], now()->addMinutes(self::LINK_MINUTES));

        $url = URL::temporarySignedRoute('filament.admin.auth.password-reset.reset', now()->addMinutes(self::LINK_MINUTES), ['token' => $owner->id.'.'.$secret]);
        $store = (string) DB::selectOne('select name from tenants where id = ?', [$tenantId])->name;
        Mail::to($owner->email)->queue(new PasswordLink($store, $url));

        $this->audit->record('user.password_link', 'user', (int) $owner->id);
    }

    /**
     * Sets the password of the owner the link was sent to.
     *
     * @throws UserRefused short_password, bad_link
     */
    public function useLink(#[SensitiveParameter] string $token, #[SensitiveParameter] string $new): void
    {
        $tenantId = $this->context()->tenantId;
        self::check($new);

        if (preg_match('/\A([1-9][0-9]{0,17})\.([A-Za-z0-9]{48})\z/', $token, $parts) !== 1) {
            throw new UserRefused('bad_link');
        }
        $userId = (int) $parts[1];
        $key = self::key($tenantId, $userId);

        // Locked, so the same link used twice at once sets one password.
        $owner = DB::selectOne("select id, password_hash from users where id = ? and role = 'owner' and disabled_at is null for update", [$userId]);
        $link = Cache::get($key);
        if ($owner === null || ! is_array($link)
            || ! hash_equals($link['token'], hash('sha256', $parts[2]))
            || ! hash_equals($link['password'], hash('sha256', $owner->password_hash))) {
            throw new UserRefused('bad_link');
        }

        $this->write($userId, $new);
        $this->audit->record('user.password', 'user', $userId, after: ['by' => 'email link'], actorUserId: $userId);
        Cache::forget($key);
    }

    /** @throws UserRefused short_password */
    private static function check(#[SensitiveParameter] string $password): void
    {
        if (! self::longEnough($password)) {
            throw new UserRefused('short_password');
        }
    }

    private function write(int $userId, #[SensitiveParameter] string $password): void
    {
        DB::update('update users set password_hash = ? where id = ?', [Hash::make($password), $userId]);
    }

    private static function key(int $tenantId, int $userId): string
    {
        return "store-password-link:{$tenantId}:{$userId}";
    }

    private function context(): TenantContext
    {
        return $this->transaction->current()
            ?? throw new MissingTenantContext('Password changes run inside a tenant transaction.');
    }
}
