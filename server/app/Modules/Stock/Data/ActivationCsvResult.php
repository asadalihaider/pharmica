<?php

namespace App\Modules\Stock\Data;

/** The outcome of a store activation CSV (STK-7, Q-113, Q-114). */
final class ActivationCsvResult
{
    /**
     * @param  array<int, string>  $rejected  line number in the file (header = 1) => reason
     */
    public function __construct(
        public readonly int $activated,
        public readonly array $rejected,
    ) {}
}
