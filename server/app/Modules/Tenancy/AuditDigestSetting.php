<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * How often the owners get the audit digest email (AUD-1, Q-185; core-tables.md
 * `tenants.audit_digest`): daily (the default), weekly on Mondays, or off. Set by the owner on the
 * store screen.
 */
final class AuditDigestSetting
{
    public const CHOICES = ['daily', 'weekly', 'off'];

    public function __construct(private readonly SettingChanges $settings) {}

    public function current(User $by): string
    {
        $this->settings->authorize($by, 'audit_digest');

        return (string) DB::selectOne('select audit_digest from tenants where id = ?', [(int) $by->tenant_id])->audit_digest;
    }

    /**
     * @throws AuthorizationException the user is not the owner
     * @throws InvalidArgumentException not daily, weekly or off
     */
    public function set(string $choice, User $by): void
    {
        $before = $this->current($by);

        if (! in_array($choice, self::CHOICES, true)) {
            throw new InvalidArgumentException("[{$choice}] is not daily, weekly or off.");
        }

        DB::update('update tenants set audit_digest = ? where id = ?', [$choice, (int) $by->tenant_id]);
        $this->settings->changed('audit_digest', 'audit_digest', $before, $choice, by: $by);
    }
}
