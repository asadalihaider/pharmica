<?php

namespace App\Modules\Posting;

use App\Modules\Monitoring\DatabaseErrors;
use App\Modules\Returns\ReturnPoster;
use App\Modules\Returns\SaleReversalPoster;
use App\Modules\Stock\LockTimeout;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Stage 2 for one (device, install epoch): posts its pending documents one at a time in
 * device-sequence order, each in its own tenant transaction (TXN-1, TXN-5, Q-004), whatever
 * their doc_type: sales, pay-outs, shift closings and khata payments share one sequence (Q-063, Q-064, Q-158).
 *
 * A gap in the sequence is waited on until the timeout (Q-035), counted from the earliest
 * document waiting behind it; then the next document posts with SEQUENCE_GAP. A document
 * that fills a gap late posts when it arrives. A document under review does not stop the
 * stream. A return, void or cancellation depends on its original sale: until that sale posts it
 * is held, the stream moves on, and it posts out of order once the sale posts (Q-034, Q-162). A posting that fails is rolled back and the stream
 * stops there so order is kept; the sweeper retries it. Temporary failures (serialisation,
 * deadlock, lost connection) do not count. After 5 counted failures the document goes to
 * review as POSTING_FAILED and the stream moves on; a document later resolved from review
 * posts out of order (Q-042).
 *
 * Two different documents with the same (device, install epoch, sequence) both post, in inbox
 * order: the first normally, every later one with SEQUENCE_FORK naming the first; the first is
 * never changed (SYN-7, Q-080).
 */
final class DeviceStreamPoster
{
    use DetectsLostConnections;

