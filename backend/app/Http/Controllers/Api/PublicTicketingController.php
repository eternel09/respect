<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Occasion;
use App\Models\TicketType;
use App\Services\Payments\PaymentManager;
use App\Services\TicketOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Billetterie autonome — vitrine publique, sans compte : catalogue des
 * événements en vente, page d'un événement (par son adresse lisible) et achat.
 *
 * Seuls les événements PUBLIÉS, à billetterie active et pas encore passés
 * sont visibles dans le catalogue. La page d'un événement s'ouvre par son
 * adresse (`slug`), ou par son numéro pour les liens partagés avant la
 * vitrine (comportement historique conservé).
 */
class PublicTicketingController extends Controller
{
    private const PER_PAGE = 24;

    public function __construct(private readonly TicketOrderService $orders)
    {
    }

    /** Catalogue : événements en vente, du plus proche au plus lointain. */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $type = (string) $request->query('type', '');

        $events = Occasion::withoutGlobalScopes()->onSale()
            ->with(['organization:id,name', 'ticketTypes' => fn ($t) => $t->where('is_active', true)])
            ->when($q !== '', function ($query) use ($q) {
                // Insensible à la casse sur SQLite comme sur PostgreSQL ; % et _ saisis restent littéraux.
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($q)) . '%';
                $query->where(fn ($w) => $w
                    ->whereRaw("lower(name) like ? escape '\\'", [$like])
                    ->orWhereRaw("lower(coalesce(location, '')) like ? escape '\\'", [$like])
                    ->orWhereRaw("lower(coalesce(address, '')) like ? escape '\\'", [$like]));
            })
            ->when($type !== '', fn ($query) => $query->where('type', $type))
            ->orderBy('date')->orderBy('starts_at')
            ->get()
            ->filter(fn (Occasion $o) => $o->hasFeature('ticketing') && $o->ticketTypes->isNotEmpty())
            ->values();

        $page = max(1, (int) $request->query('page', 1));
        $slice = $events->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();

        return response()->json([
            'data' => $slice->map(fn (Occasion $o) => $this->card($o))->all(),
            'meta' => [
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($events->count() / self::PER_PAGE)),
                'total'        => $events->count(),
            ],
        ]);
    }

    /** Page d'un événement : informations et catégories en vente. */
    public function show(string $key): JsonResponse
    {
        $occasion = $this->resolve($key);

        $types = $occasion->ticketTypes()->where('is_active', true)
            ->orderBy('position')->orderBy('id')->get()
            ->map(fn (TicketType $t) => [
                'id'          => $t->id,
                'name'        => $t->name,
                'description' => $t->description,
                'price_cents' => $t->price_cents,
                'currency'    => $t->currency,
                'remaining'   => $t->remaining(),
                'sold_out'    => $t->remaining() === 0,
            ]);

        return response()->json([
            'occasion' => [
                'id'          => $occasion->id,
                'slug'        => $occasion->slug,
                'name'        => $occasion->name,
                'type'        => $occasion->type,
                'description' => $occasion->description,
                'date'        => $occasion->date->toDateString(),
                'starts_at'   => $occasion->starts_at?->toIso8601String(),
                'ends_at'     => $occasion->ends_at?->toIso8601String(),
                'location'    => $occasion->location,
                'address'     => $occasion->address,
                'poster_url'  => $occasion->posterUrl(),
                'organizer'   => $occasion->organization?->name,
                'closed'      => $occasion->isExpired(),
                'published'   => $occasion->isPublished(),
            ],
            'ticket_types' => $types,
            'payment' => [
                'online'    => app(PaymentManager::class)->gateway()->holdMinutes() !== null,
                'test_mode' => app(PaymentManager::class)->gateway()->key() === 'sandbox',
            ],
        ]);
    }

    /** Achat : commande + démarrage du paiement (page hébergée si paiement en ligne). */
    public function order(string $key, Request $request, PaymentManager $payments): JsonResponse
    {
        $occasion = $this->resolve($key);
        abort_if($occasion->isExpired(), 422, 'La billetterie de cet événement est fermée.');

        [$buyer, $items] = TicketOrderController::validateOrder($request);

        return TicketOrderController::checkoutResponse(
            ...$this->orders->checkout($occasion, $buyer, $items, $payments->gateway())
        );
    }

    /**
     * Événement par adresse lisible (publié seulement) ou par numéro (liens
     * historiques). 404 sans billetterie active.
     */
    private function resolve(string $key): Occasion
    {
        $query = Occasion::withoutGlobalScopes()->with('organization:id,name');

        $occasion = ctype_digit($key)
            ? $query->find((int) $key)
            : $query->where('slug', $key)->whereNotNull('published_at')->first();

        abort_unless($occasion && $occasion->hasFeature('ticketing'), 404, 'Événement introuvable.');

        return $occasion;
    }

    /** Carte du catalogue : l'essentiel pour donner envie de cliquer. */
    private function card(Occasion $o): array
    {
        /** @var Collection $types */
        $types = $o->ticketTypes;
        $remaining = $types->map(fn (TicketType $t) => $t->remaining());
        $soldOut = $remaining->every(fn ($r) => $r === 0);
        $left = $remaining->contains(null) ? null : (int) $remaining->sum();
        $cheapest = $types->filter(fn ($t) => $t->remaining() !== 0)->sortBy('price_cents')->first() ?? $types->sortBy('price_cents')->first();

        return [
            'slug'       => $o->slug,
            'name'       => $o->name,
            'type'       => $o->type,
            'date'       => $o->date->toDateString(),
            'starts_at'  => $o->starts_at?->toIso8601String(),
            'location'   => $o->location,
            'address'    => $o->address,
            'poster_url' => $o->posterUrl(),
            'organizer'  => $o->organization?->name,
            'price_from' => $cheapest?->price_cents,
            'currency'   => $cheapest?->currency ?? 'CDF',
            'sold_out'   => $soldOut,
            'few_left'   => ! $soldOut && $left !== null && $left <= 20,
        ];
    }
}
