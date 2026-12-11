<?php

namespace App\Modules\Sync;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;

/**
 * Stage 1 (envelope.md section 4; TXN-1, TXN-2): check the device signature, append the
 * exact bytes to the insert-only inbox and acknowledge. A signature that does not verify is
 * rejected here (malformed items were already rejected by TransportSchema); undecodable bytes are stored and acknowledged, and stage 2 sends them
 * to review. Each acknowledged document gets a pending document_postings row (Q-011).
 */
final class Inbox
{
    /**
     * @param  object  $item  a DocumentItem that passed TransportSchema::itemValid
     * @return array{doc_id: string, status: string, ack?: array<string, mixed>}
     */
    public function receive(Connection $db, TenantContext $device, object $item): array
    {
        // TransportSchema::itemValid has already checked that bytes and signature decode.
        $bytes = (string) Base64Url::decode($item->bytes);
        $signature = Base64Url::decode($item->signature);

        if (! $this->verified($db, $device, (int) $item->install_epoch, $bytes, $signature)) {
            return ['doc_id' => $item->doc_id, 'status' => 'rejected_signature'];
        }

        $sha256 = hash('sha256', $bytes);

        $stored = $db->selectOne(
            "insert into inbox (tenant_id, legal_entity_id, branch_id, device_id, doc_id, doc_type, schema_version,
                                install_epoch, device_sequence, raw_bytes, signature, sha256)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'))
             on conflict (tenant_id, device_id, doc_id) do nothing
             returning id, received_at",
            [
                $device->tenantId, $device->legalEntityId, $device->branchId, $device->deviceId, $item->doc_id,
                $item->doc_type, $item->schema_version, $item->install_epoch, $item->device_sequence,
                bin2hex($bytes), bin2hex($signature), $sha256,
            ],
        );

        if ($stored !== null) {
            $db->insert(
                "insert into document_postings (tenant_id, legal_entity_id, branch_id, inbox_id, status)
                 values (?, ?, ?, ?, 'pending')",
                [$device->tenantId, $device->legalEntityId, $device->branchId, $stored->id],
            );

            return ['doc_id' => $item->doc_id, 'status' => 'acknowledged', 'ack' => $this->ack($item->doc_id, $sha256, $stored)];
        }

        $existing = $db->selectOne(
            "select id, received_at, encode(sha256, 'hex') as sha256 from inbox where device_id = ? and doc_id = ?",
            [$device->deviceId, $item->doc_id],
        );

        // Same ID and hash: the original acknowledgement (TXN-2, Q-010).
        if (hash_equals($existing->sha256, $sha256)) {
            return ['doc_id' => $item->doc_id, 'status' => 'duplicate', 'ack' => $this->ack($item->doc_id, $sha256, $existing)];
        }

        // Same ID, different hash: a logged conflict; the original row is unchanged (TXN-2, Q-012).
        $db->insert(
            "insert into sync_conflicts (tenant_id, legal_entity_id, branch_id, device_id, doc_id, existing_sha256, new_sha256, new_raw_bytes)
             values (?, ?, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'))",
            [
                $device->tenantId, $device->legalEntityId, $device->branchId, $device->deviceId, $item->doc_id,
                $existing->sha256, $sha256, bin2hex($bytes),
            ],
        );

        return ['doc_id' => $item->doc_id, 'status' => 'conflict'];
    }

    /**
     * Ed25519 over exactly the document bytes, against the key of the install epoch the
     * document names: documents signed under an earlier epoch still verify after a
     * restore re-send (core-tables.md device_epochs).
     */
    private function verified(Connection $db, TenantContext $device, int $installEpoch, string $bytes, ?string $signature): bool
    {
        if ($signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        $key = $db->selectOne(
            "select encode(public_key, 'hex') as k from device_epochs where device_id = ? and install_epoch = ?",
            [$device->deviceId, $installEpoch],
        );

        return $key !== null && sodium_crypto_sign_verify_detached($signature, $bytes, hex2bin($key->k));
    }

    /** @return array{doc_id: string, sha256: string, inbox_id: int, received_at: string, server_epoch: int} */
    private function ack(string $docId, string $sha256, object $row): array
    {
        return [
            'doc_id' => $docId,
            'sha256' => $sha256,
            'inbox_id' => (int) $row->id,
            'received_at' => ServerMeta::time(Carbon::parse($row->received_at)),
            'server_epoch' => ServerMeta::epoch(),
        ];
    }
}
