<?php

namespace Tests\Support;

use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/**
 * Slice 8 (store setup for the online MVP) helpers (TEN-1 to TEN-4, SYN-4, SYN-7, STK-3, STK-7;
 * core-tables.md section 2 tenants, branches, devices, enrolment_codes, section 3 catalog and
 * tenant_products, users as amended for slice 8; sync-api.yaml /devices/register and /sync/state
 * cashiers; Q-023 to Q-028, Q-079, Q-087, Q-093, Q-099, Q-109 to Q-114). Use with CostingFixtures
 * (asUser, activate) and DeviceFixtures or SalesFixtures.
 *
 * The test-facing API the tests assume.
 *
 * Operator commands (Q-109, Q-110, Q-113). They run as the owner role (the `pgsql_owner`
 * connection): the application role has no INSERT on tenants, legal_entities, branches, products or
 * packs and no UPDATE on tenants.paid_through_date. A refusal is a non-zero exit code (an exception
 * also counts as a refusal) and writes nothing.
 *
 * - `tenants:create {slug} {branch-code} {owner-email} {--password=}` creates, in one transaction,
 *   the tenant (`tax_profile` unregistered, `paid_through_date` null), one legal entity, one branch
 *   with the code, and the first user: role owner, in that legal entity and branch, with the password
 *   hashed by Laravel's Hash (verifiable with password_verify). Without --password it asks for the
 *   password without echo. The password is never printed. Refused: a slug that does not match
 *   `^[a-z0-9-]{3,30}$` (Q-028) or is already taken. Recovery keys are created on first need (Q-087).
 * - `tenants:paid-through {slug} {date}` sets `tenants.paid_through_date` to the date (Y-m-d).
 *   Refused: an unknown slug, or a date that is not a real Y-m-d date.
 * - `catalog:import {file}` reads a UTF-8 CSV whose first line is exactly the header
 *   `gtin,brand_name,manufacturer,registration_number,pack_units,reference_mrp_paisa,catalog_trade_price_paisa`
 *   (a file with any other header, or no such file, is refused as a whole). Each further line adds
 *   one pack (`conversion_version` 1) to the global catalog. Lines of the file with the same
 *   `brand_name`, `manufacturer` and `registration_number` (an empty registration matches only an
 *   empty one) are packs of one product (Q-118); each such product is added with `concept_id` null
 *   (unlinked, sold flagged UNLINKED_PRODUCT until the catalog slice links it) and `is_suspense`
 *   false. `registration_number` and `catalog_trade_price_paisa` may be empty (stored as null).
 *   A line whose GTIN already belongs to a pack is skipped and changes nothing, so importing a file
 *   again is idempotent. A bad line is not imported and is reported in the output as "line N" (N is
 *   the line number in the file; the header is line 1); the other lines are still imported. A line
 *   is bad when: `gtin` is empty or not digits; `brand_name` or `manufacturer` is empty;
 *   `pack_units` is not a positive integer; `reference_mrp_paisa` is not a non-negative integer of
 *   paisa; `catalog_trade_price_paisa` is given and is not a non-negative integer of paisa.
 *
 * Plain services (they run inside the caller's tenant transaction, the back-office request's, and
 * take tenant, legal entity and branch from the acting user, TEN-3; tests call them through asUser):
 *
 * - `App\Modules\Tenancy\TaxProfiles::set(string $profile, User $by): void`: the owner sets
 *   `tenants.tax_profile` (`unregistered` or `registered`) of their own tenant. It applies to
 *   invoices posted afterwards; each invoice keeps the profile it posted under (Q-110).
 * - `App\Modules\Users\UserAdmin` (Q-111):
 *   - `create(string $email, string $role, string $password, User $by): int` returns the new
 *     `users.id`; the user is in $by's tenant, legal entity and branch; owner only;
 *   - `changeRole(int $userId, string $role, User $by): void`, owner only;
 *   - `setPin(int $userId, string $pin, User $by): void` and `clearPin(int $userId, User $by): void`,
 *     owner or manager, for a user whose role is cashier or qp; the PIN is 4 to 6 digits, stored as
 *     an Argon2id PHC string (Q-079);
 *   - `disable(int $userId, User $by): void`, owner only: sets `disabled_at` and clears `pin_hash`.
 *     A disabled user cannot log in, and an open back-office session of theirs is refused and
 *     ended at its next request (Q-119). An incremental /sync/state then sends a `cashier`
 *     DeletionItem `{entity: cashier, id: user id}` for each user of the device's branch whose row
 *     changed since the cursor and who is disabled or has no PIN; a full pull sends no deletions
 *     (sync-api.yaml DeletionItem, Q-116). Owner and manager PINs come only from `users:set-pin`
 *     (Q-115).
 *   An actor whose role may not do it, or a PIN for an owner or manager set or cleared by a manager,
 *   gets `Illuminate\Auth\Access\AuthorizationException`. Other refusals throw
 *   `App\Modules\Users\Exceptions\UserRefused` (a RuntimeException) with a public readonly string
 *   `$reason`: `unknown_user` (no such user in the tenant), `email_taken`, `bad_role`, `bad_pin`,
 *   `own_account` (a user disabling themselves or changing their own role) or `last_owner` (the
 *   last enabled owner of the tenant disabled or given another role) (Q-122).
 *   Nothing is written.
 * - `App\Modules\Stock\ProductActivation` (STK-7, Q-114), owner or manager, in $by's branch
 *   (AuthorizationException for any other role, nothing written):
 *   - `activate(int $productId, int $packId, ?int $tradePricePaisa, User $by): void` activates the
 *     product in the branch: `tenant_products.activated_at` set, `trade_price_paisa` the price for
 *     the chosen pack and `trade_price_units` that pack's `pack_units`. Refusals throw
 *     `App\Modules\Stock\Exceptions\ActivationRefused` (a RuntimeException) with a public readonly
 *     string `$reason`: `unknown_product`, `pack_not_of_product`, `trade_price_required` (null or
 *     negative). Nothing is written.
 *   - `activateCsv(string $csv, User $by): App\Modules\Stock\Data\ActivationCsvResult` reads a CSV
 *     whose first line is `gtin,trade_price_rs` and activates, per line, the product of the pack
 *     with that GTIN at that price for that pack's units. The result has public readonly
 *     `int $activated` and `array $rejected` (line number in the file, header = line 1, => reason
 *     `unknown_gtin` or `trade_price_required`); rejected lines write nothing, the others are
 *     activated.
 * - `App\Modules\Devices\EnrolmentCodes` (existing) creates the codes for the screen. On the screen
 *   an owner may enrol into any branch of the tenant and a manager only into their own branch (Q-112).
 *
 * Filament (admin panel; every screen refuses cashiers and QPs, the pages themselves and not only
 * the menu):
 *
 * - Page `App\Filament\Pages\StoreSettings` (/admin/store-settings), owner only: form field
 *   `tax_profile` (`unregistered` or `registered`), saved by the Livewire method `save` through
 *   TaxProfiles (Q-110). No other field.
 * - `App\Filament\Resources\Users\UserResource` (/admin/users), owner and manager:
 *   - list page `App\Filament\Resources\Users\Pages\ListUsers`, the tenant's users, keyed by
 *     `users.id`, with record actions `setPin` (data `pin`) and `clearPin`, visible to the owner and
 *     managers on cashier and QP rows only, and `disable`, visible to the owner only;
 *   - create page `App\Filament\Resources\Users\Pages\CreateUser` (/admin/users/create), owner only,
 *     fields `email`, `role`, `password`;
 *   - edit page `App\Filament\Resources\Users\Pages\EditUser` (/admin/users/{id}/edit), owner only,
 *     field `role`, saved by `save`.
 * - `App\Filament\Resources\Devices\DeviceResource` (/admin/devices), owner and manager: list page
 *   `App\Filament\Resources\Devices\Pages\ListDevices`, read-only, listing the devices of a manager's
 *   own branch (the owner's: every branch) with their code, last sync (`devices.last_synced_at` as
 *   `Y-m-d H:i` in Asia/Karachi) and journal status (`ok`, `missing`, `failing`); and a header action
 *   `createEnrolmentCode` with data `branch_id` and optional `device_id` (a device of that branch to
 *   re-enrol, Q-023). The new code is shown once, in a Filament notification whose title or body
 *   contains the 8-character code; it is never stored in clear or shown again (Q-112).
 * - `App\Filament\Resources\Products\ProductResource` (/admin/products), owner and manager: list page
 *   `App\Filament\Resources\Products\Pages\ListProducts`, the global catalog without the suspense
 *   product, keyed by `products.id`, searchable by brand name and by pack GTIN, with a record action
 *   `activate` (data `pack_id`, one of the product's packs, and `trade_price_paisa`, the trade price
 *   for that pack in paisa) through ProductActivation, and the store CSV upload (Q-113, Q-114).
 */