    /** Counted (not temporary) failures before a document goes to review as POSTING_FAILED (Q-042). */
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly TenantTransaction $transaction,
        private readonly DatabaseManager $db,
        private readonly PostingRecorder $recorder,
        private readonly SalePoster $sales,
        private readonly PayoutPoster $payouts,
        private readonly ShiftClosePoster $closings,
        private readonly KhataPaymentPoster $khataPayments,
        private readonly ReturnPoster $returns,
        private readonly SaleReversalPoster $reversals,
    ) {}

    public function run(int $tenantId, int $deviceId, int $installEpoch): void
    {
        $context = new TenantContext(tenantId: $tenantId, role: 'device', deviceId: $deviceId, installEpoch: $installEpoch);

        while (true) {
            $current = null;

            try {
                $posted = $this->transaction->run($context, function () use ($tenantId, $deviceId, $installEpoch, &$current): bool {
                    return $this->postNext($tenantId, $deviceId, $installEpoch, $current);
                });
            } catch (Throwable $e) {
                // A temporary failure retries later without counting; order is kept (Q-042).
                if ($current === null || $this->temporary($e)) {
                    report($e);

                    return;
                }

                if (! $this->countFailure($context, $current, $e)) {
                    return;
                }

                continue; // sent to review: the device's later documents keep posting
            }

            if (! $posted) {
                return;
            }
        }
    }

    /**
     * Counts a failure that is not temporary. After MAX_ATTEMPTS the document goes to review
     * as POSTING_FAILED and the error is logged (Q-042).
     *
     * @return bool true when the document went to review
     */
    private function countFailure(TenantContext $context, int $inboxId, Throwable $e): bool
    {
        $attempts = $this->transaction->run($context, function () use ($inboxId): int {
            $db = $this->db->connection();
            $row = $db->selectOne(
                'update document_postings set attempts = attempts + 1 where inbox_id = ? returning attempts',
                [$inboxId],
            );

            if ($row->attempts >= self::MAX_ATTEMPTS) {
                $db->update(
                    "update document_postings set status = 'review', review_reason = 'POSTING_FAILED' where inbox_id = ?",
                    [$inboxId],
                );
            }

            return $row->attempts;
        });

        if ($attempts < self::MAX_ATTEMPTS) {
            report($e);

            return false;
        }

        $cause = DatabaseErrors::in($e);
        Log::error('Posting failed '.self::MAX_ATTEMPTS.' times; document sent to review as POSTING_FAILED (Q-042)', [
            'tenant_id' => $context->tenantId,
            'device_id' => $context->deviceId,
            'install_epoch' => $context->installEpoch,
            'inbox_id' => $inboxId,
            // Never the message of a database error: it can hold a patient's details (SAF-5).
            ...($cause === null ? ['exception' => $e] : DatabaseErrors::context($cause)),
        ]);

        return true;
    }

    /** Serialisation failures, deadlocks, lock timeouts and lost connections retry without counting (Q-042, Q-196). */
    private function temporary(Throwable $e): bool
    {
        if ($this->causedByLostConnection($e)) {
            return true;
        }

        $state = $e instanceof QueryException || $e instanceof PDOException
            ? (string) ($e->errorInfo[0] ?? $e->getCode())
            : '';

        return in_array($state, ['40001', '40P01', LockTimeout::SQLSTATE], true) || str_starts_with($state, '08');
    }

    /** @return bool false when there is nothing to post now */
    private function postNext(int $tenantId, int $deviceId, int $installEpoch, ?int &$current): bool
    {
        $db = $this->db->connection();

        // One poster per (device, epoch) at a time, so order holds across workers.
        $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["post:{$tenantId}:{$deviceId}:{$installEpoch}"]);
        LockTimeout::set($db); // STK-9, Q-196

        $postedThrough = (int) $db->selectOne(
            "select coalesce(max(i.device_sequence), 0) as s
             from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
             where i.device_id = ? and i.install_epoch = ? and p.status <> 'pending'",
            [$deviceId, $installEpoch],
        )->s;

        $next = $db->selectOne(
            "select i.id, i.tenant_id, i.legal_entity_id, i.branch_id, i.device_id, i.doc_id, i.doc_type, i.schema_version,
                    i.install_epoch, i.device_sequence, encode(signed_bytes(i.id), 'hex') as raw_hex
             from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
             where i.device_id = ? and i.install_epoch = ? and p.status = 'pending'
             order by i.device_sequence, i.id
             limit 1",
            [$deviceId, $installEpoch],
        );

        if ($next === null) {
            return false;
        }

        $gap = null;

        if ($next->device_sequence > $postedThrough + 1) {
            $waitingSince = $db->selectOne(
                "select min(i.received_at) as t
                 from inbox i join document_postings p on p.tenant_id = i.tenant_id and p.inbox_id = i.id
                 where i.device_id = ? and i.install_epoch = ? and p.status = 'pending'",
                [$deviceId, $installEpoch],
            )->t;

            $timeout = (int) config('sync.sequence_gap_timeout_seconds');

            if (Carbon::parse($waitingSince)->addSeconds($timeout)->isFuture()) {
                return false;
            }

            $gap = ['missing_from' => $postedThrough + 1, 'missing_to' => $next->device_sequence - 1];
        }

        $current = $next->id;
        $document = $this->recorder->decode($db, $next);

        // Each doc_type has its own poster; each creates its documents row (TXN-5, Q-063, Q-064).
        if ($document !== null) {
            $flags = [...$this->recorder->gapFlags($gap), ...$this->forkFlags($db, $next)];

            match ($document->doc_type) {
                'sale' => $this->sales->post($db, $next, $document, $flags),
                'payout' => $this->payouts->post($db, $next, $document, $flags),
                'shift_close' => $this->closings->post($db, $next, $document, $flags),
                'khata_payment' => $this->khataPayments->post($db, $next, $document, $flags),
                'return' => $this->returns->post($db, $next, $document, $flags),
                'sale_void', 'sale_cancel' => $this->reversals->post($db, $next, $document, $flags),
            };
        }

        return true;
    }

    /**
     * SEQUENCE_FORK when an earlier inbox row has the same (device, install epoch, sequence),
     * with details naming the first of them (Q-080).
     *
     * @return list<array{0: ?string, 1: string, 2: ?array}>
     */
    private function forkFlags(Connection $db, object $row): array
    {
        $first = $db->selectOne(
            'select id, doc_id from inbox
             where device_id = ? and install_epoch = ? and device_sequence = ? and id < ?
             order by id limit 1',
            [$row->device_id, $row->install_epoch, $row->device_sequence, $row->id],
        );

        return $first === null ? [] : [[null, 'SEQUENCE_FORK', ['other_doc_id' => $first->doc_id, 'other_inbox_id' => (int) $first->id]]];
    }
}
