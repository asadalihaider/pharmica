<?php

namespace Tests\Support;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Builds, signs and sends sale documents the way a device does (envelope.md):
 * the document bytes are JSON as the "device" serialised them, signed with the
 * device epoch's Ed25519 key, and sent with the clear-text key fields.
 */
trait SalesFixtures
{
    /**
     * A catalog product with one pack. It is linked to a medicine concept unless $linked is false,
     * so its sale lines are not flagged UNLINKED_PRODUCT (CAT-3, slice 18).
     *
     * @return array{product_id: int, pack_id: int}
     */
    protected function makeProduct(string $name = 'Panadol 500mg', int $packUnits = 10, int $mrpPaisa = 1000, bool $linked = true): array
    {
        $db = $this->fixture();
        $conceptId = $linked
            ? $db->selectOne("insert into concepts (ingredients, strength, form) values ('fixture', '1', 'tablet') returning id")->id
            : null;
        $productId = $db->selectOne(
            "insert into products (brand_name, manufacturer, concept_id) values (?, 'GSK', ?) returning id",
            [$name, $conceptId],
        )->id;
        $packId = $db->selectOne(
            'insert into packs (product_id, pack_units, conversion_version, reference_mrp_paisa) values (?, ?, 1, ?) returning id',
            [$productId, $packUnits, $mrpPaisa],
        )->id;

        return ['product_id' => $productId, 'pack_id' => $packId];
    }

    /**
     * Activates a product in the tenant's branch with a trade price for one pack (STK-7), so its sale
     * lines have a cost and are not flagged NO_COST (Q-101, Q-103).
     */
    protected function activateProduct(array $tenant, array $product, int $tradePricePaisa = 800): void
    {
        $this->fixture()->insert(
            'insert into tenant_products (tenant_id, legal_entity_id, branch_id, product_id, activated_at, trade_price_paisa, trade_price_units)
             select ?, ?, ?, product_id, now(), ?, pack_units from packs where id = ?',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $tradePricePaisa, $product['pack_id']],
        );
    }

    protected function makeBatch(array $tenant, int $productId, string $number = 'B-001'): int
    {
        return $this->fixture()->selectOne(
            "insert into batches (tenant_id, legal_entity_id, branch_id, product_id, number, expiry, printed_mrp_paisa)
             values (?, ?, ?, ?, ?, '2028-01-31', 1000) returning id",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $productId, $number],
        )->id;
    }

