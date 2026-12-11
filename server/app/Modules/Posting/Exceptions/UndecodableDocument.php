<?php

namespace App\Modules\Posting\Exceptions;

use RuntimeException;

/** The bytes cannot be decoded with any known decoder for their doc_type and schema_version (flags.md UNDECODABLE). */
final class UndecodableDocument extends RuntimeException {}
