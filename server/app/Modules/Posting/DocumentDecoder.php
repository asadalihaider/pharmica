<?php

namespace App\Modules\Posting;

use App\Modules\Posting\Exceptions\UndecodableDocument;
use Opis\JsonSchema\Validator;

/**
 * Decodes the exact document bytes (envelope.md section 2) and validates the body against
 * the schema for its doc_type and schema_version. Bytes that are not UTF-8 JSON, an
 * envelope that does not match, an unknown version, or valid JSON that fails the body
 * schema are all UNDECODABLE (TXN-1, flags.md section 2).
 *
 * Every past version keeps its decoder (TXN-4): add a schema file per version, never edit one
 * once a device has shipped. Dates fall in years 2000 to 2100 (envelope.md, Q-043).
 */
final class DocumentDecoder
{
    /** doc_type => schema_version => schema file under resources/contracts. */
    private const BODY_SCHEMAS = [
        'sale' => [1 => 'sale.v1.schema.json', 2 => 'sale.v2.schema.json', 3 => 'sale.v3.schema.json'],
        'payout' => [1 => 'payout.v1.schema.json'],
        'shift_close' => [1 => 'shift_close.v1.schema.json', 2 => 'shift_close.v2.schema.json', 3 => 'shift_close.v3.schema.json', 4 => 'shift_close.v4.schema.json'],
        'khata_payment' => [1 => 'khata_payment.v1.schema.json'],
        'return' => [1 => 'return.v1.schema.json'],
        'sale_void' => [1 => 'sale_void.v1.schema.json'],
        'sale_cancel' => [1 => 'sale_cancel.v1.schema.json'],
    ];

    private const ENVELOPE = <<<'JSON'
        {
            "type": "object",
            "required": ["doc_id", "doc_type", "schema_version", "install_epoch", "device_sequence", "receipt_number",
                         "captured_offline", "occurred_at", "business_date", "shift_id", "body"],
            "properties": {
                "doc_id": { "type": "string", "pattern": "^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$" },
                "doc_type": { "enum": ["sale", "payout", "shift_close", "khata_payment", "return", "sale_void", "sale_cancel"] },
                "schema_version": { "type": "integer", "minimum": 1 },
                "install_epoch": { "type": "integer", "minimum": 1 },
                "device_sequence": { "type": "integer", "minimum": 1 },
                "receipt_number": { "type": "string" },
                "captured_offline": { "type": "boolean" },
                "occurred_at": { "type": "string", "format": "date-time", "pattern": "^(20[0-9]{2}|2100)-[0-9]{2}-[0-9]{2}[Tt][0-9]{2}:[0-9]{2}:[0-9]{2}(\\.[0-9]+)?([Zz]|[+-][0-9]{2}:[0-9]{2})$" },
                "business_date": { "type": "string", "format": "date", "pattern": "^(20[0-9]{2}|2100)-[0-9]{2}-[0-9]{2}$" },
                "shift_id": { "type": "string", "pattern": "^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$" },
                "body": { "type": "object" }
            }
        }
        JSON;

    /** @throws UndecodableDocument */
    public function decode(string $bytes): object
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            throw new UndecodableDocument('not UTF-8');
        }

        try {
            // Integers beyond 64 bits stay strings and fail the schema's integer types.
            $document = json_decode($bytes, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new UndecodableDocument('not JSON: '.$e->getMessage());
        }

        if (! is_object($document) || ! $this->valid($document, self::ENVELOPE)) {
            throw new UndecodableDocument('envelope does not match envelope.md');
        }

        $file = self::BODY_SCHEMAS[$document->doc_type][$document->schema_version] ?? null;

        if ($file === null) {
            throw new UndecodableDocument("no decoder for {$document->doc_type} schema_version {$document->schema_version}");
        }

        if (! $this->valid($document->body, file_get_contents(resource_path("contracts/{$file}")))) {
            throw new UndecodableDocument("body fails {$file}");
        }

        return $document;
    }

    private function valid(mixed $data, string $schema): bool
    {
        return (new Validator)->validate($data, $schema)->isValid();
    }
}
