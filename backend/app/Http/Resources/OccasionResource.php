<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OccasionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'type'            => $this->type,
            'date'            => $this->date->toDateString(),
            'starts_at'       => $this->starts_at?->toIso8601String(),
            'ends_at'         => $this->ends_at?->toIso8601String(),
            'location'          => $this->location,
            'address'           => $this->address,
            'description'       => $this->description,
            'features'          => $this->featureList(),
            'invitation_message' => $this->invitation_message,
            // Mode d'envoi (pdf | link | both) et disponibilité des liens : un lien
            // n'est envoyé que si le site a une adresse publique (FRONTEND_URL).
            'invitation_delivery'        => $this->invitationDelivery(),
            'invitation_links_available' => \App\Services\InvitationComposer::publicBaseUrl() !== null,
            // Rappel WhatsApp le jour J (avec le lien de l'invitation).
            'day_reminder'      => (bool) $this->day_reminder,
            'day_reminder_at'   => config('occasions.day_reminder.at'),
            'reminded_count'    => $this->whenCounted('reminded_count'),
            'invitation_bg_url' => $this->invitationBgUrl(),
            // Design de l'invitation en ligne (palette, polices, cachet, carte) + couverture.
            'invitation_theme'     => $this->invitationTheme(),
            'invitation_cover_url' => $this->invitationCoverUrl(),
            'invitation_content'   => $this->invitationContent(),
            'invitation_photos'    => $this->invitationPhotoUrls(),
            'invitation_music_url' => $this->invitationMusicUrl(),
            'invitation_is_pdf' => $this->invitationIsPdf(),
            'ticket_design_url' => $this->ticketDesignUrl(),
            'rsvp_video_url'    => $this->rsvpVideoUrl(),
            // Un envoi groupé est-il en cours ? (verrou frais, non périmé) —
            // permet d'afficher le bouton « Stopper » même après rechargement.
            'invites_sending'   => $this->invites_sending_at !== null
                && $this->invites_sending_at->greaterThan(now()->subMinutes(10)),
            // Suivi du dernier envoi groupé (progression, puis bilan) — l'envoi
            // se poursuit après la réponse HTTP, l'écran le relit ici.
            'invites_progress'  => \Illuminate\Support\Facades\Cache::get(
                \App\Http\Controllers\Api\OccasionInvitationController::progressKey($this->id)
            ),
            // Billetterie autonome : vitrine publique.
            'slug'              => $this->slug,
            'published'         => $this->isPublished(),
            'poster_url'        => $this->posterUrl(),
            'is_expired'        => $this->isExpired(),
            'guests_count'    => $this->whenCounted('guests'),
            'tables_count'    => $this->whenCounted('tables'),
            'invited_count'   => $this->whenCounted('invited_count'),
            'confirmed_count' => $this->whenCounted('confirmed_count'),
            'checked_in_count' => $this->whenCounted('checked_in_count'),
            'created_at'      => $this->created_at->toDateTimeString(),
        ];
    }
}
