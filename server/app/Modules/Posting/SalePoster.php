<?php

namespace App\Modules\Posting;

use App\Modules\Posting\Exceptions\UndecodableDocument;
use App\Modules\Stock\StockLedger;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * Posts one inbox row inside the caller's transaction (TXN-1, TXN-5; envelope.md section 6).
 * A decodable sale always posts, possibly with flags: unknown products and provisional items
 * move stock against the suspense product, and an unknown customer maps to the tenant's
 * suspense customer. Only undecodable bytes or a mismatched clear-text envelope go to review.
 */
final class SalePoster
{
    /** The clear-text transport fields that must match the decoded envelope (Q-003). */
    private const CLEAR_TEXT = ['doc_id', 'doc_type', 'schema_version', 'install_epoch', 'device_sequence'];

    public function __construct(
        private readonly DocumentDecoder $decoder,
        private readonly StockLedger $ledger,
    ) {}

    /**
     * @param  object  $row  the inbox row (tenancy columns, id, clear-text fields, raw bytes as hex)
     * @param  array{missing_from: int, missing_to: int}|null  $gap  a sequence gap posted past (Q-035)
     * @return string the new document_postings status
     */
    public function post(Connection $db, object $row, ?array $gap): string
    {
        try {
            $document = $this->decoder->decode(hex2bin($row->raw_hex));
        } catch (UndecodableDocument) {
            return $this->review($db, $row, 'UNDECODABLE');
        }

        foreach (self::CLEAR_TEXT as $field) {
            if ((string) $document->{$field} !== (string) $row->{$field}) {
                return $this->review($db, $row, 'ENVELOPE_MISMATCH');
            }
        }

        $documentRow = $db->selectOne(
            "insert into documents (tenant_id, legal_entity_id, branch_id, doc_type, source, inbox_id, occurred_at, business_date, posted_at)
             values (?, ?, ?, ?, 'device', ?, ?, ?, now())
             returning id, occurred_at, business_date, posted_at",
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $document->doc_type, $row->id, self::utc($document->occurred_at), $document->business_date],
        );

        $flags = [];

        if ($gap !== null) {
            $flags[] = [null, 'SEQUENCE_GAP', $gap];
        }

        $customer = $document->body->customer ?? null;
        if ($customer !== null && $customer->kind === 'existing' && ! $this->exists($db, 'customers', (int) $customer->customer_id)) {
            $suspense = $this->suspenseCustomer($db, $row);
            $flags[] = [null, 'UNKNOWN_CUSTOMER', ['customer_id' => (int) $customer->customer_id, 'suspense_customer_id' => $suspense]];
        }

        $movements = [];
        foreach ($document->body->lines as $line) {
            $productId = $this->productFor($db, $line, $flags);
            $movements[] = [
                'product_id' => $productId,
                'batch_id' => $this->batchFor($db, $row, $line, $productId),
                'stock_state' => 'saleable',
                'quantity_base_units' => -(int) $line->quantity_base_units,
                'source_line_id' => $line->line_id,
            ];
        }

        foreach ($flags as [$lineId, $code, $details]) {
            $db->insert(
                'insert into document_flags (tenant_id, legal_entity_id, branch_id, document_id, line_id, code, details)
                 values (?, ?, ?, ?, ?, ?, ?::jsonb)',
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $lineId, $code, json_encode($details)],
            );
        }

        $this->ledger->record($db, $row, $documentRow, $movements);

        $status = $flags === [] ? 'posted' : 'posted_flagged';
        $db->update(
            'update document_postings set status = ?, attempts = attempts + 1, posted_at = ? where inbox_id = ?',
            [$status, $documentRow->posted_at, $row->id],
        );

        return $status;
    }

    /**
     * A known product posts as itself. An unknown product posts against the suspense product
     * with UNKNOWN_PRODUCT (TXN-1). A provisional item posts against the suspense product with
     * no flag until the CAT slice; its client_uuid and scan code or name stay traceable through
     * source_line_id and the inbox's raw bytes (Q-038, Q-040).
     *
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags
     */
    private function productFor(Connection $db, object $line, array &$flags): int
    {
        if ($line->item->kind === 'product') {
            $productId = (int) $line->item->product_id;

            if ($this->exists($db, 'products', $productId)) {
                return $productId;
            }

            $flags[] = [$line->line_id, 'UNKNOWN_PRODUCT', ['product_id' => $productId]];
        }

        return $db->selectOne('select id from products where is_suspense')->id;
    }

    /**
     * Gets or creates the tenant's suspense customer inside the posting transaction, with the
     * legal entity and branch of the document being posted. Concurrent postings create exactly
     * one: the insert waits on the per-tenant partial unique index (Q-046).
     */
    private function suspenseCustomer(Connection $db, object $row): int
    {
        $db->insert(
            "insert into customers (tenant_id, legal_entity_id, branch_id, name, credit_limit_paisa, is_suspense)
             values (?, ?, ?, 'Suspense customer', 0, true)
             on conflict (tenant_id) where is_suspense do nothing",
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id],
        );

        return $db->selectOne('select id from customers where is_suspense')->id;
    }

    /** The batch is recorded only when the line names this branch's batch of the same product. */
    private function batchFor(Connection $db, object $row, object $line, int $productId): ?int
    {
        $batchId = $line->batch->batch_id ?? null;

        if ($batchId === null) {
            return null;
        }

        $batch = $db->selectOne(
            'select id from batches where id = ? and product_id = ? and branch_id = ?',
            [(int) $batchId, $productId, $row->branch_id],
        );

        return $batch?->id;
    }

    /**
     * The instant the device recorded, in UTC. RFC 3339 allows offsets up to ±23:59, wider
     * than PostgreSQL accepts, so the offset is applied here rather than by the database.
     */
    private static function utc(string $occurredAt): string
    {
        return (new DateTimeImmutable($occurredAt))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function exists(Connection $db, string $table, int $id): bool
    {
        return $db->selectOne("select exists (select 1 from {$table} where id = ?) as e", [$id])->e;
    }

    private function review(Connection $db, object $row, string $reason): string
    {
        $db->update(
            "update document_postings set status = 'review', review_reason = ?, attempts = attempts + 1 where inbox_id = ?",
            [$reason, $row->id],
        );

        return 'review';
    }
}
