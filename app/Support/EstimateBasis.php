<?php

namespace App\Support;

/** What an estimate's lines are priced on (App\Services\EstimatePricing). */
final class EstimateBasis
{
    public function __construct(
        public readonly ?int $customerId,
        public readonly ?string $boxType,
        public readonly ?string $boxSize,
        /** The estimate date: it chooses the tariffs. */
        public readonly string $date,
        public readonly string $currency,
        /** USD to the estimate currency. */
        public readonly float $exchangeRate = 1.0,
        public readonly bool $taxApplicable = true,
    ) {
    }

    /** From a tariff's currency to the estimate's, or null when there is no rate between them. */
    public function factor(?string $tariffCurrency): ?float
    {
        $from = strtoupper($tariffCurrency ?: 'USD');

        return match (true) {
            $from === $this->currency => 1.0,
            $from === 'USD'           => $this->exchangeRate,
            default                   => null,
        };
    }
}
