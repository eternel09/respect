<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AppDistributionController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\BadgeController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\MemberCardController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\NetworkController;
use App\Http\Controllers\Api\NetworkJoinController;
use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\OccasionController;
use App\Http\Controllers\Api\OccasionInvitationController;
use App\Http\Controllers\Api\OccasionScanController;
use App\Http\Controllers\Api\OccasionTableController;
use App\Http\Controllers\Api\OccasionTeamController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\OrganizationModuleController;
use App\Http\Controllers\Api\PublicRegistrationController;
use App\Http\Controllers\Api\RsvpController;
use App\Http\Controllers\Api\OrganizationSettingsController;
use App\Http\Controllers\Api\SubOrganizationController;
use App\Http\Controllers\Api\QrCodeController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ScanController;
use App\Http\Controllers\Api\WhatsAppController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::post('/onboarding', [OnboardingController::class, 'store']);
Route::post('/attendance', [AttendanceController::class, 'store']);
Route::get('/events/public', [EventController::class, 'public']);

// Téléchargement de badges (navigation native ; auth par token en query)
Route::get('/download/badge/{member}', [BadgeController::class, 'single']);
Route::get('/download/badges', [BadgeController::class, 'batch']);
Route::get('/download/badges-blank', [BadgeController::class, 'blankBatch']);
Route::get('/download/card/{member}', [MemberCardController::class, 'single']);
Route::get('/download/cards', [MemberCardController::class, 'batch']);

// Liste PDF des invités déjà contactés d'une occasion (auth par token en query)
Route::get('/download/occasions/{occasion}/invited-guests', [\App\Http\Controllers\Api\OccasionExportController::class, 'invitedGuestsPdf']);
Route::get('/download/occasions/{occasion}/rsvp-report', [\App\Http\Controllers\Api\OccasionExportController::class, 'rsvpReport']);

// APK de l'app scanner (public : lien partagé au staff)
Route::get('/download/app', [AppDistributionController::class, 'latest']);

// Portail public : demande d'impression de cartes de service (prospect sans compte)
Route::post('/public/card-print-requests', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'publicStore'])->middleware('throttle:card-portal');
// Suivi public d'une demande par son numéro de ticket (jeton non devinable)
Route::get('/public/card-print-requests/{token}', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'publicShow'])->middleware('throttle:card-tracking');

