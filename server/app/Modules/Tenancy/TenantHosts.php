<?php

namespace App\Modules\Tenancy;

use Illuminate\Database\DatabaseManager;

/** Maps {slug}.<product domain> to a tenant (TEN-4, Q-028). */
final class TenantHosts
{
    /** The Netrex panel's own subdomain, never a store's (PRM-4, Q-254). */
    public const NETREX = 'netrex';

    private const SLUG = '/^[a-z0-9-]{3,30}$/';

    public function __construct(private readonly DatabaseManager $db) {}

    public function tenantIdForHost(string $host): ?int
    {
        $suffix = '.'.config('tenancy.product_domain');

        if (! str_ends_with($host, $suffix)) {
            return null;
        }

        return $this->tenantIdForSlug(substr($host, 0, -strlen($suffix)));
    }

    public static function netrexHost(): string
    {
        return self::NETREX.'.'.config('tenancy.product_domain');
    }

    public function tenantIdForSlug(string $slug): ?int
    {
        if ($slug === self::NETREX || ! preg_match(self::SLUG, $slug)) {
            return null;
        }

        // SECURITY DEFINER lookup: the only way to read tenants before app.tenant_id is set.
        $id = $this->db->connection()->selectOne('select find_tenant_by_slug(?) as id', [$slug])->id;

        return $id === null ? null : (int) $id;
    }
}
