<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Guest;
use App\Models\Occasion;
use App\Services\InvitationComposer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Envoi des invitations WhatsApp aux invités d'une occasion : le carton en
 * pièce jointe (PDF), le lien personnel de l'invité, ou les deux, selon le
 * mode d'envoi choisi pour l'événement.
 */
class OccasionInvitationController extends Controller
{
    public function __construct(private InvitationComposer $composer) {}

    /** Un envoi dont le heartbeat s'est tu depuis ce délai est réputé mort (process tué) et repris. */
    private const SEND_LOCK_STALE_MINUTES = 10;

    /** Clé de cache du suivi d'un envoi groupé (progression puis bilan). */
    public static function progressKey(int $occasionId): string
    {
        return "occasion-send:{$occasionId}";
    }

    /**
     * Lance l'envoi de l'invitation à tous les invités joignables (avec téléphone).
     *
     * L'envoi est espacé (anti-blocage WhatsApp) et dure souvent plusieurs
     * minutes : il se poursuit APRÈS la réponse HTTP (php-fpm a déjà rendu la
     * réponse au navigateur, cf. fastcgi_finish_request). Avant, il tournait
     * dans la requête : passé 99 s, le serveur web coupait la connexion et
     * l'écran affichait « problème technique » alors que l'envoi continuait.
     * La progression est publiée en cache (`progressKey`) et exposée par
     * l'occasion (`invites_progress`) ; l'écran la relit pendant l'envoi.
     */
    public function sendAll(Occasion $occasion, Request $request): JsonResponse
    {
        abort_if($occasion->organization_id !== $request->user()->organization_id, 404);

        if ($blocked = $this->linkUnavailable($occasion)) {
            return $blocked;
        }

        // Verrou anti-doublon : un seul envoi groupé à la fois par événement.
        // Sans lui, deux exécutions parallèles (re-clic, rechargement, second
        // onglet) voient les mêmes invités encore « en attente » et les
        // contactent tous les deux. Réservation atomique : on ne pose
        // l'horodatage que s'il est absent ou périmé (un envoi tué sans libérer
        // son verrou est ainsi repris). 0 ligne touchée = un envoi tourne déjà.
        // Le jeton propre à CETTE exécution sert ensuite, à chaque tour, à
        // vérifier qu'on possède toujours l'envoi : l'effacer (« Stopper » ou
        // reprise d'un verrou périmé) arrête la boucle.
        $token = (string) \Illuminate\Support\Str::uuid();

        $stale = now()->subMinutes(self::SEND_LOCK_STALE_MINUTES);
        $acquired = Occasion::whereKey($occasion->id)
            ->where(fn ($q) => $q->whereNull('invites_sending_at')->orWhere('invites_sending_at', '<=', $stale))
            ->update(['invites_sending_at' => now(), 'invites_send_token' => $token]);

        if ($acquired === 0) {
            return response()->json([
                'message' => 'Un envoi est déjà en cours pour cet événement. Patientez qu’il se termine avant de relancer.',
            ], 409);
        }

        $started = false;
        try {
            // Par défaut on (re)cible les invités pas encore envoyés ; ?all=1 force tout le monde.
            $guests = $occasion->guests()->with('table')
                ->whereNotNull('phone')
                ->when(! $request->boolean('all'), fn ($q) => $q->where('invite_status', '!=', 'sent'))
                ->get();

            $skipped = $occasion->guests()->whereNull('phone')->count();

            if ($guests->isEmpty()) {
                return response()->json([
                    'sent' => 0, 'failed' => 0, 'skipped' => $skipped,
                    'message' => $skipped > 0
                        ? "Aucun invité à contacter — {$skipped} sans numéro de téléphone."
                        : 'Toutes les invitations ont déjà été envoyées.',
                ]);
            }

            // WhatsApp prêt ? Vérifié AVANT de lancer, pour répondre tout de
            // suite avec un message clair (au lieu d'un bilan d'échec différé).
            if ($down = $this->serviceUnavailable()) {
                return $down;
            }

            $total = $guests->count();
            $this->publishProgress($occasion->id, [
                'state' => 'running', 'total' => $total, 'sent' => 0, 'failed' => 0, 'skipped' => $skipped,
                'message' => "Envoi en cours : 0 / {$total}.",
            ]);

            // La boucle s'exécute une fois la réponse rendue (terminating).
            app()->terminating(fn () => $this->runSend($occasion, $guests, $token, $skipped));
            $started = true;

            $minutes = max(1, (int) ceil($total * $this->averageGap() / 60));

            return response()->json([
                'started' => true, 'total' => $total, 'skipped' => $skipped,
                'message' => "Envoi lancé : {$total} invitation(s), environ {$minutes} min "
                    . '(envois espacés pour protéger votre numéro). Vous pouvez quitter la page, l’envoi continue.',
            ], 202);
        } finally {
            // Pas lancé (rien à envoyer, WhatsApp indisponible, exception) :
            // on libère le verrou tout de suite. Lancé : runSend s'en charge.
            if (! $started) {
                $this->releaseLock($occasion->id, $token);
            }
        }
    }

