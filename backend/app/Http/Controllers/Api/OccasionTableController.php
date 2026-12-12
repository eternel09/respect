<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Occasion;
use App\Models\OccasionTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OccasionTableController extends Controller
{
    public function store(Request $request, Occasion $occasion): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:40'],
            'seats' => ['required', 'integer', 'min:1', 'max:100'],
        ], ['label.required' => 'Le libellé de la table est obligatoire.']);

        $table = $occasion->tables()->create([
            'organization_id' => $occasion->organization_id,
            'label'           => $data['label'],
            'seats'           => $data['seats'],
        ]);

        return response()->json([
            'id' => $table->id, 'label' => $table->label, 'seats' => $table->seats, 'occupied' => 0,
        ], 201);
    }

    /**
     * Import du plan de salle (fichier Excel lu côté navigateur).
     * Rapprochement par libellé (casse/espaces ignorés) : une table existante
     * reçoit le nouveau nombre de places, une table inconnue est créée.
     * Places vides → 10 pour une nouvelle table, inchangées pour une existante.
     * Un libellé répété dans le fichier : la dernière ligne l'emporte.
     */
    public function bulkStore(Request $request, Occasion $occasion): JsonResponse
    {
        $data = $request->validate([
            'tables'         => ['required', 'array', 'min:1', 'max:500'],
            'tables.*.label' => ['required', 'string', 'max:40'],
            'tables.*.seats' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [
            'tables.*.label.required' => 'Chaque table doit avoir un libellé.',
            'tables.*.label.max'      => 'Un libellé de table dépasse 40 caractères.',
            'tables.*.seats.integer'  => 'Le nombre de places doit être un nombre entier.',
            'tables.*.seats.min'      => 'Une table doit avoir au moins 1 place.',
            'tables.*.seats.max'      => 'Une table ne peut pas dépasser 100 places.',
        ]);

        $rows = [];
        foreach ($data['tables'] as $t) {
            $label = trim($t['label']);
            if ($label !== '') {
                $seats = isset($t['seats']) ? (int) $t['seats'] : null;
                $rows[OccasionTable::keyOf($label)] = ['label' => $label, 'seats' => $seats];
            }
        }

        $existing = $occasion->tables()->get()->keyBy(fn ($t) => OccasionTable::keyOf($t->label));
        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($rows, $existing, $occasion, &$created, &$updated) {
            foreach ($rows as $key => $row) {
                $table = $existing->get($key);
                if ($table) {
                    if ($row['seats'] !== null && $row['seats'] !== $table->seats) {
                        $table->update(['seats' => $row['seats']]);
                        $updated++;
                    }
                    continue;
                }
                $occasion->tables()->create([
                    'organization_id' => $occasion->organization_id,
                    'label'           => $row['label'],
                    'seats'           => $row['seats'] ?? 10,
                ]);
                $created++;
            }
        });

        $parts = [];
        if ($created) $parts[] = "{$created} table(s) créée(s)";
        if ($updated) $parts[] = "{$updated} table(s) mise(s) à jour";

        return response()->json([
            'message' => $parts ? implode(', ', $parts) . '.' : 'Plan de salle déjà à jour.',
            'created' => $created,
            'updated' => $updated,
        ], 201);
    }

    public function update(Request $request, OccasionTable $occasionTable): JsonResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:40'],
            'seats' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ]);

        $occasionTable->update($data);

        return response()->json([
            'id' => $occasionTable->id, 'label' => $occasionTable->label,
            'seats' => $occasionTable->seats, 'occupied' => $occasionTable->guests()->count(),
        ]);
    }

    public function destroy(OccasionTable $occasionTable): JsonResponse
    {
        $occasionTable->delete(); // les invités assignés repassent "non assignés"
        return response()->json(['message' => 'Table supprimée.']);
    }
}
