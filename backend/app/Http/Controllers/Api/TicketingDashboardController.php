<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Occasion;
use App\Models\Ticket;
use App\Models\TicketOrder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Billetterie autonome — tableau de bord de l'organisateur : chiffre
 * d'affaires, billets vendus, entrées contrôlées, évolution des ventes sur la
 * période, performance par événement et par catégorie, dernières commandes.
 *
 * Périmètre : les événements de l'organisation dont la billetterie est
 * active. Seules les commandes PAYÉES comptent dans les recettes et les
 * billets vendus ; les commandes en attente sont montrées à part.
 */
class TicketingDashboardController extends Controller
{
    private const PERIODS = [7, 30, 90, 365];

    public function index(Request $request): JsonResponse
    {
        $days = (int) $request->query('days', 30);
        if (! in_array($days, self::PERIODS, true)) {
            $days = 30;
        }

        $events = $this->ticketingEvents($request);
        $ids = $events->pluck('id')->all();

        $now = CarbonImmutable::now();
        $from = $now->subDays($days - 1)->startOfDay();
        $prevFrom = $from->subDays($days);

        // Commandes payées de toute la période + la précédente (comparaison).
        $paid = TicketOrder::whereIn('occasion_id', $ids)->where('status', 'paid')
            ->where('paid_at', '>=', $prevFrom)
            ->withCount(['tickets as sold_count' => fn ($q) => $q->whereIn('status', ['valid', 'used'])])
            ->get(['id', 'occasion_id', 'currency', 'total_cents', 'paid_at']);

        $current = $paid->filter(fn ($o) => $o->paid_at >= $from);
        $previous = $paid->filter(fn ($o) => $o->paid_at < $from);
        $currency = $this->mainCurrency($ids);

        return response()->json([
            'period'   => ['days' => $days, 'from' => $from->toDateString(), 'to' => $now->toDateString()],
            'currency' => $currency,
            'kpis'     => $this->kpis($ids, $current, $previous, $currency, $events),
            'series'   => $this->series($current, $from, $now, $days, $currency),
            'events'   => $this->eventRows($events),
            'categories' => $this->categories($ids),
            'recent_orders' => $this->recentOrders($ids),
        ]);
    }