    /**
     * Boucle d'envoi (après la réponse HTTP). Statuts persistés au fil de
     * l'eau, progression publiée en cache, verrou libéré quoi qu'il arrive.
     */
    private function runSend(Occasion $occasion, $guests, string $token, int $skipped): void
    {
        // On lève la limite de temps PHP et on poursuit même si le client se
        // déconnecte : l'envoi peut durer plusieurs minutes.
        @set_time_limit(0);
        @ignore_user_abort(true);

        $delay      = (int) config('services.whatsapp.invite_delay');
        $jitter     = (int) config('services.whatsapp.invite_jitter');
        $batchSize  = (int) config('services.whatsapp.invite_batch_size');
        $batchPause = (int) config('services.whatsapp.invite_batch_pause');

        $total = $guests->count();
        $sent = 0; $failed = 0;
        $progress = function (string $state, string $message) use ($occasion, $total, &$sent, &$failed, $skipped) {
            $this->publishProgress($occasion->id, [
                'state' => $state, 'total' => $total, 'sent' => $sent, 'failed' => $failed,
                'skipped' => $skipped, 'message' => $message,
            ]);
        };

        try {
            foreach ($guests->values() as $index => $guest) {
                // On patiente AVANT chaque envoi sauf le premier : délai de base +
                // aléa, plus une pause longue tous les $batchSize envois.
                if ($index > 0 && $delay > 0) {
                    $wait = $delay + ($jitter > 0 ? random_int(0, $jitter) : 0);
                    if ($batchSize > 0 && $batchPause > 0 && $index % $batchSize === 0) {
                        $wait += $batchPause;
                    }
                    sleep($wait);
                }

                // Heartbeat + vérification de possession en une seule écriture
                // atomique. 0 ligne touchée = envoi stoppé ou repris → on s'arrête
                // proprement, juste après l'invité précédent.
                $stillMine = Occasion::whereKey($occasion->id)
                    ->where('invites_send_token', $token)
                    ->update(['invites_sending_at' => now()]);

                if ($stillMine === 0) {
                    $progress('stopped', "Envoi interrompu : {$sent} invitation(s) envoyée(s) avant l'arrêt."
                        . ($failed ? " Échecs : {$failed}." : ''));
                    return;
                }

                $result = $this->dispatch($occasion, $guest);

                if ($result === 'not_ready') {
                    $progress('error', "Envoi arrêté : WhatsApp s’est déconnecté après {$sent} invitation(s). "
                        . 'Liez le compte depuis les Réglages, puis relancez : les invités déjà contactés ne le seront pas deux fois.');
                    return;
                }
                if ($result === 'offline') {
                    $progress('error', "Envoi arrêté : service WhatsApp injoignable après {$sent} invitation(s). "
                        . 'Relancez dans quelques minutes : les invités déjà contactés ne le seront pas deux fois.');
                    return;
                }

                $result === true ? $sent++ : $failed++;
                $progress('running', "Envoi en cours : " . ($sent + $failed) . " / {$total}.");
            }

            $progress('done', "Invitations envoyées : {$sent}."
                . ($failed ? " Échecs : {$failed} (motif sur la ligne de chaque invité)." : '')
                . ($skipped ? " Sans téléphone : {$skipped}." : ''));
        } catch (\Throwable $e) {
            report($e);
            $progress('error', "Envoi interrompu par une erreur après {$sent} invitation(s). Relancez : les invités déjà contactés ne le seront pas deux fois.");
        } finally {
            $this->releaseLock($occasion->id, $token);
        }
    }

