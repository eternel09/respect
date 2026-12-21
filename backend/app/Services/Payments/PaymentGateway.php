<?php

namespace App\Services\Payments;

use App\Models\TicketOrder;

/**
 * Contrat d'une passerelle de paiement. Un vrai agrégateur (Mobile Money,
 * carte…) implémente cette interface ; le reste de l'application ne dépend que
 * d'elle. Ajouter un fournisseur = une nouvelle classe + une entrée dans
 * config/payments.php, sans rien changer aux contrôleurs.
 *
 * Un agrégateur à page de paiement hébergée implémente en plus
 * HostedCheckout (lien « Payer » à reprendre) ; s'il notifie le résultat par
 * appel serveur à serveur, il implémente HandlesCallbacks
 * (route POST /api/public/payments/{provider}/callback).
 */
interface PaymentGateway
{
    /** Clé courte du fournisseur (ex. « manual », « cinetpay »). */
    public function key(): string;

    /** Démarre le paiement d'une commande et renvoie de quoi guider l'acheteur. */
    public function initiate(TicketOrder $order): PaymentResult;

    /**
     * Durée (minutes) pendant laquelle une commande en attente de paiement
     * garde ses places. Passé ce délai, elle est annulée et les places
     * reviennent en vente. Null = pas d'expiration (validation manuelle).
     */
    public function holdMinutes(): ?int;
}
