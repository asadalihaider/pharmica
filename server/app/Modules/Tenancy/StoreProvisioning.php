<?php

namespace App\Modules\Tenancy;

use App\Modules\Users\StorePasswords;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * The operator's store setup (TEN-3, TEN-4, SYN-4; core-tables.md tenants, legal_entities,
 * branches, users; Q-028, Q-109, Q-110). Runs as the owner role (the pgsql_owner connection): the
 * application role cannot insert tenants, legal entities or branches, nor set paid_through_date.
 *
 * Row-level security is forced on these tables for the owner too, so each step sets
 * app.tenant_id (SET LOCAL) to the tenant it writes. A new tenant's ID is taken from its identity
 * sequence first, so the context can be set before the tenant row is inserted. Recovery keys are
 * created on first need (Q-087).
 */
final class StoreProvisioning
{
    public const CONNECTION = 'pgsql_owner';

    /** A host name's label (it is the store's address): no hyphen at either end. */
    private const SLUG = '/\A(?!-)[a-z0-9-]{3,30}(?<!-)\z/';

    public function __construct(private readonly DatabaseManager $db) {}

    public static function validSlug(string $slug): bool
    {
        return preg_match(self::SLUG, $slug) === 1;
    }

    /**
     * Creates, in one transaction, the tenant (tax profile unregistered, paid_through_date null,
     * named `$name`, or its slug without one, Q-146), one legal entity, one branch with the code
     * and the first owner user, and returns the tenant ID.
     *
     * @throws InvalidArgumentException a bad or taken slug, an empty branch code, a bad email, a password under 8 characters or an empty name; nothing is written
     */
    public function createTenant(string $slug, string $branchCode, string $ownerEmail, string $password, ?string $name = null): int
    {
        if (! self::validSlug($slug)) {
            throw new InvalidArgumentException('The address must be 3 to 30 small letters, digits and hyphens, and cannot start or end with a hyphen.');
        }
        if ($slug === TenantHosts::NETREX) {
            throw new InvalidArgumentException("The address '{$slug}' is reserved for Netrex.");
        }
        if (trim($branchCode) === '' || $branchCode !== trim($branchCode)) {
            throw new InvalidArgumentException('The branch code must not be empty or have surrounding spaces.');
        }
        if (filter_var($ownerEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('The owner email is not a valid email address.');
        }
        if (! StorePasswords::longEnough($password)) {
            throw new InvalidArgumentException('The owner password must be at least '.StorePasswords::MIN_LENGTH.' characters.');
        }
        $name = StoreName::checked($name ?? $slug);

        $db = $this->connection();

        try {
            return $this->insertStore($db, $slug, $name, $branchCode, $ownerEmail, $password);
        } catch (UniqueConstraintViolationException $e) {
            // Another tenants:create took the slug between the check and the insert.
            if (str_contains($e->getMessage(), 'tenants_slug_unique')) {
                throw new InvalidArgumentException("The address '{$slug}' is already taken.");
            }

            throw $e;
        }
    }

    private function insertStore(Connection $db, string $slug, string $name, string $branchCode, string $ownerEmail, string $password): int
    {
        return $db->transaction(function () use ($db, $slug, $name, $branchCode, $ownerEmail, $password): int {
            // The owner reads every tenant row through the slug_lookup policy.
            if ($db->selectOne('select 1 from tenants where slug = ?', [$slug]) !== null) {
                throw new InvalidArgumentException("The address '{$slug}' is already taken.");
            }

            $tenantId = (int) $db->selectOne("select nextval(pg_get_serial_sequence('tenants', 'id')) as id")->id;
            $this->setTenant($db, $tenantId);

            $db->insert('insert into tenants (id, slug, name) overriding system value values (?, ?, ?)', [$tenantId, $slug, $name]);
            $legalEntityId = (int) $db->selectOne('insert into legal_entities (tenant_id) values (?) returning id', [$tenantId])->id;
            $branchId = (int) $db->selectOne(
                'insert into branches (tenant_id, legal_entity_id, code) values (?, ?, ?) returning id',
                [$tenantId, $legalEntityId, $branchCode],
            )->id;
            $db->insert(
                "insert into users (tenant_id, legal_entity_id, branch_id, email, password_hash, role) values (?, ?, ?, ?, ?, 'owner')",
                [$tenantId, $legalEntityId, $branchId, $ownerEmail, Hash::make($password)],
            );

            return $tenantId;
        });
    }

    /**
     * Sets the tenant's paid_through_date; the next lease ends at its end plus the grace days
     * (SYN-4, Q-078, Q-110).
     *
     * @throws InvalidArgumentException an unknown slug or a date that is not a real Y-m-d date; nothing is written
     */
    public function setPaidThrough(string $slug, string $date): void
    {
        $parsed = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("'{$date}' is not a date in the form YYYY-MM-DD.");
        }

        $db = $this->connection();

        $db->transaction(function () use ($db, $slug, $date): void {
            $tenant = $db->selectOne('select id from tenants where slug = ?', [$slug]);
            if ($tenant === null) {
                throw new InvalidArgumentException("No store has the address '{$slug}'.");
            }

            $this->setTenant($db, (int) $tenant->id);
            $db->update('update tenants set paid_through_date = ?::date where id = ?', [$date, (int) $tenant->id]);
        });
    }

    private function setTenant(Connection $db, int $tenantId): void
    {
        $db->select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
    }

    private function connection(): Connection
    {
        return $this->db->connection(self::CONNECTION);
    }
}
