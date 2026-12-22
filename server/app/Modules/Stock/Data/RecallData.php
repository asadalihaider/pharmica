<?php

namespace App\Modules\Stock\Data;

/**
 * A recall notice for one medicine (RX-5, Q-222): the batch numbers it names, who issued it and
 * when, and why.
 */
final readonly class RecallData
{
    /**
     * @param  list<string>  $numbers  as printed; compared without regard to capitals or outer spaces
     * @param  string  $issuedBy  drap, manufacturer, distributor or other
     * @param  string  $issuedOn  YYYY-MM-DD
     */
    public function __construct(
        public int $productId,
        public array $numbers,
        public string $issuedBy,
        public string $issuedOn,
        public string $reason,
        public ?string $reference = null,
    ) {}
}
