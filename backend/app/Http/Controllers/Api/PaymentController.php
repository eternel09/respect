<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TicketOrder;
use App\Services\Payments\HandlesCallbacks;
use App\Services\Payments\PaymentManager;
use App\Services\TicketOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Retours de paiement en ligne.
 *  - callback : notification serveur à serveur d'un agrégateur (authentifiée
 *    par son driver) ;
 *  - sandbox  : résultat choisi sur la page de paiement de TEST (actif
 *    seulement avec PAYMENT_SANDBOX=true).
 */
class PaymentController extends Controller
{
    public function __construct(
        private readonly TicketOrderService $orders,
        private readonly PaymentManager $payments,
    ) {
    }

    /** Notification d'un fournisseur : le driver vérifie, on applique. */
    public function callback(string $provider, Request $request): JsonResponse
    {
        $gateway = $this->payments->forProvider($provider);
        abort_unless($gateway instanceof HandlesCallbacks, 404);

        $result = $gateway->handleCallback($request);
        abort_unless($result, 400, 'Notification invalide.');

        $order = TicketOrder::withoutGlobalScopes()->where('token', $result->orderToken)
            ->where('payment_provider', $provider)->first();
        abort_unless($order, 404, 'Commande introuvable.');

        $this->apply($order, $result->status, $result->reference);

        return response()->json(['ok' => true, 'status' => $order->fresh()->status]);
    }

    /** Page de paiement de test : informations de la commande à régler. */
    public function sandboxShow(string $token): JsonResponse
    {
        $order = $this->sandboxOrder($token);

        return response()->json([
            'reference'   => $order->reference,
            'status'      => $order->status,
            'total_cents' => $order->total_cents,
            'currency'    => $order->currency,
            'buyer_name'  => $order->buyer_name,
            'event'       => $order->occasion?->name,
            'expires_at'  => $order->expires_at?->toIso8601String(),
        ]);
    }

    /** Page de paiement de test : « payer » ou « refuser ». */
    public function sandboxComplete(string $token, Request $request): JsonResponse
    {
        $data = $request->validate(['outcome' => ['required', 'in:paid,failed']]);
        $order = $this->sandboxOrder($token);

        $this->apply($order, $data['outcome'], $order->payment_reference);

        return response()->json(['status' => $order->fresh()->status, 'token' => $order->token]);
    }

    private function sandboxOrder(string $token): TicketOrder
    {
        abort_unless($this->payments->sandboxEnabled(), 404);

        $order = TicketOrder::withoutGlobalScopes()->with('occasion')
            ->where('token', $token)->where('payment_provider', 'sandbox')->first();
        abort_unless($order, 404, 'Commande introuvable.');

        return $order;
    }

    /**
     * Applique un résultat de paiement. Payé → billets valables et livrés ;
     * échec → commande annulée, places libérées. Sans effet sur une commande
     * déjà réglée ou annulée (notifications répétées).
     */
    private function apply(TicketOrder $order, string $status, ?string $reference): void
    {
        if ($order->status !== 'pending') {
            if ($status === 'paid' && $order->status === 'cancelled') {
                // Paiement arrivé après l'expiration de la réservation : à
                // régulariser par l'organisateur (remboursement ou réactivation).
                Log::warning('Paiement reçu pour une commande annulée', ['order' => $order->reference, 'provider' => $order->payment_provider]);
            }
            return;
        }

        if ($status === 'paid') {
            try {
                $this->orders->markPaid($order, $order->payment_provider, $reference);
            } catch (ValidationException) {
                // Course avec l'expiration : déjà annulée entre-temps.
            }
        } else {
            $this->orders->cancel($order);
        }
    }
}
