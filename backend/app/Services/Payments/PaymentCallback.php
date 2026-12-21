<?php

namespace App\Services\Payments;

/** Résultat vérifié d'un paiement notifié par le fournisseur. */
class PaymentCallback
{
    public function __construct(
        public readonly string $orderToken,
        public readonly string $status,          // 'paid' | 'failed'
        public readonly ?string $reference = null,
    ) {
    }
}
