<?php

namespace App\Payment;

/** Page de paiement créée chez le prestataire. */
final readonly class CheckoutSession
{
    public function __construct(
        public string $id,
        public string $url,
    ) {
    }
}
