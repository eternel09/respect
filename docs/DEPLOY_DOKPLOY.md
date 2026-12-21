# Déploiement Signiq sur Dokploy

Signiq = 4 composants : **PostgreSQL**, **backend** (Laravel), **frontend** (React), **whatsapp** (Node/Chromium).
Tous déployés depuis le **même repo GitHub**, branche `main`.

Remplace `tondomaine.cd` par ton vrai domaine partout.

```
app.tondomaine.cd   → frontend
api.tondomaine.cd   → backend
whatsapp            → service interne (pas de domaine public)
```

---

## 0. Prérequis
- Un projet Dokploy (https://dokploy.saas.cd) connecté à GitHub (`eternel09/respect`).
- DNS : deux enregistrements **A** (`app`, `api`) pointant vers l'IP du serveur Dokploy.
- En local, génère la clé Laravel : `php artisan key:generate --show` → garde la valeur `base64:...`.
- Génère une clé WhatsApp : `openssl rand -hex 24`.

## 1. Base de données PostgreSQL
Déjà provisionnée. Récupère : host, port (5432), database, user, password.
> Le host interne Dokploy est le nom du service DB (utilisable par le backend sur le réseau interne).

## 2. Application « whatsapp » (à créer en premier — le backend en dépend)
- **Create Application** → source GitHub `eternel09/respect`, branche `main`.
- **Build Type : Dockerfile**, *Docker Context Path* = `whatsapp` (Dockerfile Path = `whatsapp/Dockerfile`).
- **Environment** : voir `whatsapp/.env.production.example` (`PORT=3001`, `API_KEY=<clé openssl>`).
- **Volumes** : monte un volume persistant sur `/app/.wwebjs_auth` (⚠️ sinon re-scan du QR à chaque déploiement).
- **Pas de domaine** (service interne). Note son nom de service (ex. `whatsapp`) → sert au backend.
- **Deploy**. Au premier boot, logs → « connexion à WhatsApp Web… ». La liaison se fera depuis le back-office (étape 6).

## 3. Application « backend »
- Nouvelle application, même repo/branche `main`.
- **Build Type : Dockerfile**, *Context Path* = `backend`.
- **Environment** : copie `backend/.env.production.example` et renseigne :
  - `APP_KEY=base64:...`
  - `APP_URL=https://api.tondomaine.cd`
  - `DB_*` (étape 1)
  - `CORS_ALLOWED_ORIGINS=https://app.tondomaine.cd`
  - `WHATSAPP_SERVICE_URL=http://whatsapp:3001` (nom de service de l'étape 2)
  - `WHATSAPP_SERVICE_KEY=<même valeur que API_KEY du service whatsapp>`
  - `FRONTEND_URL=https://app.tondomaine.cd` — adresse du front, utilisée dans les liens des
    e-mails (suivi de demande, connexion, **mot de passe oublié**). Sans elle, les liens pointent
    vers `localhost`.
  - **E-mails (SMTP)** — sans ces variables, aucun e-mail ne part (ils sont seulement journalisés) :
    `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT` (587), `MAIL_USERNAME`, `MAIL_PASSWORD`,
    `MAIL_SCHEME` (vide pour STARTTLS sur 587, `smtps` pour 465), `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`.
  - `SUPERADMIN_EMAIL` / `SUPERADMIN_PASSWORD` — premier super-admin (créé par le seed). À la
    première connexion, chacun choisit ensuite son mot de passe depuis l'application.
- **Domaine** : `api.tondomaine.cd`, **port conteneur = 8080**, HTTPS/Let's Encrypt activé.
- **Deploy**. La migration s'exécute automatiquement au démarrage (`AUTORUN_LARAVEL_MIGRATION`).
- **Seed initial** (une seule fois) via le terminal Dokploy du conteneur :
  `php artisan db:seed --force` (crée le super-admin / comptes de départ).

## 4. Application « frontend »
- Nouvelle application, même repo/branche `main`.
- **Build Type : Dockerfile**, *Context Path* = `frontend`.
- **Build Args** (⚠️ au build, pas au runtime) : `VITE_API_URL=https://api.tondomaine.cd`
- **Domaine** : `app.tondomaine.cd`, **port conteneur = 80**, HTTPS activé.
- **Deploy**.

## 5. Vérifications
- `https://api.tondomaine.cd/api/events/public` → renvoie du JSON.
- `https://app.tondomaine.cd` → écran de connexion Signiq.
- Connexion admin → le tableau de bord charge (pas d'erreur CORS dans la console).
- Génère un badge / une carte → le PDF se télécharge.

## 6. Liaison WhatsApp (une fois)
- Back-office → **Réglages** → section WhatsApp → un **QR de liaison** s'affiche.
- Sur le téléphone WhatsApp de l'organisation : Appareils connectés → scanner le QR.
- La pastille passe au vert → l'envoi des cartes/invitations fonctionne.

## 6 bis. Tâches planifiées
Le service `scheduler` du `docker-compose.yml` (même image que le backend, commande
`php artisan schedule:work`) démarre avec la pile. Il envoie notamment le **rappel WhatsApp du
jour J** aux invités (9 h, heure de Kinshasa ; option à activer par événement) — il lui faut
`FRONTEND_URL` (le lien de l'invitation) et le service WhatsApp connecté. Vérification depuis le
terminal du backend : `php artisan schedule:list`.

## 6 ter. Billetterie autonome (paiement en ligne)
- Vitrine publique : `https://<domaine>/billetterie` (catalogue) ; espace organisateur :
  `/pro/billetterie` (module « Billetterie » coché à l'inscription ou dans Applications).
- **Paiement** (`PAYMENT_GATEWAY`) :
  - `manual` (défaut) : l'achat en ligne **réserve** les billets ; l'organisateur valide le
    paiement à la main (« Marquer payé »), les e-billets partent alors.
  - `sandbox` + `PAYMENT_SANDBOX=true` : paiement en ligne **simulé** (page de test « Payer /
    Simuler un refus »). **Recette uniquement** — ne jamais activer en production réelle :
    n'importe qui obtiendrait des billets sans payer. Sans `PAYMENT_SANDBOX=true`, la valeur
    `sandbox` retombe sur `manual`.
  - Agrégateur réel (FlexPay, MaxiCash, CinetPay…) : un driver à ajouter dans
    `config/payments.php` une fois le compte marchand ouvert ; ses notifications arrivent sur
    `POST /api/public/payments/{fournisseur}/callback`.
- `PAYMENT_HOLD_MINUTES` (30 par défaut) : durée de réservation des places pendant un paiement
  en ligne. Passé ce délai, la commande est annulée et les places reviennent en vente
  (tâche `tickets:expire-orders` toutes les 5 min, via le service `scheduler`).

## 7. Redéploiements
- `git push` sur `main` → Dokploy redéploie (auto-deploy si activé).
- Les migrations passent automatiquement ; la session WhatsApp est conservée (volume).

---

## Dépannage
| Symptôme | Cause probable | Fix |
|---|---|---|
| Front : erreur CORS | `CORS_ALLOWED_ORIGINS` ≠ origine réelle du front | corriger la valeur + redeploy backend |
| Front appelle `/api` en local | `VITE_API_URL` non passé **en build arg** | le mettre dans Build Args (pas Env), rebuild |
| Backend 500 au boot | `APP_KEY` manquante ou DB injoignable | vérifier `APP_KEY` + `DB_*` |
| WhatsApp : re-scan à chaque deploy | volume `/app/.wwebjs_auth` absent | ajouter le volume persistant |
| Cartes : « Chromium » / timeout | Chromium non résolu | vérifier `PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium` |
| WhatsApp injoignable depuis backend | mauvaise URL interne | `WHATSAPP_SERVICE_URL` = `http://<nom-service>:3001` |
| Rappel du jour J non reçu | conteneur `scheduler` arrêté, option non activée sur l'événement, ou `FRONTEND_URL` absente | vérifier le conteneur `scheduler` (logs) et l'option dans la fiche de l'événement |

## Note — application mobile (Expo)
L'app scanner ne se déploie pas ici. Pour un APK de prod, builder avec l'URL
`https://api.tondomaine.cd` comme serveur par défaut (EAS Build / config Expo).
