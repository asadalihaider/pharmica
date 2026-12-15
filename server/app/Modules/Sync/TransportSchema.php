<?php

namespace App\Modules\Sync;

use Opis\JsonSchema\Validator;

/**
 * The request body of POST /sync/documents (sync-api.yaml DocumentBatch and DocumentItem).
 * The batch shape is checked first; only a bad shape fails the whole request with 400.
 * Each item is then validated on its own: one that fails is rejected_malformed and the
 * rest of the batch is processed (Q-041, Q-044, Q-045). A journal_status outside its enum is a
 * bad batch shape (Q-077).
 */
final class TransportSchema
{
    /** The batch maximum (Q-045). */
    public const MAX_DOCUMENTS = 100;

    private const UUID = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';

    private const ITEM = <<<'JSON'
        {
            "type": "object",
            "additionalProperties": false,
            "required": ["doc_id", "doc_type", "schema_version", "install_epoch", "device_sequence", "bytes", "signature"],
            "properties": {
                "doc_id": { "type": "string", "pattern": "^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$" },
                "doc_type": { "type": "string", "enum": ["sale", "payout", "shift_close", "khata_payment", "return", "sale_void", "sale_cancel"] },
                "schema_version": { "type": "integer", "minimum": 1, "maximum": 2147483647 },
                "install_epoch": { "type": "integer", "minimum": 1, "maximum": 2147483647 },
                "device_sequence": { "type": "integer", "minimum": 1 },
                "bytes": { "type": "string", "pattern": "^[A-Za-z0-9_-]+$" },
                "signature": { "type": "string", "pattern": "^[A-Za-z0-9_-]+$" }
            }
        }
        JSON;

    /** RFC 3339 date-time with an offset (sync-api.yaml format: date-time). */
    private const DATE_TIME = '^[0-9]{4}-[0-9]{2}-[0-9]{2}[Tt][0-9]{2}:[0-9]{2}:[0-9]{2}(\\.[0-9]+)?([Zz]|[+-][0-9]{2}:[0-9]{2})$';

    /**
     * The batch: `documents` (its items) and, optionally, the device's `journal_status` and
     * `journal_status_since` (SYN-2, Q-077).
     *
     * @return object|null the decoded batch, or null when its shape is invalid
     */
    public static function batch(string $body): ?object
    {
        try {
            // Integers beyond 64 bits stay strings, so they fail the item's integer types.
            $data = json_decode($body, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }

        $shape = json_encode([
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['documents'],
            'properties' => [
                'documents' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_DOCUMENTS,
                    'items' => ['type' => 'object'],
                ],
                'journal_status' => ['type' => 'string', 'enum' => JournalStatus::STATUSES],
                'journal_status_since' => ['type' => 'string', 'pattern' => self::DATE_TIME],
            ],
        ]);

        return (new Validator)->validate($data, $shape)->isValid() ? $data : null;
    }

    /** Whether an item matches DocumentItem and its bytes and signature are valid base64url. */
    public static function itemValid(object $item): bool
    {
        return (new Validator)->validate($item, self::ITEM)->isValid()
            && Base64Url::decode($item->bytes) !== null
            && Base64Url::decode($item->signature) !== null;
    }

    /** The doc_id to echo for a malformed item: its own when it is a UUID, otherwise null (Q-045). */
    public static function echoedDocId(object $item): ?string
    {
        $docId = $item->doc_id ?? null;

        return is_string($docId) && preg_match('/'.self::UUID.'/', $docId) ? $docId : null;
    }
}
