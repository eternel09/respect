<?php

namespace App\Services\Payments;

use App\Models\TicketOrder;
use Illuminate\Support\Str;

/**
 * Passerelle de TEST : simule un agrégateur à page de paiement hébergée.
 * L'acheteur est envoyé sur /paiement/test/{jeton}, où il choisit « payer »
 * ou « refuser » ; le résultat revient comme le ferait la notification d'un
 * vrai fournisseur. Sert à tester tout le parcours d'achat en ligne avant
 * d'avoir un compte marchand.
 *
 * Activée seulement si PAYMENT_SANDBOX=true : jamais par erreur en
 * production (sinon n'importe qui obtiendrait des billets gratuits).
 */
class SandboxGateway implements PaymentGateway, HostedCheckout
{
    public function key(): string
    {
        return 'sandbox';
    }

    public function holdMinutes(): ?int
    {
        return (int) config('payments.hold_minutes', 30);
    }

    public function initiate(TicketOrder $order): PaymentResult
    {
        return new PaymentResult(
            provider: $this->key(),
            status: 'pending',
            instructions: 'Finalisez le paiement pour recevoir vos billets.',
            redirectUrl: $this->checkoutUrl($order),
            reference: 'SBX-' . strtoupper(Str::random(10)),
        );
    }

    public function checkoutUrl(TicketOrder $order): ?string
    {
        return '/paiement/test/' . $order->token;
    }
}