    /** Libère le verrou SEULEMENT s'il porte encore ce jeton (pas celui d'un envoi qui l'aurait repris). */
    private function releaseLock(int $occasionId, string $token): void
    {
        Occasion::whereKey($occasionId)
            ->where('invites_send_token', $token)
            ->update(['invites_sending_at' => null, 'invites_send_token' => null]);
    }

    private function publishProgress(int $occasionId, array $data): void
    {
        Cache::put(self::progressKey($occasionId), $data + ['at' => now()->toIso8601String()], now()->addDay());
    }

    /** Écart moyen entre deux envois (s), pour annoncer une durée réaliste. */
    private function averageGap(): float
    {
        $delay = (int) config('services.whatsapp.invite_delay');
        $jitter = (int) config('services.whatsapp.invite_jitter');
        $batchSize = (int) config('services.whatsapp.invite_batch_size');
        $batchPause = (int) config('services.whatsapp.invite_batch_pause');

        return $delay + $jitter / 2 + ($batchSize > 0 ? $batchPause / $batchSize : 0) + 3; // + durée d'un envoi
    }

    /**
     * Réponse d'erreur si le service WhatsApp n'est pas prêt à envoyer, null sinon.
     * `starting` : le service redémarre (garde-fou) — il suffit de patienter.
     */
    private function serviceUnavailable(): ?JsonResponse
    {
        try {
            $res = $this->composer->service()->timeout(10)->get('/status');
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'Service WhatsApp injoignable. Vérifiez qu’il tourne (Dokploy), puis réessayez.',
            ], 503);
        }

        $state = $res->successful() ? $res->json('state') : null;

        return match ($state) {
            'ready' => null,
            'starting' => response()->json([
                'message' => 'WhatsApp est en cours de démarrage. Réessayez dans une ou deux minutes.',
            ], 409),
            'qr', 'disconnected', 'auth_failure' => response()->json([
                'message' => 'WhatsApp n’est pas connecté. Le numéro d’envoi doit être relié (Plateforme → WhatsApp), puis réessayez.',
            ], 409),
            default => response()->json([
                'message' => 'Service WhatsApp indisponible (état : ' . ($state ?? 'inconnu') . '). Réessayez dans quelques minutes.',
            ], 503),
        };
    }

    /**
     * Interrompt l'envoi groupé en cours : on efface le verrou et son jeton, ce
     * que la boucle d'envoi détecte à son prochain tour (elle s'arrête alors
     * juste après l'invitation en cours). Sans effet s'il n'y a aucun envoi.
     */
    public function stopAll(Occasion $occasion, Request $request): JsonResponse
    {
        abort_if($occasion->organization_id !== $request->user()->organization_id, 404);

        $cleared = Occasion::whereKey($occasion->id)
            ->whereNotNull('invites_sending_at')
            ->update(['invites_sending_at' => null, 'invites_send_token' => null]);

        return response()->json([
            'stopped' => $cleared > 0,
            'message' => $cleared > 0
                ? 'Arrêt demandé. L’envoi s’interrompt juste après l’invitation en cours.'
                : 'Aucun envoi en cours à interrompre.',
        ]);
    }

    /**
     * Aperçu composé du carton (fond téléversé + QR + nom) sans envoyer ni
     * modifier de statut. Utilise un vrai invité si l'occasion en a un (rendu
     * représentatif), sinon un invité factice. Fonctionne même si WhatsApp
     * n'est pas connecté (le service ne rend que l'image).
     */
    public function preview(Occasion $occasion, Request $request): \Symfony\Component\HttpFoundation\Response
    {
        abort_if($occasion->organization_id !== $request->user()->organization_id, 404);

        $sample     = $occasion->guests()->with('table')->orderBy('name')->first();
        $guestName  = $sample?->name ?: 'Marie Exemple';
        $tableLabel = $sample ? $this->composer->tableLabel($sample) : 'Table 1';
        $token      = $sample?->token ?: (string) \Illuminate\Support\Str::uuid();

        $payload = $this->composer->payload($occasion, $guestName, $tableLabel, $token);

        try {
            $res = $this->composer->service()->timeout(60)->post('/preview-invitation', $payload);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Service WhatsApp injoignable.'], 503);
        }

        if (! $res->successful()) {
            return response()->json(['message' => "Échec de la génération de l'aperçu."], 502);
        }

        $contentType = $occasion->invitationIsPdf() ? 'application/pdf' : 'image/png';
        return response($res->body(), 200)->header('Content-Type', $contentType);
    }

    /** (Re)envoie l'invitation à un invité précis. */
    public function sendOne(Guest $guest, Request $request): JsonResponse
    {
        abort_if($guest->organization_id !== $request->user()->organization_id, 404);

        if (! $guest->phone) {
            return response()->json(['message' => 'Cet invité n’a pas de numéro de téléphone.'], 422);
        }

        $guest->loadMissing('table', 'occasion');
        if ($blocked = $this->linkUnavailable($guest->occasion)) {
            return $blocked;
        }
        // Requête web : rester sous la coupure du serveur web (99 s).
        $result = $this->dispatch($guest->occasion, $guest, 85);

        return match ($result) {
            'not_ready' => response()->json(['message' => 'WhatsApp n’est pas connecté. Liez le compte depuis les Réglages.'], 409),
            'offline'   => response()->json(['message' => 'Service WhatsApp injoignable.'], 503),
            true        => response()->json(['sent' => true, 'message' => "Invitation envoyée à {$guest->name}."]),
            default     => response()->json(['sent' => false, 'message' => $guest->invite_error ?: "Échec de l'envoi."], 502),
        };
    }

    /**
     * Les modes « lien » exigent une adresse publique du site : sans elle, le
     * lien serait injoignable pour l'invité. On bloque l'envoi avec un message
     * clair plutôt que d'envoyer un message vide (mode lien seul) ou de retirer
     * le lien en silence (mode les deux).
     */
    private function linkUnavailable(Occasion $occasion): ?JsonResponse
    {
        if ($occasion->sendsInvitationLink() && InvitationComposer::publicBaseUrl() === null) {
            return response()->json([
                'message' => 'L’envoi par lien nécessite l’adresse publique du site (FRONTEND_URL). '
                    . 'Configurez-la ou choisissez l’envoi en PDF.',
            ], 422);
        }

        return null;
    }

    /**
     * Envoie une invitation et met à jour le statut de l'invité.
     * Retour : true (ok) | false (échec applicatif) | 'not_ready' | 'offline'.
     */
    private function dispatch(Occasion $occasion, Guest $guest, int $timeout = 120): bool|string
    {
        $delivery = $occasion->invitationDelivery();

        // Le carton n'est composé que s'il part en pièce jointe : en mode lien
        // seul, l'invité le consulte (et le télécharge) depuis sa page.
        $payload = $delivery === 'link' ? [] : $this->composer->guestPayload($guest);

        $payload += [
            'phone'    => $guest->phone,
            'org'      => $occasion->organization->name,
            'eventName' => $occasion->name,
            'guestName' => $guest->name,
            'dateText' => $this->composer->dateText($occasion),
            'location' => $occasion->fullLocation(),
            'tableLabel' => $this->composer->tableLabel($guest),
            'delivery' => $delivery,
            // Page personnelle de l'invité : carton en ligne, QR d'accès,
            // téléchargement du PDF et confirmation de présence. Omise tant que
            // le site n'a pas d'URL publique (jamais de lien localhost).
            'invitationUrl' => $this->composer->guestUrl($guest),
            // Mot personnalisé de l'organisateur, ajouté à la légende automatique.
            'customMessage' => $occasion->invitation_message,
        ];
        // Ancien nom du lien, conservé pour un service WhatsApp pas encore mis à jour.
        $payload['rsvpUrl'] = $payload['invitationUrl'];

        try {
            $res = $this->composer->service()->timeout($timeout)->post('/send-invitation', $payload);
        } catch (ConnectionException) {
            return 'offline';
        }

        if ($res->status() === 409) {
            return 'not_ready';
        }

        if ($res->successful() && ($res->json('sent') === true)) {
            $guest->forceFill([
                'invite_status' => 'sent',
                'invited_at'    => now(),
                'invite_error'  => null,
            ])->save();
            return true;
        }

        $guest->forceFill([
            'invite_status' => 'failed',
            'invite_error'  => \Illuminate\Support\Str::limit($res->json('message') ?? 'Échec inconnu.', 190),
        ])->save();
        return false;
    }
}
