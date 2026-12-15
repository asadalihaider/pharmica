<?php

namespace App\Modules\Posting;

use App\Modules\Posting\Exceptions\UndecodableDocument;
use App\Modules\Reports\BusinessDays;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * The steps every device document shares at stage 2, inside the caller's transaction
 * (TXN-1, TXN-5; envelope.md section 6): decode and check the clear-text envelope or send the
 * document to review, create its documents row, write its flags and set its posting status.
 * A document whose business date has closed in its branch is flagged LATE_DOCUMENT (ACC-5, Q-181).
 */
final class PostingRecorder
{
    /** The clear-text transport fields that must match the decoded envelope (Q-003). */
    private const CLEAR_TEXT = ['doc_id', 'doc_type', 'schema_version', 'install_epoch', 'device_sequence'];

    public function __construct(
        private readonly DocumentDecoder $decoder,
        private readonly BusinessDays $days,
    ) {}

    /**
     * The decoded document, or null when it went to review as UNDECODABLE or ENVELOPE_MISMATCH.
     *
     * @param  object  $row  the inbox row (tenancy columns, id, clear-text fields, raw bytes as hex)
     */
    public function decode(Connection $db, object $row): ?object
    {
        try {
            $document = $this->decoder->decode(hex2bin($row->raw_hex));
        } catch (UndecodableDocument) {
            $this->review($db, $row, 'UNDECODABLE');

            return null;
        }

        foreach (self::CLEAR_TEXT as $field) {
            if ((string) $document->{$field} !== (string) $row->{$field}) {
                $this->review($db, $row, 'ENVELOPE_MISMATCH');

                return null;
            }
        }

        return $document;
    }

    /**
     * Creates the device document's documents row (Q-025), with the customer of a sale or khata
     * payment (Q-158).
     *
     * @return object id, occurred_at, business_date, posted_at
     */
    public function createDocument(Connection $db, object $row, object $document, ?int $customerId = null): object
    {
        return $db->selectOne(
            "insert into documents (tenant_id, legal_entity_id, branch_id, doc_type, source, inbox_id, occurred_at, business_date, posted_at, customer_id)
             values (?, ?, ?, ?, 'device', ?, ?, ?, now(), ?)
             returning id, occurred_at, business_date, posted_at",
            [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $document->doc_type, $row->id, self::utc($document->occurred_at), $document->business_date, $customerId],
        );
    }

    /**
     * Writes the flags and the posting status.
     *
     * @param  list<array{0: ?string, 1: string, 2: ?array}>  $flags  line_id, code, details
     * @return string the new document_postings status
     */
    public function finish(Connection $db, object $row, object $documentRow, array $flags): string
    {
        $this->days->lockShared($db, (int) $row->tenant_id, (int) $row->branch_id);
        $closedAt = $this->days->closedAt($db, (int) $row->tenant_id, (int) $row->branch_id, (string) $documentRow->business_date);
        if ($closedAt !== null) {
            $flags[] = [null, 'LATE_DOCUMENT', ['closed_at' => $closedAt]];
        }

        foreach ($flags as [$lineId, $code, $details]) {
            $db->insert(
                'insert into document_flags (tenant_id, legal_entity_id, branch_id, document_id, line_id, code, details)
                 values (?, ?, ?, ?, ?, ?, ?::jsonb)',
                [$row->tenant_id, $row->legal_entity_id, $row->branch_id, $documentRow->id, $lineId, $code, json_encode($details)],
            );
        }

        $status = $flags === [] ? 'posted' : 'posted_flagged';
        $db->update(
            'update document_postings set status = ?, attempts = attempts + 1, posted_at = ? where inbox_id = ?',
            [$status, $documentRow->posted_at, $row->id],
        );

        return $status;
    }

    /**
     * The SEQUENCE_GAP flag for a gap posted past (Q-035), if any.
     *
     * @param  array{missing_from: int, missing_to: int}|null  $gap
     * @return list<array{0: ?string, 1: string, 2: ?array}>
     */
    public function gapFlags(?array $gap): array
    {
        return $gap === null ? [] : [[null, 'SEQUENCE_GAP', $gap]];
    }

    /**
     * The instant the device recorded, in UTC. RFC 3339 allows offsets up to ±23:59, wider
     * than PostgreSQL accepts, so the offset is applied here rather than by the database.
     */
    public static function utc(string $dateTime): string
    {
        return (new DateTimeImmutable($dateTime))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Holds a document that depends on a sale not yet posted: status held, with HELD_DEPENDENT
     * when that sale is under review (TXN-1, envelope.md, Q-162). It goes back to pending when the
     * sale posts (SaleBills).
     *
     * @return string the new document_postings status
     */
    public function hold(Connection $db, object $row, bool $dependsOnReview): string
    {
        $db->update(
            "update document_postings set status = 'held', review_reason = ?, attempts = attempts + 1 where inbox_id = ?",
            [$dependsOnReview ? 'HELD_DEPENDENT' : null, $row->id],
        );

        return 'held';
    }

    private function review(Connection $db, object $row, string $reason): void
    {
        $db->update(
            "update document_postings set status = 'review', review_reason = ?, attempts = attempts + 1 where inbox_id = ?",
            [$reason, $row->id],
        );
    }
}
