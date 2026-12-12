<?php

namespace Tests\Feature;

use App\Models\Occasion;
use App\Models\OccasionTable;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Import Excel du plan de salle (tables + nombre de places). */
class OccasionTableImportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;
    private User $admin;
    private Occasion $occasion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->admin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'admin']);
        $this->occasion = Occasion::create([
            'organization_id' => $this->org->id, 'name' => 'Mariage', 'type' => 'mariage',
            'date' => now()->addWeek()->toDateString(),
        ]);
    }

    private function import(array $tables, ?User $as = null)
    {
        return $this->withToken(($as ?? $this->admin)->createToken('t')->plainTextToken)
            ->postJson("/api/occasions/{$this->occasion->id}/tables/bulk", ['tables' => $tables]);
    }

    public function test_creates_new_tables_and_updates_existing_ones(): void
    {
        $honneur = $this->occasion->tables()->create([
            'organization_id' => $this->org->id, 'label' => 'Honneur', 'seats' => 8,
        ]);
        $this->occasion->tables()->create([
            'organization_id' => $this->org->id, 'label' => '2', 'seats' => 10,
        ]);

        $this->import([
            ['label' => ' honneur ', 'seats' => 12],   // existante (casse/espaces) → places mises à jour
            ['label' => '1', 'seats' => 10],
            ['label' => '2', 'seats' => 10],            // existante, inchangée
            ['label' => 'Famille', 'seats' => null],    // places absentes → 10 par défaut
            ['label' => '1', 'seats' => 6],             // doublon : la dernière ligne l'emporte
        ])->assertCreated()
            ->assertJsonPath('created', 2)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('message', '2 table(s) créée(s), 1 table(s) mise(s) à jour.');

        $this->assertDatabaseCount('occasion_tables', 4);
        $this->assertSame(12, $honneur->fresh()->seats);
        $this->assertSame('Honneur', $honneur->fresh()->label);
        $this->assertSame(6, OccasionTable::where('label', '1')->value('seats'));
        $this->assertSame(10, OccasionTable::where('label', 'Famille')->value('seats'));
        $this->assertSame($this->org->id, OccasionTable::where('label', 'Famille')->value('organization_id'));
    }

    public function test_empty_seats_keep_existing_capacity(): void
    {
        $t = $this->occasion->tables()->create([
            'organization_id' => $this->org->id, 'label' => 'A', 'seats' => 7,
        ]);

        $this->import([['label' => 'a']])
            ->assertCreated()
            ->assertJsonPath('created', 0)
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('message', 'Plan de salle déjà à jour.');

        $this->assertSame(7, $t->fresh()->seats);
    }

    public function test_rejects_invalid_rows(): void
    {
        $this->import([['label' => 'X', 'seats' => 0]])->assertStatus(422);
        $this->import([['label' => 'X', 'seats' => 101]])->assertStatus(422);
        $this->import([['label' => '', 'seats' => 8]])->assertStatus(422);
        $this->import([])->assertStatus(422);
        $this->assertDatabaseCount('occasion_tables', 0);
    }

    public function test_access_is_restricted(): void
    {
        $this->postJson("/api/occasions/{$this->occasion->id}/tables/bulk", ['tables' => [['label' => 'X']]])
            ->assertUnauthorized();

        $scanner = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'scanner']);
        $this->import([['label' => 'X']], $scanner)->assertForbidden();

        $other = Organization::factory()->create();
        $stranger = User::factory()->create(['organization_id' => $other->id, 'role' => 'admin']);
        $this->import([['label' => 'X']], $stranger)->assertForbidden();

        // Agent d'événement : la gestion des tables ne fait pas partie de sa liste blanche.
        $agent = User::factory()->create([
            'organization_id' => $this->org->id, 'role' => 'secretaire', 'occasion_id' => $this->occasion->id,
        ]);
        $this->import([['label' => 'X']], $agent)->assertForbidden();

        $this->assertDatabaseCount('occasion_tables', 0);
    }
}
