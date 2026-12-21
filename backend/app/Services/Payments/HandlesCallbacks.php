<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;

/**
 * Passerelle qui notifie le résultat d'un paiement par un appel serveur à
 * serveur (webhook). L'implémentation DOIT authentifier l'appel (signature,
 * secret partagé, ou re-vérification auprès de l'API du fournisseur) avant
 * de renvoyer un résultat : la route est publique.
 */
interface HandlesCallbacks
{
    /** Résultat vérifié du paiement, ou null si l'appel est invalide / non authentifié. */
    public function handleCallback(Request $request): ?PaymentCallback;
}