trait StoreSetupFixtures
{
    /** @return array{0: int, 1: string} exit code and output of an Artisan command; an exception counts as exit 1 */
    protected function runCommand(string $command, array $arguments): array
    {
        // Operator commands name the Netrex staff member running them (Q-193, Q-197).
        if (in_array($command, ['tenants:create', 'tenants:paid-through', 'catalog:import', 'staff:create', 'staff:disable'], true) && ! array_key_exists('--staff', $arguments)) {
            $arguments['--staff'] = $this->operatorStaff();
        }

        try {
            $exit = Artisan::call($command, $arguments);

            return [$exit, Artisan::output()];
        } catch (\Throwable $e) {
            return [1, $e->getMessage()];
        }
    }

    /** @return array{0: int, 1: string} */
    protected function createTenantCommand(string $slug, string $branchCode, string $ownerEmail, string $password = 'Str0ng-owner-pass'): array
    {
        return $this->runCommand('tenants:create', [
            'slug' => $slug,
            'branch-code' => $branchCode,
            'owner-email' => $ownerEmail,
            '--password' => $password,
        ]);
    }

    /** @return array{0: int, 1: string} */
    protected function paidThroughCommand(string $slug, string $date): array
    {
        return $this->runCommand('tenants:paid-through', ['slug' => $slug, 'date' => $date]);
    }

