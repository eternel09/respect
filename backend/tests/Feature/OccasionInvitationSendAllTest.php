<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OccasionInvitationController;
use App\Models\Guest;
use App\Models\Occasion;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Envoi groupé des invitations : la boucle espacée doit contacter tous les
 * invités joignables et ignorer ceux sans téléphone. L'espacement lui-même est
 * neutralisé en test (WHATSAPP_INVITE_DELAY=0 dans phpunit.xml) pour ne pas
 * ralentir la suite.
 */
class OccasionInvitationSendAllTest extends TestCase
{
    use RefreshDatabase;

    /** Service WhatsApp prêt ; chaque envoi répond par $send. */
    private function fakeWhatsApp(\Closure|array|null $send = null): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $r) use ($send) {
            if (str_ends_with($r->url(), '/status')) {
                return Http::response(['state' => 'ready', 'qr' => null], 200);
            }
            return $send instanceof \Closure ? $send($r) : Http::response($send ?? ['sent' => true], 200);
        });
    }

    /** Nombre d'invitations réellement transmises au service (hors /status). */
    private function sends(): int
    {
        return Http::recorded(fn ($req) => str_ends_with($req->url(), '/send-invitation'))->count();
    }

    private function progress(Occasion $occasion): ?array
    {
        return Cache::get(OccasionInvitationController::progressKey($occasion->id));
    }

    public function test_send_all_dispatches_to_every_reachable_guest(): void
    {
        $this->fakeWhatsApp();

        $org = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin']);
        $occasion = Occasion::create([
            'organization_id' => $org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);

        // 3 invités avec téléphone + 1 sans (doit être ignoré).
        foreach (['+243810000001', '+243810000002', '+243810000003'] as $i => $phone) {
            Guest::create([
                'organization_id' => $org->id, 'occasion_id' => $occasion->id,
                'name' => "Invité {$i}", 'phone' => $phone,
            ]);
        }
        Guest::create([
            'organization_id' => $org->id, 'occasion_id' => $occasion->id,
            'name' => 'Sans numéro', 'phone' => null,
        ]);

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/send-invitations")
            ->assertStatus(202)
            ->assertJsonPath('started', true)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('skipped', 1);

        // La boucle tourne après la réponse (terminating) : bilan publié.
        $this->assertSame(3, $this->sends());
        $this->assertSame(3, Guest::where('occasion_id', $occasion->id)->where('invite_status', 'sent')->count());
        $p = $this->progress($occasion);
        $this->assertSame('done', $p['state']);
        $this->assertSame([3, 0, 1], [$p['sent'], $p['failed'], $p['skipped']]);
        $this->assertStringContainsString('Invitations envoyées : 3.', $p['message']);

        // Verrou libéré après un envoi terminé ; bilan exposé par l'occasion.
        $this->assertNull($occasion->fresh()->invites_sending_at);
        $this->withToken($admin->createToken('t2')->plainTextToken)
            ->getJson("/api/occasions/{$occasion->id}")
            ->assertJsonPath('occasion.invites_progress.state', 'done')
            ->assertJsonPath('occasion.invites_sending', false);
    }

    public function test_concurrent_send_is_refused_while_one_is_running(): void
    {
        $this->fakeWhatsApp();

        $org = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin']);
        $occasion = Occasion::create([
            'organization_id' => $org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);
        $guest = Guest::create([
            'organization_id' => $org->id, 'occasion_id' => $occasion->id,
            'name' => 'Invité', 'phone' => '+243810000001',
        ]);

        // Un envoi est « en cours » (verrou frais posé à l'instant).
        $occasion->forceFill(['invites_sending_at' => now()])->save();

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/send-invitations")
            ->assertStatus(409);

        // Aucun envoi n'a eu lieu, et le verrou de l'autre envoi reste posé.
        Http::assertNothingSent();
        $this->assertNotNull($occasion->fresh()->invites_sending_at);
        $this->assertSame('pending', $guest->fresh()->invite_status);
    }

    public function test_stale_lock_is_reclaimed(): void
    {
        $this->fakeWhatsApp();

        $org = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin']);
        $occasion = Occasion::create([
            'organization_id' => $org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);
        Guest::create([
            'organization_id' => $org->id, 'occasion_id' => $occasion->id,
            'name' => 'Invité', 'phone' => '+243810000001',
        ]);

        // Verrou périmé (envoi précédent tué il y a 20 min) → doit être repris.
        $occasion->forceFill(['invites_sending_at' => now()->subMinutes(20)])->save();

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/send-invitations")
            ->assertStatus(202);

        $this->assertSame(1, $this->sends());
        $this->assertNull($occasion->fresh()->invites_sending_at);
    }

    public function test_stop_interrupts_the_running_send(): void
    {
        $org = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin']);
        $occasion = Occasion::create([
            'organization_id' => $org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);
        foreach (['+243810000001', '+243810000002', '+243810000003'] as $i => $phone) {
            Guest::create([
                'organization_id' => $org->id, 'occasion_id' => $occasion->id,
                'name' => "Invité {$i}", 'phone' => $phone,
            ]);
        }

        // Le 1er envoi déclenche l'arrêt (efface le verrou/jeton comme le ferait
        // le bouton « Stopper ») ; la boucle doit s'arrêter au tour suivant.
        $this->fakeWhatsApp(function () use ($occasion) {
            DB::table('occasions')->where('id', $occasion->id)
                ->update(['invites_sending_at' => null, 'invites_send_token' => null]);
            return Http::response(['sent' => true], 200);
        });

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/send-invitations")
            ->assertStatus(202);

        $p = $this->progress($occasion);
        $this->assertSame('stopped', $p['state']);
        $this->assertSame(1, $p['sent']);

        // Un seul invité contacté avant l'arrêt (les 2 autres restent en attente).
        $this->assertSame(1, $this->sends());
        $this->assertSame(1, Guest::where('occasion_id', $occasion->id)->where('invite_status', 'sent')->count());
    }

    public function test_stop_endpoint_clears_the_lock(): void
    {
        $org = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin']);
        $occasion = Occasion::create([
            'organization_id' => $org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);
        $occasion->forceFill(['invites_sending_at' => now(), 'invites_send_token' => 'tok'])->save();

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/stop-invitations")
            ->assertOk()->assertJsonPath('stopped', true);

        $this->assertNull($occasion->fresh()->invites_sending_at);

        // Sans envoi en cours : rien à stopper.
        $this->withToken($admin->createToken('t2')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/stop-invitations")
            ->assertOk()->assertJsonPath('stopped', false);
    }

    private function occasionWithGuest(): array
    {
        $org = Organization::factory()->create();
        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin']);
        $occasion = Occasion::create([
            'organization_id' => $org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);
        $guest = Guest::create([
            'organization_id' => $org->id, 'occasion_id' => $occasion->id,
            'name' => 'Invité', 'phone' => '+243810000001',
        ]);

        return [$admin, $occasion, $guest];
    }

    public function test_send_is_refused_up_front_when_whatsapp_is_not_ready(): void
    {
        [$admin, $occasion, $guest] = $this->occasionWithGuest();

        $state = null;
        Http::fake(function () use (&$state) {
            return Http::response(['state' => $state, 'qr' => null], 200);
        });

        foreach (['starting' => 'démarrage', 'qr' => 'pas connecté'] as $state => $words) {

            $this->withToken($admin->createToken('t')->plainTextToken)
                ->postJson("/api/occasions/{$occasion->id}/send-invitations")
                ->assertStatus(409)
                ->assertJsonPath('message', fn ($m) => str_contains($m, $words));

            $this->assertSame(0, $this->sends());
            $this->assertNull($occasion->fresh()->invites_sending_at); // verrou libéré
            $this->assertSame('pending', $guest->fresh()->invite_status);
        }
    }

    public function test_send_is_refused_up_front_when_the_service_is_down(): void
    {
        [$admin, $occasion] = $this->occasionWithGuest();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/send-invitations")
            ->assertStatus(503)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'injoignable'));

        $this->assertNull($occasion->fresh()->invites_sending_at);
        $this->assertNull($this->progress($occasion));
    }

    public function test_disconnection_during_the_send_is_reported_in_the_progress(): void
    {
        [$admin, $occasion, $guest] = $this->occasionWithGuest();
        // Prêt au lancement, puis WhatsApp décroche au premier envoi (409).
        $this->fakeWhatsApp(fn () => Http::response(['message' => 'WhatsApp non connecté.'], 409));

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$occasion->id}/send-invitations")
            ->assertStatus(202);

        $p = $this->progress($occasion);
        $this->assertSame('error', $p['state']);
        $this->assertStringContainsString('déconnecté', $p['message']);
        $this->assertSame('pending', $guest->fresh()->invite_status); // pas marqué en échec
        $this->assertNull($occasion->fresh()->invites_sending_at);
    }
}
