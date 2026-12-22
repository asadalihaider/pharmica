<?php

namespace App\Modules\Catalog\Data;

final readonly class ClassificationResult
{
    public function __construct(
        public int $classified,
        public int $unchanged,
        public int $blank,
    ) {}
}