// Admin auth — anti-bruteforce : limiteur nommé « login » (AppServiceProvider)
Route::post('/admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:login');
// Mot de passe oublié : lien de réinitialisation par e-mail (public, limité)
Route::post('/admin/forgot-password', [AdminAuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
Route::post('/admin/reset-password', [AdminAuthController::class, 'resetPassword'])->middleware('throttle:password-reset');

// Auto-inscription publique d'un organisateur (crée son espace + admin)
Route::post('/register', [PublicRegistrationController::class, 'store'])->middleware('throttle:6,1');

// Rejoindre un réseau via lien d'invitation : auto-inscription d'une sous-organisation
Route::get('/register/network/{token}', [NetworkJoinController::class, 'show'])->middleware('throttle:30,1');
Route::post('/register/network/{token}', [NetworkJoinController::class, 'store'])->middleware('throttle:6,1');

// Confirmation de présence (RSVP) — page publique ouverte par l'invité via son jeton
Route::get('/rsvp/{token}', [RsvpController::class, 'show'])->middleware('throttle:60,1');
Route::post('/rsvp/{token}', [RsvpController::class, 'store'])->middleware('throttle:20,1');
// L'événement au format agenda (.ics), pour le bouton « Agenda » de la page invité.
Route::get('/rsvp/{token}/calendar.ics', [RsvpController::class, 'calendar'])->middleware('throttle:30,1');
Route::get('/rsvp/{token}/carton', [RsvpController::class, 'carton'])->middleware('throttle:30,1');

// Billetterie publique — vitrine, achat, suivi et e-billets (par jeton)
Route::get('/public/occasions/{occasion}/tickets', [\App\Http\Controllers\Api\TicketOrderController::class, 'storefront'])->middleware('throttle:60,1');
Route::post('/public/occasions/{occasion}/orders', [\App\Http\Controllers\Api\TicketOrderController::class, 'storePublic'])->middleware('throttle:20,1');
Route::get('/public/orders/{token}', [\App\Http\Controllers\Api\TicketOrderController::class, 'showPublic'])->middleware('throttle:60,1');
Route::get('/download/orders/{token}/tickets', [\App\Http\Controllers\Api\TicketExportController::class, 'orderTickets']);

// Billetterie autonome — catalogue public, page d'un événement (adresse lisible
// ou numéro), achat ; retours de paiement (agrégateur ; page de test).
Route::get('/public/ticketing/events', [\App\Http\Controllers\Api\PublicTicketingController::class, 'index'])->middleware('throttle:60,1');
Route::get('/public/ticketing/events/{key}', [\App\Http\Controllers\Api\PublicTicketingController::class, 'show'])->middleware('throttle:60,1');
Route::post('/public/ticketing/events/{key}/orders', [\App\Http\Controllers\Api\PublicTicketingController::class, 'order'])->middleware('throttle:20,1');
Route::post('/public/payments/{provider}/callback', [\App\Http\Controllers\Api\PaymentController::class, 'callback'])->middleware('throttle:120,1');
Route::get('/public/payments/sandbox/{token}', [\App\Http\Controllers\Api\PaymentController::class, 'sandboxShow'])->middleware('throttle:60,1');
Route::post('/public/payments/sandbox/{token}', [\App\Http\Controllers\Api\PaymentController::class, 'sandboxComplete'])->middleware('throttle:20,1');

// Protected routes (authenticated)
// ConfineEventAgent confine les « agents d'événement » (users.occasion_id défini)
// à leur seul événement ; sans effet sur les utilisateurs d'organisation.
Route::middleware(['auth:sanctum', \App\Http\Middleware\ConfineEventAgent::class])->group(function () {
    // Accessible à tout utilisateur authentifié (tous rôles)
    Route::post('/admin/logout', [AdminAuthController::class, 'logout']);
    Route::get('/admin/me', [AdminAuthController::class, 'me']);
    // Changer son propre mot de passe (tous rôles)
    Route::post('/admin/me/password', [AdminAuthController::class, 'changePassword']);

    // Plateforme — gestion des organisations & de l'équipe (super-admin seul)
    Route::middleware('role:super_admin')->group(function () {
        Route::get('/admin/organizations', [OrganizationController::class, 'index']);
        Route::post('/admin/organizations', [OrganizationController::class, 'store']);
        // Demande de cartes → organisation cliente (personnel joint importé)
        Route::post('/admin/print-requests/{cardPrintRequest}/convert', [\App\Http\Controllers\Api\CardPrintRequestConversionController::class, 'convert']);

        // Numéro WhatsApp d'envoi de la plateforme : liaison réservée au super-admin
        Route::post('/admin/platform/whatsapp/logout', [WhatsAppController::class, 'logout']);

        // Équipe plateforme (utilisateurs internes : super-admin + opérateurs)
        Route::get('/admin/internal-users', [\App\Http\Controllers\Api\InternalUserController::class, 'index']);
        Route::post('/admin/internal-users', [\App\Http\Controllers\Api\InternalUserController::class, 'store']);
        Route::patch('/admin/internal-users/{user}', [\App\Http\Controllers\Api\InternalUserController::class, 'update']);
        Route::post('/admin/internal-users/{user}/password', [\App\Http\Controllers\Api\InternalUserController::class, 'resetPassword']);
        Route::patch('/admin/internal-users/{user}/active', [\App\Http\Controllers\Api\InternalUserController::class, 'setActive']);
        Route::delete('/admin/internal-users/{user}', [\App\Http\Controllers\Api\InternalUserController::class, 'destroy']);
    });

    // File des demandes d'impression : super-admin ET opérateurs (service opéré)
    Route::middleware('role:super_admin,operator')->group(function () {
        // État du numéro WhatsApp (QR remis au seul super-admin, cf. contrôleur)
        Route::get('/admin/platform/whatsapp', [WhatsAppController::class, 'status']);
        Route::get('/admin/print-requests', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'adminIndex']);
        Route::get('/admin/print-requests/export', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'export']);
        Route::get('/admin/print-requests/stats', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'stats']);
        Route::get('/admin/print-requests/{cardPrintRequest}/delivery-note', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'deliveryNote']);
        Route::get('/admin/print-requests/{cardPrintRequest}/events', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'events']);
        Route::post('/admin/print-requests/{cardPrintRequest}/notes', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'addNote']);
        Route::patch('/admin/print-requests/{cardPrintRequest}', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'updateStatus']);
        // Attribution à un collègue + équipe attribuable
        Route::patch('/admin/print-requests/{cardPrintRequest}/assign', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'assign']);
        Route::get('/admin/platform/team', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'team']);
        Route::get('/admin/print-requests/{cardPrintRequest}/staff', [\App\Http\Controllers\Api\CardPrintRequestConversionController::class, 'staff']);
        Route::get('/admin/print-requests/{cardPrintRequest}/cards', [MemberCardController::class, 'forPrintRequest']);
    });

    // Terrain — scan du QR personnel (app mobile staff)
    Route::middleware('role:admin,scanner')->group(function () {
        Route::get('/scan/events', [ScanController::class, 'events']);
        // Création d'événement depuis l'app scanner (même logique que le back-office)
        Route::post('/scan/events', [EventController::class, 'store']);
        Route::post('/scan', [ScanController::class, 'store']);
        Route::post('/scan/onboard', [ScanController::class, 'onboard']);
        Route::get('/scan/manifest', [ScanController::class, 'manifest']);
        Route::post('/scan/sync', [ScanController::class, 'sync']);

        // Accueil événementiel (agents) — scan des QR d'invités
        Route::get('/occasion-scan/occasions', [OccasionScanController::class, 'occasions']);
        Route::get('/occasion-scan/manifest', [OccasionScanController::class, 'manifest']);
        Route::post('/occasion-scan', [OccasionScanController::class, 'scan']);
        // Contrôle des e-billets à l'entrée
        Route::post('/occasion-scan/ticket', [\App\Http\Controllers\Api\TicketCheckinController::class, 'scan']);
    });

    // Paramètres de l'organisation (administrateur de l'org)
    Route::middleware('role:admin')->group(function () {
        Route::get('/admin/organization', [OrganizationSettingsController::class, 'show']);
        Route::post('/admin/organization', [OrganizationSettingsController::class, 'update']);
        Route::post('/admin/organization/card-design', [OrganizationSettingsController::class, 'uploadCardDesign']);
        Route::delete('/admin/organization/card-design', [OrganizationSettingsController::class, 'removeCardDesign']);
        // Entreprise : demander l'impression des cartes à l'opérateur + suivi
        Route::get('/admin/card-print-requests', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'index']);
        Route::post('/admin/card-print-requests', [\App\Http\Controllers\Api\CardPrintRequestController::class, 'store']);

        // Suite d'applications (modules) de l'organisation
        Route::get('/admin/modules', [OrganizationModuleController::class, 'index']);
        Route::put('/admin/modules', [OrganizationModuleController::class, 'update']);

        // Provisionnement des sous-organisations (admin de l'org mère)
        Route::get('/admin/sub-organizations', [SubOrganizationController::class, 'index']);
        Route::post('/admin/sub-organizations', [SubOrganizationController::class, 'store']);
        // Lien d'invitation réseau (générer / révoquer)
        Route::post('/admin/sub-organizations/invite', [SubOrganizationController::class, 'generateInvite']);
        Route::delete('/admin/sub-organizations/invite', [SubOrganizationController::class, 'revokeInvite']);

        // Équipe d'un événement : comptes agents confinés (accueil / invités)
        Route::get('/occasions/{occasion}/team', [OccasionTeamController::class, 'index']);
        Route::post('/occasions/{occasion}/team', [OccasionTeamController::class, 'store']);
        Route::delete('/occasion-team/{user}', [OccasionTeamController::class, 'destroy']);
    });

    // Back-office — gestion (administrateur & secrétaire)
    Route::middleware('role:admin,secretaire')->group(function () {
        Route::get('/admin/dashboard', [DashboardController::class, 'index']);
        // Vue consolidée du réseau (organisation mère uniquement)
        Route::get('/admin/network', [NetworkController::class, 'summary']);
        Route::get('/admin/notifications', [DashboardController::class, 'notifications']);

        Route::get('/admin/members', [MemberController::class, 'index']);
        Route::get('/admin/members/export', [MemberController::class, 'export']);
        Route::post('/admin/members', [MemberController::class, 'store']);
        Route::get('/admin/members/{member}', [MemberController::class, 'show']);
        Route::patch('/admin/members/{member}', [MemberController::class, 'update']);
        Route::get('/admin/members/{member}/qr', [MemberController::class, 'qr']);
        Route::post('/admin/badges/blank', [BadgeController::class, 'createBlankBatch']);

        // Carte de membre sur WhatsApp (service whatsapp-web.js)
        Route::get('/admin/whatsapp/status', [WhatsAppController::class, 'status']);
        Route::post('/admin/members/{member}/whatsapp-card', [WhatsAppController::class, 'sendCard']);

        Route::get('/admin/attendances', [AttendanceController::class, 'index']);
        Route::get('/admin/attendances/today', [AttendanceController::class, 'today']);

        Route::get('/admin/events', [EventController::class, 'index']);
        Route::post('/admin/events', [EventController::class, 'store']);
        Route::get('/admin/events/{event}', [EventController::class, 'show']);
        Route::delete('/admin/events/{event}', [EventController::class, 'destroy']);

        Route::get('/admin/reports', [ReportController::class, 'generate']);
        Route::get('/admin/qrcodes', [QrCodeController::class, 'index']);

        // ── Module « Événements ponctuels » (occasions) ──────────────────
        Route::get('/occasions', [OccasionController::class, 'index']);
        Route::post('/occasions', [OccasionController::class, 'store']);
        Route::get('/occasions/{occasion}', [OccasionController::class, 'show']);
        Route::put('/occasions/{occasion}', [OccasionController::class, 'update']);
        Route::delete('/occasions/{occasion}', [OccasionController::class, 'destroy']);
        // Carton d'invitation personnalisé (image de fond, QR + nom superposés)
        Route::post('/occasions/{occasion}/invitation-bg', [OccasionController::class, 'uploadInvitation']);
        Route::delete('/occasions/{occasion}/invitation-bg', [OccasionController::class, 'removeInvitation']);
        Route::post('/occasions/{occasion}/ticket-design', [OccasionController::class, 'uploadTicketDesign']);
        Route::delete('/occasions/{occasion}/ticket-design', [OccasionController::class, 'removeTicketDesign']);
        // Message d'accompagnement WhatsApp (ajouté à la légende automatique)
        Route::put('/occasions/{occasion}/invitation-message', [OccasionController::class, 'updateInvitationMessage']);
        Route::put('/occasions/{occasion}/invitation-delivery', [OccasionController::class, 'updateInvitationDelivery']);
        Route::put('/occasions/{occasion}/day-reminder', [OccasionController::class, 'updateDayReminder']);
        // Design de l'invitation en ligne (palette, polices, cachet, carte) + photo de couverture
        Route::put('/occasions/{occasion}/invitation-theme', [OccasionController::class, 'updateInvitationTheme']);
        Route::post('/occasions/{occasion}/invitation-cover', [OccasionController::class, 'uploadInvitationCover']);
        Route::delete('/occasions/{occasion}/invitation-cover', [OccasionController::class, 'removeInvitationCover']);
        // Modèle « faire-part » : textes et galerie de photos du couple
        Route::put('/occasions/{occasion}/invitation-content', [OccasionController::class, 'updateInvitationContent']);
        Route::post('/occasions/{occasion}/invitation-music', [OccasionController::class, 'uploadInvitationMusic']);
        Route::delete('/occasions/{occasion}/invitation-music', [OccasionController::class, 'removeInvitationMusic']);
        Route::post('/occasions/{occasion}/invitation-photos', [OccasionController::class, 'addInvitationPhoto']);
        Route::delete('/occasions/{occasion}/invitation-photos/{index}', [OccasionController::class, 'removeInvitationPhoto'])->whereNumber('index');
        // Aperçu composé (fond + QR + nom d'un invité d'exemple) — ne renvoie qu'une image
        Route::get('/occasions/{occasion}/invitation-preview', [OccasionInvitationController::class, 'preview']);
        // Vidéo du couple (montrée sur la page de confirmation RSVP)
        Route::post('/occasions/{occasion}/rsvp-video', [OccasionController::class, 'uploadRsvpVideo']);
        Route::delete('/occasions/{occasion}/rsvp-video', [OccasionController::class, 'removeRsvpVideo']);
        // Plan de salle
        Route::post('/occasions/{occasion}/tables', [OccasionTableController::class, 'store']);
        Route::post('/occasions/{occasion}/tables/bulk', [OccasionTableController::class, 'bulkStore']);
        Route::put('/occasion-tables/{occasionTable}', [OccasionTableController::class, 'update']);
        Route::delete('/occasion-tables/{occasionTable}', [OccasionTableController::class, 'destroy']);
        // Invités
        Route::post('/occasions/{occasion}/guests', [GuestController::class, 'store']);
        Route::post('/occasions/{occasion}/guests/bulk', [GuestController::class, 'bulkStore']);
        Route::post('/occasions/{occasion}/guests/bulk-delete', [GuestController::class, 'bulkDestroy']);
        Route::post('/occasions/{occasion}/guests/bulk-mark-invited', [GuestController::class, 'bulkMarkInvited']);
        Route::put('/guests/{guest}', [GuestController::class, 'update']);
        Route::delete('/guests/{guest}', [GuestController::class, 'destroy']);
        // Invitations WhatsApp (QR + carte)
        Route::post('/occasions/{occasion}/send-invitations', [OccasionInvitationController::class, 'sendAll']);
        Route::post('/occasions/{occasion}/stop-invitations', [OccasionInvitationController::class, 'stopAll']);
        Route::post('/guests/{guest}/invite', [OccasionInvitationController::class, 'sendOne']);

        // ── Billetterie autonome : tableau de bord pro et publication ─────
        Route::get('/ticketing/dashboard', [\App\Http\Controllers\Api\TicketingDashboardController::class, 'index']);
        Route::get('/ticketing/events', [\App\Http\Controllers\Api\TicketingDashboardController::class, 'events']);
        Route::post('/ticketing/events/{occasion}/publish', [\App\Http\Controllers\Api\TicketingEventController::class, 'publish']);
        Route::post('/ticketing/events/{occasion}/unpublish', [\App\Http\Controllers\Api\TicketingEventController::class, 'unpublish']);
        Route::post('/ticketing/events/{occasion}/poster', [\App\Http\Controllers\Api\TicketingEventController::class, 'uploadPoster']);
        Route::delete('/ticketing/events/{occasion}/poster', [\App\Http\Controllers\Api\TicketingEventController::class, 'removePoster']);

        // ── Billetterie en ligne (organisateur) ──────────────────────────
        Route::get('/occasions/{occasion}/ticket-types', [\App\Http\Controllers\Api\TicketTypeController::class, 'index']);
        Route::post('/occasions/{occasion}/ticket-types', [\App\Http\Controllers\Api\TicketTypeController::class, 'store']);
        Route::put('/ticket-types/{ticketType}', [\App\Http\Controllers\Api\TicketTypeController::class, 'update']);
        Route::delete('/ticket-types/{ticketType}', [\App\Http\Controllers\Api\TicketTypeController::class, 'destroy']);
        Route::get('/occasions/{occasion}/orders', [\App\Http\Controllers\Api\TicketOrderController::class, 'index']);
        Route::post('/occasions/{occasion}/orders/manual', [\App\Http\Controllers\Api\TicketOrderController::class, 'storeManual']);
        Route::get('/ticket-orders/{ticketOrder}', [\App\Http\Controllers\Api\TicketOrderController::class, 'show']);
        Route::post('/ticket-orders/{ticketOrder}/mark-paid', [\App\Http\Controllers\Api\TicketOrderController::class, 'markPaid']);
        Route::post('/ticket-orders/{ticketOrder}/cancel', [\App\Http\Controllers\Api\TicketOrderController::class, 'cancel']);
    });
});
