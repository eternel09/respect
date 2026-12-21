<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Occasion;
use App\Services\InvitationImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Billetterie autonome — publication d'un événement dans le catalogue public
 * et affiche de la vitrine. L'événement lui-même (nom, date, lieu) et ses
 * catégories de billets se gèrent avec les routes existantes.
 */
class TicketingEventController extends Controller
{
    /**
     * Met l'événement en vente dans le catalogue public (`/billetterie`) sous
     * une adresse lisible. Exige au moins une catégorie de billets en vente.
     */
    public function publish(Request $request, Occasion $occasion): JsonResponse
    {
        $this->authorizeEvent($request, $occasion);

        if (! $occasion->hasFeature('ticketing')) {
            return response()->json(['message' => 'La billetterie n’est pas activée pour cet événement.'], 422);
        }
        if ($occasion->isExpired()) {
            return response()->json(['message' => 'Cet événement est passé : il ne peut plus être mis en vente.'], 422);
        }
        if (! $occasion->ticketTypes()->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Ajoutez au moins une catégorie de billets en vente avant de publier.'], 422);
        }

        $occasion->ensureSlug();
        $occasion->published_at ??= now();
        $occasion->save();

        return response()->json($this->state($occasion, 'Événement publié : il est en vente dans le catalogue.'));
    }

    /** Retire l'événement du catalogue : son adresse lisible cesse de fonctionner. */
    public function unpublish(Request $request, Occasion $occasion): JsonResponse
    {
        $this->authorizeEvent($request, $occasion);

        $occasion->published_at = null;
        $occasion->save();

        return response()->json($this->state($occasion, 'Événement retiré du catalogue.'));
    }

    public function uploadPoster(Request $request, Occasion $occasion, InvitationImageService $images): JsonResponse
    {
        $this->authorizeEvent($request, $occasion);

        $request->validate([
            'poster' => ['required', 'file', 'max:30720'],
        ], [
            'poster.required' => 'Sélectionnez une image.',
            'poster.max'      => 'Fichier trop lourd (30 Mo maximum).',
        ]);

        $file = $request->file('poster');
        if (strtolower((string) $file->getClientOriginalExtension()) === 'pdf' || $file->getMimeType() === 'application/pdf') {
            return response()->json(['message' => 'Utilisez une image (JPEG, PNG, HEIC…).'], 422);
        }

        // Normalise en JPEG redimensionné ; 422 si illisible.
        $path = $images->process($file);

        if ($occasion->poster_path) {
            Storage::disk('public')->delete($occasion->poster_path);
        }
        $occasion->poster_path = $path;
        $occasion->save();

        return response()->json($this->state($occasion, 'Affiche enregistrée.'));
    }

    public function removePoster(Request $request, Occasion $occasion): JsonResponse
    {
        $this->authorizeEvent($request, $occasion);

        if ($occasion->poster_path) {
            Storage::disk('public')->delete($occasion->poster_path);
        }
        $occasion->poster_path = null;
        $occasion->save();

        return response()->json($this->state($occasion, 'Affiche retirée.'));
    }

    private function authorizeEvent(Request $request, Occasion $occasion): void
    {
        abort_if($occasion->organization_id !== $request->user()->organization_id, 404);
    }

    private function state(Occasion $occasion, string $message): array
    {
        return [
            'message'      => $message,
            'slug'         => $occasion->slug,
            'published'    => $occasion->isPublished(),
            'published_at' => $occasion->published_at?->toIso8601String(),
            'poster_url'   => $occasion->posterUrl(),
        ];
    }
}
