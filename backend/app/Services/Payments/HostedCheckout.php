<?php

namespace App\Services\Payments;

use App\Models\TicketOrder;

/** Passerelle à page de paiement hébergée : l'acheteur peut reprendre son paiement. */
interface HostedCheckout
{
    /** Lien de la page de paiement de cette commande (absolu, ou relatif au site). */
    public function checkoutUrl(TicketOrder $order): ?string;
}
