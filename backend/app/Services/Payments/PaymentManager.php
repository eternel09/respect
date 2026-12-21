<?php

namespace App\Services\Payments;

use InvalidArgumentException;

/**
 * Fabrique de passerelles : résout le driver configuré (config/payments.php).
 * Le code métier demande une PaymentGateway au manager sans connaître le
 * fournisseur concret.
 */
class PaymentManager
{
    /** Passerelle par défaut (config payments.default). */
    public function gateway(?string $name = null): PaymentGateway
    {
        $name ??= (string) config('payments.default', 'manual');

        // Le mode test ne s'active jamais par la seule valeur PAYMENT_GATEWAY :
        // sans PAYMENT_SANDBOX=true, on retombe sur la validation manuelle.
        if ($name === 'sandbox' && ! $this->sandboxEnabled()) {
            $name = 'manual';
        }

        $class = config("payments.drivers.{$name}");

        if (! $class || ! class_exists($class)) {
            throw new InvalidArgumentException("Passerelle de paiement inconnue : {$name}.");
        }

        return app($class);
    }

    /** Passerelle d'une commande existante (celle qui l'a initiée), si elle existe encore. */
    public function forProvider(?string $provider): ?PaymentGateway
    {
        if (! $provider || ! config("payments.drivers.{$provider}")) {
            return null;
        }
        if ($provider === 'sandbox' && ! $this->sandboxEnabled()) {
            return null;
        }

        return $this->gateway($provider);
    }

    public function sandboxEnabled(): bool
    {
        return (bool) config('payments.sandbox.enabled', false);
    }
}
