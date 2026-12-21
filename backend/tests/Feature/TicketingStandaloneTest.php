<?php

namespace Tests\Feature;

use App\Models\Occasion;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Models\User;
use App\Services\TicketOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Billetterie autonome : module d'organisation, tableau de bord pro,
 * publication, vitrine publique (catalogue + page par adresse lisible),
 * paiement en ligne (mode test) et expiration des réservations.
 */
class TicketingStandaloneTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // livraison WhatsApp des e-billets
        $this->org = Organization::factory()->create(['modules' => ['billetterie']]);
        $this->admin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'admin']);
    }

    private function as(?User $user = null)
    {
        return $this->withToken(($user ?? $this->admin)->createToken('t')->plainTextToken);
    }

    private function event(array $attrs = [], ?Organization $org = null): Occasion
    {
        return Occasion::create([
            'organization_id' => ($org ?? $this->org)->id, 'name' => 'Concert Rumba', 'type' => 'concert',
            'date' => now()->addWeeks(2)->toDateString(), 'location' => 'Stade des Martyrs',
            ...$attrs,
        ]);
    }

    private function type(Occasion $e, string $name, int $price, ?int $quota = null): TicketType
    {
        return TicketType::create([
            'organization_id' => $e->organization_id, 'occasion_id' => $e->id,
            'name' => $name, 'price_cents' => $price, 'currency' => 'CDF', 'quota' => $quota, 'is_active' => true,
        ]);
    }

    private function sell(Occasion $e, TicketType $t, int $qty, bool $paid = true): TicketOrder
    {
        $svc = app(TicketOrderService::class);
        $order = $svc->create($e, ['buyer_name' => 'Client'], [['ticket_type_id' => $t->id, 'quantity' => $qty]], $paid ? $this->admin->id : null);

        return $paid ? $svc->markPaid($order, 'manual') : $order;
    }

    private function enableSandbox(): void
    {
        config(['payments.default' => 'sandbox', 'payments.sandbox.enabled' => true, 'payments.hold_minutes' => 30]);
    }

    // ── Module & inscription ────────────────────────────────────

    public function test_an_organizer_can_sign_up_for_ticketing_only(): void
    {
        $this->postJson('/api/register', [
            'organization_name' => 'Kin Events', 'name' => 'Patrick', 'email' => 'patrick@kin.cd',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
            'modules' => ['billetterie'],
        ])->assertCreated();

        $this->assertSame(['billetterie'], Organization::where('name', 'Kin Events')->first()->enabledModules());
    }

    // ── Tableau de bord pro ─────────────────────────────────────

    public function test_dashboard_aggregates_paid_sales_of_ticketing_events_only(): void
    {
        $concert = $this->event();
        $vip = $this->type($concert, 'VIP', 5000000, 50);       // 50 000 CDF
        $std = $this->type($concert, 'Standard', 1000000);      // 10 000 CDF
        $this->sell($concert, $vip, 2);                          // 100 000
        $paidStd = $this->sell($concert, $std, 3);               // 30 000
        $this->sell($concert, $std, 4, paid: false);             // en attente : hors recettes

        // Une entrée contrôlée.
        Ticket::where('ticket_order_id', $paidStd->id)->first()->forceFill(['status' => 'used', 'checked_in_at' => now()])->save();

        // Mariage sans billetterie : ignoré. Autre organisation : invisible.
        $this->event(['name' => 'Mariage', 'type' => 'mariage']);
        $other = $this->event(['name' => 'Ailleurs'], Organization::factory()->create());
        $this->sell($other, $this->type($other, 'X', 999900), 5);

        $res = $this->as()->getJson('/api/ticketing/dashboard?days=30')->assertOk();

        $res->assertJsonPath('currency', 'CDF')
            ->assertJsonPath('kpis.revenue', 13000000)
            ->assertJsonPath('kpis.tickets_sold', 5)
            ->assertJsonPath('kpis.orders', 2)
            ->assertJsonPath('kpis.average_basket', 6500000) // arrondi à l'unité
            ->assertJsonPath('kpis.tickets_total', 5)
            ->assertJsonPath('kpis.checked_in', 1)
            ->assertJsonPath('kpis.checkin_rate', 20)
            ->assertJsonPath('kpis.pending_orders', 1)
            ->assertJsonPath('kpis.pending_amount', 4000000)
            ->assertJsonPath('kpis.events_upcoming', 1)
            ->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.name', 'Concert Rumba')
            ->assertJsonPath('events.0.sold', 5)
            ->assertJsonPath('events.0.capacity', null) // une catégorie illimitée
            ->assertJsonPath('events.0.revenue', 13000000)
            ->assertJsonPath('events.0.pending_orders', 1)
            ->assertJsonPath('categories.0.name', 'VIP')
            ->assertJsonPath('categories.0.revenue', 10000000)
            ->assertJsonCount(3, 'recent_orders')
            ->assertJsonPath('series.granularity', 'day')
            ->assertJsonCount(30, 'series.points');

        $points = collect($res->json('series.points'));
        $this->assertSame(13000000, $points->sum('revenue'));
        $this->assertSame(5, $points->sum('tickets'));

        // Année : regroupement par mois.
        $this->as()->getJson('/api/ticketing/dashboard?days=365')->assertJsonPath('series.granularity', 'month');
    }

    public function test_dashboard_requires_an_organization_role(): void
    {
        $this->getJson('/api/ticketing/dashboard')->assertUnauthorized();
        $scanner = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'scanner']);
        $this->as($scanner)->getJson('/api/ticketing/dashboard')->assertForbidden();
    }

    // ── Publication & affiche ───────────────────────────────────

    public function test_publish_requires_a_category_and_gives_a_stable_unique_address(): void
    {
        $this->event(['name' => 'Concert Rumba'])->forceFill(['slug' => 'concert-rumba', 'published_at' => now()])->save();
        $e = $this->event(['name' => 'Concert Rumba']);

        $this->as()->postJson("/api/ticketing/events/{$e->id}/publish")
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'catégorie'));

        $this->type($e, 'Standard', 1000000);
        $this->as()->postJson("/api/ticketing/events/{$e->id}/publish")
            ->assertOk()->assertJsonPath('published', true)->assertJsonPath('slug', 'concert-rumba-2');

        // Retrait puis republication : même adresse (liens partagés valables).
        $this->as()->postJson("/api/ticketing/events/{$e->id}/unpublish")->assertOk()->assertJsonPath('published', false);
        $this->as()->postJson("/api/ticketing/events/{$e->id}/publish")->assertJsonPath('slug', 'concert-rumba-2');

        // Événement passé : refus. Autre organisation : introuvable.
        $past = $this->event(['date' => now()->subDay()->toDateString()]);
        $this->type($past, 'S', 100);
        $this->as()->postJson("/api/ticketing/events/{$past->id}/publish")->assertStatus(422);
        $foreign = $this->event([], Organization::factory()->create());
        $this->as()->postJson("/api/ticketing/events/{$foreign->id}/publish")->assertNotFound();
    }

    public function test_poster_upload_and_removal(): void
    {
        Storage::fake('public');
        $e = $this->event();

        $this->as()->postJson("/api/ticketing/events/{$e->id}/poster", ['poster' => UploadedFile::fake()->image('affiche.png', 800, 1000)])
            ->assertOk()->assertJson(fn ($j) => $j->whereType('poster_url', 'string')->etc());
        $path = $e->fresh()->poster_path;
        Storage::disk('public')->assertExists($path);

        $this->as()->deleteJson("/api/ticketing/events/{$e->id}/poster")->assertOk()->assertJsonPath('poster_url', null);
        Storage::disk('public')->assertMissing($path);
    }

    // ── Vitrine publique ────────────────────────────────────────

    public function test_catalog_lists_only_published_upcoming_ticketing_events(): void
    {
        $on = $this->event(['name' => 'Festival Amani', 'location' => 'Goma']);
        $this->type($on, 'VIP', 5000000, 10);
        $this->type($on, 'Standard', 1000000, 100);
        $on->forceFill(['slug' => 'festival-amani', 'published_at' => now()])->save();

        $draft = $this->event(['name' => 'Brouillon']);
        $this->type($draft, 'S', 100);
        $past = $this->event(['name' => 'Passé', 'date' => now()->subDays(2)->toDateString()]);
        $this->type($past, 'S', 100);
        $past->forceFill(['slug' => 'passe', 'published_at' => now()])->save();
        $wedding = $this->event(['name' => 'Mariage', 'type' => 'mariage']);
        $wedding->forceFill(['slug' => 'mariage', 'published_at' => now()])->save();

        $this->getJson('/api/public/ticketing/events')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'festival-amani')
            ->assertJsonPath('data.0.price_from', 1000000)
            ->assertJsonPath('data.0.organizer', $this->org->name)
            ->assertJsonPath('data.0.sold_out', false)
            ->assertJsonPath('meta.total', 1);

        // Recherche insensible à la casse (nom ou lieu) ; % saisi reste littéral.
        $this->getJson('/api/public/ticketing/events?q=GOMA')->assertJsonCount(1, 'data');
        $this->getJson('/api/public/ticketing/events?q=amani')->assertJsonCount(1, 'data');
        $this->getJson('/api/public/ticketing/events?q=%25')->assertJsonCount(0, 'data');

        // Page par adresse lisible ; brouillon introuvable par adresse ; lien historique par numéro conservé.
        $this->getJson('/api/public/ticketing/events/festival-amani')->assertOk()
            ->assertJsonPath('occasion.name', 'Festival Amani')
            ->assertJsonCount(2, 'ticket_types');
        $draft->forceFill(['slug' => 'brouillon'])->save();
        $this->getJson('/api/public/ticketing/events/brouillon')->assertNotFound();
        $this->getJson("/api/public/ticketing/events/{$draft->id}")->assertOk();
        $this->getJson("/api/public/ticketing/events/{$wedding->id}")->assertNotFound(); // sans billetterie
    }

    // ── Achat en ligne ──────────────────────────────────────────

    public function test_manual_gateway_reserves_without_expiry(): void
    {
        $e = $this->event();
        $t = $this->type($e, 'Standard', 1000000, 10);
        $e->forceFill(['slug' => 'concert', 'published_at' => now()])->save();

        $res = $this->postJson('/api/public/ticketing/events/concert/orders', [
            'buyer_name' => 'Aline', 'buyer_phone' => null, 'items' => [['ticket_type_id' => $t->id, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('order.status', 'pending')
            ->assertJsonPath('payment.redirect_url', null)
            ->assertJsonPath('payment.expires_at', null);

        $this->getJson('/api/public/orders/' . $res->json('order.token'))
            ->assertJsonPath('payment.online', false)
            ->assertJsonPath('occasion.slug', 'concert');
    }

    public function test_sandbox_checkout_pays_or_fails_and_frees_places(): void
    {
        $this->enableSandbox();
        $e = $this->event();
        $t = $this->type($e, 'VIP', 5000000, 3);
        $e->forceFill(['slug' => 'concert', 'published_at' => now()])->save();

        $this->getJson('/api/public/ticketing/events/concert')->assertJsonPath('payment.online', true)->assertJsonPath('payment.test_mode', true);

        $buy = fn (int $qty) => $this->postJson('/api/public/ticketing/events/concert/orders', [
            'buyer_name' => 'Aline', 'items' => [['ticket_type_id' => $t->id, 'quantity' => $qty]],
        ]);

        // Paiement accepté.
        $a = $buy(2)->assertCreated();
        $token = $a->json('order.token');
        $this->assertSame("/paiement/test/{$token}", $a->json('payment.redirect_url'));
        $this->assertNotNull($a->json('payment.expires_at'));
        $this->getJson("/api/public/orders/{$token}")->assertJsonPath('payment.online', true)
            ->assertJsonPath('payment.checkout_url', "/paiement/test/{$token}")
            ->assertJsonPath('payment.test_mode', true);
        $this->getJson("/api/public/payments/sandbox/{$token}")->assertOk()->assertJsonPath('total_cents', 10000000);
        $this->postJson("/api/public/payments/sandbox/{$token}", ['outcome' => 'paid'])->assertOk()->assertJsonPath('status', 'paid');
        $order = TicketOrder::where('token', $token)->first();
        $this->assertSame('paid', $order->status);
        $this->assertNull($order->expires_at);
        $this->assertStringStartsWith('SBX-', $order->payment_reference);

        // Répété : sans effet.
        $this->postJson("/api/public/payments/sandbox/{$token}", ['outcome' => 'failed'])->assertJsonPath('status', 'paid');

        // Plus que 1 place ; paiement refusé → place rendue.
        $buy(2)->assertStatus(422);
        $b = $buy(1)->assertCreated();
        $this->assertSame(0, $t->fresh()->remaining());
        $this->postJson('/api/public/payments/sandbox/' . $b->json('order.token'), ['outcome' => 'failed'])->assertJsonPath('status', 'cancelled');
        $this->assertSame(1, $t->fresh()->remaining());
    }

    public function test_sandbox_is_off_unless_explicitly_enabled(): void
    {
        config(['payments.default' => 'sandbox', 'payments.sandbox.enabled' => false]);
        $e = $this->event();
        $t = $this->type($e, 'VIP', 5000000);

        $res = $this->postJson("/api/public/ticketing/events/{$e->id}/orders", [
            'buyer_name' => 'Aline', 'items' => [['ticket_type_id' => $t->id, 'quantity' => 1]],
        ])->assertCreated();

        // Repli sur la validation manuelle : pas de page de paiement, pas de « payer » gratuit.
        $this->assertSame('manual', TicketOrder::first()->payment_provider);
        $this->assertNull($res->json('payment.redirect_url'));
        $this->postJson('/api/public/payments/sandbox/' . $res->json('order.token'), ['outcome' => 'paid'])->assertNotFound();
        $this->postJson('/api/public/payments/manual/callback')->assertNotFound();
        $this->postJson('/api/public/payments/inconnu/callback')->assertNotFound();
    }

    public function test_expired_reservations_are_cancelled_and_places_return_on_sale(): void
    {
        $this->enableSandbox();
        $e = $this->event();
        $t = $this->type($e, 'VIP', 5000000, 2);

        $first = $this->postJson("/api/public/ticketing/events/{$e->id}/orders", [
            'buyer_name' => 'A', 'items' => [['ticket_type_id' => $t->id, 'quantity' => 2]],
        ])->assertCreated()->json('order.token');
        $this->assertSame(0, $t->fresh()->remaining());

        $this->travel(31)->minutes();

        // Le planificateur annule la réservation expirée.
        $this->artisan('tickets:expire-orders')->assertSuccessful();
        $this->assertSame('cancelled', TicketOrder::where('token', $first)->value('status'));
        $this->assertSame(2, $t->fresh()->remaining());

        // Sans planificateur : un nouvel achat libère lui-même les réservations expirées.
        $second = $this->postJson("/api/public/ticketing/events/{$e->id}/orders", [
            'buyer_name' => 'B', 'items' => [['ticket_type_id' => $t->id, 'quantity' => 2]],
        ])->assertCreated()->json('order.token');
        $this->travel(31)->minutes();
        $this->postJson("/api/public/ticketing/events/{$e->id}/orders", [
            'buyer_name' => 'C', 'items' => [['ticket_type_id' => $t->id, 'quantity' => 2]],
        ])->assertCreated();
        $this->assertSame('cancelled', TicketOrder::where('token', $second)->value('status'));

        // Suivi d'une commande expirée non nettoyée : annulée à la lecture.
        $this->travel(31)->minutes();
        $third = TicketOrder::where('buyer_name', 'C')->value('token');
        $this->getJson("/api/public/orders/{$third}")->assertJsonPath('order.status', 'cancelled')->assertJsonPath('payment.online', false);
    }
}
