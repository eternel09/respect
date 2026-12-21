<?php

namespace App\Console\Commands;

use App\Services\TicketOrderService;
use Illuminate\Console\Command;

/**
 * Annule les commandes de billets en attente dont la réservation a expiré
 * (paiement en ligne jamais finalisé) et remet leurs places en vente.
 */
class ExpireTicketOrders extends Command
{
    protected $signature = 'tickets:expire-orders';

    protected $description = 'Annule les commandes de billets non payées dont la réservation a expiré';

    public function handle(TicketOrderService $orders): int
    {
        $n = $orders->expireStale();
        $this->info("{$n} commande(s) expirée(s) annulée(s).");

        return self::SUCCESS;
    }
}
