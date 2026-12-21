<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Passerelle de paiement par défaut
    |--------------------------------------------------------------------------
    | Couche générique : le code métier ne connaît que l'interface
    | App\Services\Payments\PaymentGateway. On branche un vrai agrégateur
    | (Mobile Money : FlexPay, MaxiCash, CinetPay… ou carte) en ajoutant un
    | driver ici, sans toucher aux contrôleurs.
    |   manual  : réservation, l'organisateur valide le paiement à la main.
    |   sandbox : paiement en ligne SIMULÉ (tests) — exige PAYMENT_SANDBOX=true.
    */

    'default' => env('PAYMENT_GATEWAY', 'manual'),

    'drivers' => [
        'manual'  => \App\Services\Payments\ManualGateway::class,
        'sandbox' => \App\Services\Payments\SandboxGateway::class,
        // 'flexpay'  => \App\Services\Payments\FlexPayGateway::class,
        // 'cinetpay' => \App\Services\Payments\CinetPayGateway::class,
    ],

    // Mode test : à n'activer qu'en recette, jamais en production réelle.
    'sandbox' => [
        'enabled' => (bool) env('PAYMENT_SANDBOX', false),
    ],

    // Durée de réservation des places d'une commande payable en ligne, en
    // attendant le paiement (au-delà : commande annulée, places libérées).
    'hold_minutes' => (int) env('PAYMENT_HOLD_MINUTES', 30),

];