    /** @return array{0: int, 1: string} */
    protected function catalogImportCommand(string $file): array
    {
        return $this->runCommand('catalog:import', ['file' => $file]);
    }

    /** Writes CSV text to a new temporary file and returns its path; removed at the end of the test. */
    protected function csvFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pharmica-csv-').'.csv';
        file_put_contents($path, $contents);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    /** A GTIN-13 with a correct check digit from 12 digits. */
    protected static function gtin13(string $twelve): string
    {
        $sum = 0;
        foreach (str_split($twelve) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return $twelve.((10 - $sum % 10) % 10);
    }

    /** A further pack of a product, with a GTIN; returns packs.id. */
    protected function addPack(int $productId, int $packUnits, int $mrpPaisa, ?string $gtin = null): int
    {
        return $this->fixture()->selectOne(
            'insert into packs (product_id, gtin, pack_units, conversion_version, reference_mrp_paisa) values (?, ?, ?, 1, ?) returning id',
            [$productId, $gtin, $packUnits, $mrpPaisa],
        )->id;
    }

    protected function setGtin(int $packId, string $gtin): void
    {
        $this->fixture()->update('update packs set gtin = ? where id = ?', [$gtin, $packId]);
    }

    protected function tenantBySlug(string $slug): ?object
    {
        return $this->fixture()->selectOne('select * from tenants where slug = ?', [$slug]);
    }

    protected function userRow(int $userId): ?object
    {
        return $this->fixture()->selectOne('select * from users where id = ?', [$userId]);
    }

    /** @return list<object> tenant_products rows of a product, by branch */
    protected function activationsOf(int $productId): array
    {
        return $this->fixture()->select('select * from tenant_products where product_id = ? order by tenant_id, branch_id', [$productId]);
    }

    /**
     * Drives the real Filament login form over HTTP on the tenant's subdomain (as SubdomainLoginTest):
     * the page request, then the Livewire update request that submits it.
     */
    protected function submitLogin(string $slug, string $email, string $password, ?string $code = null): TestResponse
    {
        session()->invalidate();
        Auth::forgetGuards();

        $page = $this->get($this->tenantUrl($slug, '/admin/login'));
        $page->assertOk();
        $html = $page->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn (string $s) => in_array(json_decode($s, true)['memo']['name'] ?? '', ['Filament\\Auth\\Pages\\Login', 'App\\Filament\\Pages\\Auth\\Login'], true)); // the store's login page (PRM-4)
        $this->assertNotNull($snapshot, 'Login component not found on the page.');

        $updatePath = app('livewire')->getUpdateUri();

        return $this->withHeaders(['X-Livewire' => '1'])->postJson($this->tenantUrl($slug, $updatePath), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.email' => $email, 'data.password' => $password] + ($code === null ? [] : ['data.code' => $code]),
                'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
            ]],
        ]);
    }

    protected function assertLoggedIn(TestResponse $response, int $userId, string $message = ''): void
    {
        $response->assertOk();
        $this->assertNotEmpty($response->json('components.0.effects.redirect'), "Login did not redirect. {$message}");
        $this->assertTrue(Auth::check(), $message);
        $this->assertSame($userId, Auth::id(), $message);
    }

    protected function assertLoginRefused(TestResponse $response, string $message = ''): void
    {
        $response->assertOk(); // Livewire answers with the form and its validation error
        $this->assertNull($response->json('components.0.effects.redirect'), "Login redirected. {$message}");
        $this->assertFalse(Auth::check(), $message);
    }

    /** Runs a Livewire test of a panel page as the user, inside the tenant transaction a request would have. */
    protected function onPanel(array $tenant, int $userId, \Closure $test): mixed
    {
        return $this->asUser($tenant, $userId, function (User $user) use ($test) {
            $this->actingAs($user);
            Filament::setCurrentPanel('admin');

            return $test();
        });
    }

    /** The HTTP status of a GET of the page for the user, in a fresh session (Q-100). */
    protected function statusFor(array $tenant, int $userId, string $path): int
    {
        session()->invalidate();
        Auth::forgetGuards();

        return $this->withSession([Auth::guard('web')->getName() => $userId])
            ->get($this->tenantUrl($tenant['slug'], $path))
            ->getStatusCode();
    }

    /** The page as the user sees it in a fresh session (Q-100), as text with whitespace collapsed. */
    protected function pageText(array $tenant, int $userId, string $path): string
    {
        session()->invalidate();
        Auth::forgetGuards();
        $response = $this->withSession([Auth::guard('web')->getName() => $userId])
            ->get($this->tenantUrl($tenant['slug'], $path))
            ->assertOk();

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $response->getContent()))));
    }

    /**
     * The title and body text of every Filament notification sent so far in this request, read the
     * way Filament's own assertNotified reads them.
     *
     * @return list<string>
     */
    protected function notificationTexts(): array
    {
        app(NotificationMailbox::class)->flush();
        $component = new Notifications;
        $component->mount();
        $component->pullNotifications();

        return $component->notifications
            ->map(fn (Notification $n) => trim(strip_tags(($n->getTitle() ?? '').' '.($n->getBody() ?? ''))))
            ->values()
            ->all();
    }

    /** The 8-character enrolment codes (EnrolmentCodes::ALPHABET) in a text. */
    protected static function enrolmentCodesIn(string $text): array
    {
        preg_match_all('/(?<![A-Za-z0-9])[ABCDEFGHJKMNPQRSTVWXYZ23456789]{8}(?![A-Za-z0-9])/', $text, $m);

        return array_values(array_unique($m[0]));
    }
}