    /** Liste des événements billetterie de l'organisation, avec leurs chiffres. */
    public function events(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->eventRows($this->ticketingEvents($request))]);
    }

    /** Événements de l'organisation dont la billetterie est active. */
    private function ticketingEvents(Request $request): Collection
    {
        return Occasion::query()
            ->when($request->user()->organization_id, fn ($q, $org) => $q->where('organization_id', $org))
            ->orderBy('date')
            ->get()
            ->filter(fn (Occasion $o) => $o->hasFeature('ticketing'))
            ->values();
    }

    /** Devise la plus vendue (les montants de devises différentes ne s'additionnent pas). */
    private function mainCurrency(array $ids): string
    {
        return TicketOrder::whereIn('occasion_id', $ids)->where('status', 'paid')
            ->selectRaw('currency, count(*) as n')->groupBy('currency')->orderByDesc('n')
            ->value('currency') ?? 'CDF';
    }

    private function kpis(array $ids, Collection $current, Collection $previous, string $currency, Collection $events): array
    {
        $inCur = fn (Collection $c) => $c->where('currency', $currency);
        $revenue = (int) $inCur($current)->sum('total_cents');
        $prevRevenue = (int) $inCur($previous)->sum('total_cents');
        $sold = (int) $current->sum('sold_count');
        $prevSold = (int) $previous->sum('sold_count');

        // Totaux « depuis le début » (toutes périodes).
        $allPaid = TicketOrder::whereIn('occasion_id', $ids)->where('status', 'paid');
        $soldAll = Ticket::whereIn('occasion_id', $ids)->whereIn('status', ['valid', 'used'])
            ->whereHas('order', fn ($q) => $q->where('status', 'paid'))->count();
        $checkedIn = Ticket::whereIn('occasion_id', $ids)->whereNotNull('checked_in_at')->count();
        $pending = TicketOrder::whereIn('occasion_id', $ids)->where('status', 'pending');

        return [
            'revenue'          => $revenue,
            'revenue_change'   => $this->change($revenue, $prevRevenue),
            'tickets_sold'     => $sold,
            'tickets_change'   => $this->change($sold, $prevSold),
            'orders'           => $current->count(),
            // Arrondi à l'unité monétaire (pas de centimes affichés).
            'average_basket'   => $inCur($current)->count() ? (int) round($revenue / $inCur($current)->count() / 100) * 100 : 0,
            'revenue_total'    => (int) (clone $allPaid)->where('currency', $currency)->sum('total_cents'),
            'tickets_total'    => $soldAll,
            'checked_in'       => $checkedIn,
            'checkin_rate'     => $soldAll ? round($checkedIn * 100 / $soldAll, 1) : null,
            'pending_orders'   => (clone $pending)->count(),
            'pending_amount'   => (int) (clone $pending)->where('currency', $currency)->sum('total_cents'),
            'events_upcoming'  => $events->filter(fn ($e) => ! $e->isExpired())->count(),
            'events_published' => $events->filter(fn ($e) => $e->isPublished() && ! $e->isExpired())->count(),
        ];
    }

    /** Variation en % par rapport à la période précédente (null si pas de base). */
    private function change(int $now, int $before): ?float
    {
        return $before > 0 ? round(($now - $before) * 100 / $before, 1) : null;
    }

    /**
     * Ventes par jour (période ≤ 90 j) ou par mois (365 j), buckets vides
     * compris pour un graphique continu.
     */
    private function series(Collection $orders, CarbonImmutable $from, CarbonImmutable $to, int $days, string $currency): array
    {
        $monthly = $days > 90;
        $key = fn ($d) => $monthly ? $d->format('Y-m') : $d->format('Y-m-d');

        $buckets = [];
        for ($d = $from; $d <= $to; $d = $monthly ? $d->addMonthNoOverflow()->startOfMonth() : $d->addDay()) {
            $buckets[$key($d)] = ['date' => $key($d), 'revenue' => 0, 'tickets' => 0, 'orders' => 0];
        }
        foreach ($orders as $o) {
            $k = $key(CarbonImmutable::instance($o->paid_at));
            if (! isset($buckets[$k])) {
                continue;
            }
            if ($o->currency === $currency) {
                $buckets[$k]['revenue'] += (int) $o->total_cents;
            }
            $buckets[$k]['tickets'] += (int) $o->sold_count;
            $buckets[$k]['orders']++;
        }

        return ['granularity' => $monthly ? 'month' : 'day', 'points' => array_values($buckets)];
    }

    /** Une ligne par événement : capacité, vendus, recettes, entrées, publication. */
    private function eventRows(Collection $events): array
    {
        $ids = $events->pluck('id')->all();

        $sold = Ticket::whereIn('occasion_id', $ids)->whereIn('status', ['valid', 'used'])
            ->whereHas('order', fn ($q) => $q->where('status', 'paid'))
            ->selectRaw('occasion_id, count(*) as n')->groupBy('occasion_id')->pluck('n', 'occasion_id');
        $checked = Ticket::whereIn('occasion_id', $ids)->whereNotNull('checked_in_at')
            ->selectRaw('occasion_id, count(*) as n')->groupBy('occasion_id')->pluck('n', 'occasion_id');
        $revenue = TicketOrder::whereIn('occasion_id', $ids)->where('status', 'paid')
            ->selectRaw('occasion_id, currency, sum(total_cents) as total')->groupBy('occasion_id', 'currency')->get()
            ->groupBy('occasion_id');
        $pending = TicketOrder::whereIn('occasion_id', $ids)->where('status', 'pending')
            ->selectRaw('occasion_id, count(*) as n')->groupBy('occasion_id')->pluck('n', 'occasion_id');

        $events->load('ticketTypes:id,occasion_id,quota,is_active');

        return $events->map(function (Occasion $e) use ($sold, $checked, $revenue, $pending) {
            $types = $e->ticketTypes;
            $capacity = $types->isEmpty() || $types->contains(fn ($t) => $t->quota === null) ? null : (int) $types->sum('quota');
            $rev = $revenue->get($e->id, collect())->sortByDesc('total')->first();

            return [
                'id'         => $e->id,
                'name'       => $e->name,
                'type'       => $e->type,
                'date'       => $e->date->toDateString(),
                'starts_at'  => $e->starts_at?->toIso8601String(),
                'location'   => $e->location,
                'slug'       => $e->slug,
                'published'  => $e->isPublished(),
                'past'       => $e->isExpired(),
                'poster_url' => $e->posterUrl(),
                'categories' => $types->count(),
                'capacity'   => $capacity,
                'sold'       => (int) ($sold[$e->id] ?? 0),
                'checked_in' => (int) ($checked[$e->id] ?? 0),
                'revenue'    => (int) ($rev->total ?? 0),
                'currency'   => $rev->currency ?? 'CDF',
                'pending_orders' => (int) ($pending[$e->id] ?? 0),
            ];
        })->sortBy([['past', 'asc'], ['date', 'asc']])->values()->all();
    }

    /** Meilleures catégories (billets payés), tous événements confondus. */
    private function categories(array $ids): array
    {
        return Ticket::query()
            ->join('ticket_orders', 'ticket_orders.id', '=', 'tickets.ticket_order_id')
            ->join('occasions', 'occasions.id', '=', 'tickets.occasion_id')
            ->whereIn('tickets.occasion_id', $ids)
            ->whereIn('tickets.status', ['valid', 'used'])
            ->where('ticket_orders.status', 'paid')
            ->selectRaw('tickets.type_name as name, occasions.name as event, ticket_orders.currency as currency, count(*) as sold, sum(tickets.unit_price_cents) as revenue')
            ->groupBy('tickets.ticket_type_id', 'tickets.type_name', 'occasions.name', 'ticket_orders.currency')
            ->orderByDesc('revenue')->orderByDesc('sold')
            ->limit(6)
            ->get()
            ->map(fn ($r) => [
                'name' => $r->name, 'event' => $r->event, 'currency' => $r->currency,
                'sold' => (int) $r->sold, 'revenue' => (int) $r->revenue,
            ])->all();
    }

    private function recentOrders(array $ids): array
    {
        return TicketOrder::whereIn('occasion_id', $ids)
            ->with('occasion:id,name')
            ->withCount(['tickets as tickets_count' => fn ($q) => $q->where('status', '!=', 'void')])
            ->latest('id')->limit(8)->get()
            ->map(fn (TicketOrder $o) => [
                'id'         => $o->id,
                'reference'  => $o->reference,
                'buyer_name' => $o->buyer_name,
                'event'      => $o->occasion?->name,
                'event_id'   => $o->occasion_id,
                'status'     => $o->status,
                'total_cents' => $o->total_cents,
                'currency'   => $o->currency,
                'tickets'    => $o->tickets_count,
                // Commande passée sur la vitrine publique (sans compte) ou au guichet.
                'online'     => $o->created_by === null,
                'created_at' => $o->created_at?->toIso8601String(),
            ])->all();
    }
}