    protected function makeCustomer(array $tenant, string $name = 'Bilal'): int
    {
        return $this->fixture()->selectOne(
            'insert into customers (tenant_id, legal_entity_id, branch_id, name, credit_limit_paisa) values (?, ?, ?, ?, 0) returning id',
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $name],
        )->id;
    }

    /** Registers a further install epoch for a device, with its own key and token (SYN-3). */
    protected function addEpoch(array $tenant, array $device, int $epoch): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $this->fixture()->insert(
            "insert into device_epochs (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, public_key)
             values (?, ?, ?, ?, ?, decode(?, 'hex'))",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $device['device_id'], $epoch, bin2hex(sodium_crypto_sign_publickey($keypair))],
        );
        $token = $tenant['tenant_id'].'.'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->fixture()->insert(
            "insert into device_tokens (tenant_id, legal_entity_id, branch_id, device_id, install_epoch, token_hash)
             values (?, ?, ?, ?, ?, decode(?, 'hex'))",
            [$tenant['tenant_id'], $tenant['legal_entity_id'], $tenant['branch_id'], $device['device_id'], $epoch, hash('sha256', $token)],
        );

        return ['device_id' => $device['device_id'], 'token' => $token, 'secret_key' => sodium_crypto_sign_secretkey($keypair), 'install_epoch' => $epoch];
    }

    protected function saleLine(int $productId, int $packId, int $quantity, array $overrides = []): array
    {
        return array_replace([
            'line_id' => (string) Str::uuid7(),
            'item' => ['kind' => 'product', 'product_id' => $productId, 'pack_id' => $packId, 'conversion_version' => 1],
            'quantity_base_units' => $quantity,
            'pack_units' => 10,
            'pack_mrp_paisa' => 1000,
            'pack_price_paisa' => 1000,
            'line_amount_paisa' => $quantity * 100,
            'discount_paisa' => 0,
            'batch_source' => 'unconfirmed',
            'tax_treatment' => ['profile' => 'unregistered_retailer', 'output_tax_paisa' => 0],
            // What an unclassified product needs, so no CAPTURE_INCOMPLETE (RX-1, Q-055, slice 22b).
            'rx' => ['capture_level' => 'acknowledgement', 'acknowledged' => true],
        ], $overrides);
    }

    /** A sale envelope (envelope.md section 2) with the given lines. */
    protected function sale(array $device, int $sequence, array $lines, array $envelope = [], array $body = []): array
    {
        $total = array_sum(array_map(fn ($l) => $l['line_amount_paisa'] - $l['discount_paisa'], $lines));

        return array_replace([
            'doc_id' => (string) Str::uuid7(),
            'doc_type' => 'sale',
            'schema_version' => 1,
            'install_epoch' => $device['install_epoch'],
            'device_sequence' => $sequence,
            'receipt_number' => sprintf('B1-W1-E%d-%06d', $device['install_epoch'], $sequence),
            'captured_offline' => false,
            'occurred_at' => '2026-12-10T14:32:05+05:00',
            'business_date' => '2026-12-10',
            'shift_id' => (string) Str::uuid7(),
            'body' => array_replace([
                'cashier_user_id' => 1,
                'lines' => $lines,
                // Tenders add up to the total, so no TENDER_MISMATCH (Q-068); a zero total has none.
                'tenders' => $total > 0 ? [['method' => 'cash', 'amount_paisa' => $total]] : [],
                'cash_rounding_paisa' => 0,
                'total_paisa' => $total,
            ], $body),
        ], $envelope);
    }

    /** Any device document (envelope.md section 2) with the given doc_type and body. */
    protected function deviceDocument(array $device, int $sequence, string $docType, array $body, array $envelope = []): array
    {
        return array_replace([
            'doc_id' => (string) Str::uuid7(),
            'doc_type' => $docType,
            'schema_version' => 1,
            'install_epoch' => $device['install_epoch'],
            'device_sequence' => $sequence,
            'receipt_number' => sprintf('B1-W1-E%d-%06d', $device['install_epoch'], $sequence),
            'captured_offline' => false,
            'occurred_at' => '2026-12-10T14:32:05+05:00',
            'business_date' => '2026-12-10',
            'shift_id' => (string) Str::uuid7(),
            'body' => $body,
        ], $envelope);
    }

    /** A pay-out document (payout.schema.json, Q-063). */
    protected function payout(array $device, int $sequence, array $body = [], array $envelope = []): array
    {
        return $this->deviceDocument($device, $sequence, 'payout', array_replace([
            'cashier_user_id' => 1,
            'amount_paisa' => 2500,
            'reason' => 'expense',
        ], $body), $envelope);
    }

    /** A khata payment document (khata_payment.schema.json, Q-158): cash unless a tender is given. */
    protected function khataPayment(array $device, int $sequence, int $customerId, int $amountPaisa, array $tender = ['method' => 'cash'], array $envelope = []): array
    {
        return $this->deviceDocument($device, $sequence, 'khata_payment', [
            'cashier_user_id' => 1,
            'customer_id' => $customerId,
            'amount_paisa' => $amountPaisa,
            'tender' => $tender,
        ], $envelope);
    }

    /** A shift closing document (shift_close.schema.json, Q-064, Q-067). */
    protected function shiftClose(array $device, int $sequence, array $body = [], array $envelope = []): array
    {
        return $this->deviceDocument($device, $sequence, 'shift_close', array_replace([
            'cashier_user_id' => 1,
            'opened_at' => '2026-12-10T08:00:00+05:00',
            'opening_float_paisa' => 10000,
            'expected_cash_paisa' => 10300,
            'counted_cash_paisa' => 10300,
            'variance_paisa' => 0,
            'tender_totals' => [['method' => 'cash', 'amount_paisa' => 300]],
            'sale_count' => 1,
            'payout_total_paisa' => 0,
            'refund_total_paisa' => 0,
        ], $body), $envelope);
    }

    protected function bytesOf(array $document): string
    {
        return json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    protected static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * A transport item (sync-api.yaml DocumentItem). The clear-text fields come from the
     * document unless overridden; $bytes defaults to the document's JSON.
     */
    protected function item(array $device, array $document, ?string $bytes = null, array $clearText = [], ?string $signature = null): array
    {
        $bytes ??= $this->bytesOf($document);

        return array_replace([
            'doc_id' => $document['doc_id'] ?? (string) Str::uuid7(),
            'doc_type' => $document['doc_type'] ?? 'sale',
            'schema_version' => $document['schema_version'] ?? 1,
            'install_epoch' => $document['install_epoch'] ?? $device['install_epoch'],
            'device_sequence' => $document['device_sequence'] ?? 1,
            'bytes' => self::b64url($bytes),
            'signature' => $signature ?? self::b64url(sodium_crypto_sign_detached($bytes, $device['secret_key'])),
        ], $clearText);
    }

    /** @param list<array> $items */
    protected function send(array $device, array $items): TestResponse
    {
        return $this->withToken($device['token'])->postJson('/api/v1/sync/documents', ['documents' => $items]);
    }

    protected function sendSale(array $device, array $document): TestResponse
    {
        return $this->send($device, [$this->item($device, $document)]);
    }

    protected function postingOf(string $docId): ?object
    {
        return $this->fixture()->selectOne(
            'select p.status, p.review_reason, p.attempts, p.posted_at, i.id as inbox_id
             from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
             where i.doc_id = ?',
            [$docId],
        );
    }

    protected function documentOf(string $docId): ?object
    {
        return $this->fixture()->selectOne(
            'select d.* from documents d join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id where i.doc_id = ?',
            [$docId],
        );
    }

    /** @return list<string> flag codes on the document */
    protected function flagsOf(string $docId): array
    {
        return array_map(fn ($r) => $r->code, $this->fixture()->select(
            'select f.code from document_flags f
             join documents d on d.tenant_id = f.tenant_id and d.id = f.document_id
             join inbox i on i.tenant_id = d.tenant_id and i.id = d.inbox_id
             where i.doc_id = ? order by f.id',
            [$docId],
        ));
    }

    protected function balance(array $tenant, int $productId, string $state = 'saleable'): ?int
    {
        $row = $this->fixture()->selectOne(
            'select quantity_base_units as q from stock_balances where tenant_id = ? and branch_id = ? and product_id = ? and stock_state = ?',
            [$tenant['tenant_id'], $tenant['branch_id'], $productId, $state],
        );

        return $row === null ? null : (int) $row->q;
    }

    protected function suspenseProductId(): int
    {
        return $this->fixture()->selectOne('select id from products where is_suspense')->id;
    }
}
