# Compte rendu : ce qui a été fait, et ce qu'il faut savoir

Document de révision pour la démo et l'oral. Il décrit le travail fait sur chaque ticket, les choix
techniques à défendre, et les pièges rencontrés. État : **tickets 1 et 2 terminés et fusionnés** (PR 1 et 2),
ticket 3 réalisé (PR en revue).

---

## 1. Mode d'emploi rapide

| Besoin | Commande |
|---|---|
| Tout démarrer | `docker compose up` (ou `make up`) |
| Tests API | `docker compose exec api php bin/phpunit` |
| Tests et lint front | `docker compose exec front npm test -- --watch=false` puis `npm run lint` |
| Style PHP | `docker compose exec api vendor/bin/php-cs-fixer fix` |
| Démo de concurrence (ticket 1) | `bash scripts/concurrency-test.sh` |
| Démarrer le relais Stripe (ticket 2) | `docker compose --profile stripe up -d stripe` |
| Rejouer un webhook Stripe | `docker compose exec stripe stripe events resend <evt_id>` |
| Purger les paiements expirés | `docker compose exec api php bin/console app:registrations:expire` |
| Remettre en file les billets jamais partis | `docker compose exec api php bin/console app:tickets:dispatch-pending` |
| Voir / rejouer les messages en échec | `docker compose exec api php bin/console messenger:failed:show` puis `messenger:failed:retry` |

Comptes de démo : `user@eventflow.test` et `admin@eventflow.test`, mot de passe `password`
(plus `load1` à `load10@eventflow.test` pour le script de concurrence).

Adresses : front http://localhost:4200, API http://localhost:8000/api/docs, Mailpit http://localhost:8025,
RabbitMQ http://localhost:15672 (guest / guest).

---

## 2. Ticket 1 : inscription avec gestion de la jauge

**Objectif** : un membre s'inscrit à un événement sans jamais dépasser la capacité, même si plusieurs
personnes cliquent en même temps.

### Ce qui a été fait

- **Entité `Registration`** : utilisateur, événement, statut, date. Une contrainte d'unicité
  `(user_id, event_id)` interdit le doublon **dans la base**, pas seulement dans le code PHP.
- **Places restantes** : `Event.remainingPlaces = capacity - COUNT(inscriptions)`, exposé dans
  `GET /api/events` et `GET /api/events/{id}`.
- **API** (`/api/registrations`) :
  - `POST` : s'inscrire ;
  - `GET` : ne renvoie que **mes** inscriptions (extension de requête Doctrine) ;
  - `GET /{id}` et `DELETE /{id}` : 403 si l'inscription est celle d'un autre ;
  - annuler = supprimer la ligne, la place est libérée immédiatement.
- **Erreurs explicites, jamais de 500** : déjà inscrit (409), complet (409), événement passé (422).
- **Concurrence** : le processeur ouvre une transaction et verrouille la ligne de l'événement.
- **Front** : places restantes, « Complet », « ✓ Inscrit », boutons S'inscrire et Annuler, liste
  rafraîchie sans recharger la page, messages d'erreur de l'API affichés.
- **Tests** : 6 tests PHPUnit (inscription, jauge atteinte, doublon, événement passé, isolation des
  inscriptions, annulation).

### La concurrence en détail

```
BEGIN
SELECT ... FROM event WHERE id = ? FOR UPDATE      -- verrou : les autres attendent ici
SELECT COUNT(*) ... WHERE user_id = ? AND event_id = ?   -- doublon ?
SELECT COUNT(*) ... WHERE event_id = ?                   -- reste-t-il de la place ?
INSERT INTO registration ...
COMMIT                                              -- verrou relâché
```

Deux clics sur la dernière place : la seconde requête reste bloquée sur le `FOR UPDATE` jusqu'au
`COMMIT` de la première. Elle refait alors son `COUNT`, voit la place prise et reçoit un 409.
En `READ COMMITTED` (défaut de PostgreSQL), chaque requête voit les données validées au moment où elle
démarre, donc ce `COUNT` est à jour. Sans le verrou, les deux requêtes compteraient 2, insèreraient
chacune, et on aurait 4 inscrits pour 3 places.

La contrainte d'unicité est le filet de sécurité : si deux requêtes du même utilisateur passent, la
base refuse la seconde et l'API renvoie un 409.

**Démonstration** : `scripts/concurrency-test.sh` lance 10 inscriptions simultanées sur l'événement de
jauge 3. Résultat constant : **3 réponses 201 et 7 réponses 409**.

**SQLite** (branche `sqlite`, tests) ignore `FOR UPDATE`, mais n'autorise qu'un seul écrivain à la fois :
la jauge tient aussi, par un autre mécanisme (verrou de toute la base).

### Choix à défendre

- **`COUNT` plutôt qu'un compteur stocké** : toujours cohérent avec la réalité, aucune dérive possible.
  Coût : une requête de plus. Un compteur serait plus rapide mais peut se désynchroniser.
- **Verrou pessimiste plutôt qu'optimiste** : ici le conflit est probable et refuser une requête coûte
  peu. L'optimiste (numéro de version et nouvel essai) convient mieux quand les conflits sont rares.
- **Annuler = supprimer** : simple, mais on perd l'historique des annulations.

---

## 3. Ticket 2 : paiement Stripe et webhook

**Objectif** : payer sa place en ligne. Une inscription à un événement payant n'est confirmée que par
le webhook Stripe.

### Ce qui a été fait

- **Prix** : `Event.priceCents` (0 = gratuit, pas de passage par Stripe). Le concert de démo coûte 15 €.
- **Statuts** : `confirmed` (gratuit), `pending_payment`, `paid`. Une inscription en attente compte
  **déjà** dans la jauge.
- **Interface `PaymentGateway`** : le reste du code ne connaît pas Stripe. Les tests la remplacent par un
  faux, et changer de prestataire ne touche qu'une classe.
- **Stripe Checkout** : l'API crée la session, l'utilisateur est redirigé vers la page de Stripe.
- **Webhook** `POST /api/webhooks/stripe` : public, signature vérifiée, idempotent, réponse rapide.
- **Expiration** des paiements abandonnés.
- **Front** : prix affiché, redirection vers Stripe, « ⏳ Paiement en attente » avec heure limite et
  bouton « Payer maintenant », messages au retour de Stripe.
- **Tests** : 10 tests PHPUnit supplémentaires, sans appel réseau.

### Le trajet complet d'un paiement

```
Navigateur ─► Angular (proxy) ─► API ─► Base ─► API ─► Stripe API
     ▲                                                     │
     │ redirection                                         │ URL de paiement
     │                                                     ▼
Page Stripe Checkout ◄──────── 201 + checkoutUrl ──────── API
     │
     │ l'utilisateur paie
     ▼
   Stripe ──► webhook signé ──► API ──► Base (status = paid)
     │
     └──► redirection du navigateur vers /events?payment=success
```

1. Le navigateur appelle `POST /api/registrations` (JWT). Le proxy Angular relaie, le firewall JWT
   identifie l'utilisateur, API Platform appelle le processeur.
2. Transaction en base : verrou, vérifications, insertion en `pending_payment`, expiration à
   **35 minutes**. `COMMIT`.
3. **Après** le `COMMIT`, l'API appelle Stripe pour créer la session Checkout (montant, `client_reference_id`,
   `success_url`, `cancel_url`, expiration à **31 minutes**). Elle stocke l'id de session et l'URL.
4. L'API répond 201 avec `checkoutUrl`. Le front redirige vers `checkout.stripe.com`.
5. L'utilisateur paie sur la page de Stripe. Le serveur ne voit jamais le numéro de carte.
6. Stripe appelle le webhook (`checkout.session.completed`) avec l'en-tête `Stripe-Signature`.
   En développement, le conteneur Stripe CLI relaie vers l'API. En production, on déclare l'URL
   publique dans le tableau de bord Stripe.
7. L'API vérifie la signature, puis dans une transaction : événement déjà traité ? sinon retrouver
   l'inscription par l'id de session, la passer à `paid`, mémoriser l'événement. Réponse 200.
8. Pendant ce temps, le navigateur revient sur `/events?payment=success`. Le front affiche « Paiement
   reçu, confirmation en cours… » et recharge la liste toutes les 2 secondes (10 fois au plus) jusqu'à
   voir le statut `paid`.

### Pourquoi faire confiance au webhook plutôt qu'au navigateur

- L'URL de succès n'est **pas une preuve** : n'importe qui peut la taper à la main sans avoir payé.
- Le navigateur **peut ne jamais revenir** : onglet fermé, réseau coupé. L'utilisateur aurait payé sans
  être inscrit.
- Le webhook est un appel de **serveur à serveur**, indépendant de l'utilisateur.
- Stripe **rejoue** le webhook si l'API ne répond pas : on ne perd pas un paiement.

La page de retour n'est qu'un confort d'affichage. Le front ne décide jamais du statut.

### À quoi sert la signature

Le webhook est public (pas de JWT) : n'importe qui peut lui envoyer une requête. L'en-tête
`Stripe-Signature` contient `t=<horodatage>,v1=<HMAC-SHA256>`, calculé sur `horodatage.corps` avec le
secret du webhook (`whsec_...`), connu seulement de Stripe et de l'API. L'API recalcule et compare :

- **authenticité** : seul celui qui connaît le secret produit une signature valide ;
- **intégrité** : un corps modifié (montant, id de session) invalide la signature ;
- **fraîcheur** : l'horodatage est vérifié (5 minutes de tolérance), ce qui empêche de rejouer une
  requête interceptée.

Signature invalide ou absente : **400**. Si `STRIPE_WEBHOOK_SECRET` est **vide**, le webhook est refusé
(503). Sinon, un attaquant signerait un faux événement avec une clé vide et la vérification passerait.

### Idempotence

Stripe garantit « au moins une fois » : le même événement peut arriver deux fois. La table
`processed_stripe_event` a l'id de l'événement pour clé primaire. Le marquage « traité » et la mise à
jour de l'inscription sont dans la **même transaction** : si le traitement échoue, rien n'est mémorisé
et Stripe renverra l'événement. Deux copies simultanées : la clé primaire fait échouer la seconde
insertion, l'API répond 200. Vérifié avec `stripe events resend` : 200, un seul événement enregistré.

### Robustesse

- **Stripe injoignable ou clé absente** : 503 avec un message clair, l'inscription est supprimée (la
  place est libérée), l'utilisateur peut réessayer. Délai d'attente vers Stripe limité à 10 secondes.
- **Appel à Stripe après la transaction** : on ne garde jamais un verrou de base pendant un appel réseau.
- **Paiement abandonné** : la place est libérée à l'expiration, de trois façons : le comptage de la
  jauge ignore les inscriptions expirées (immédiat), le webhook `checkout.session.expired` supprime la
  ligne, et `app:registrations:expire` sert de secours si ce webhook est manqué.
- **Pourquoi 35 min pour l'inscription et 31 min pour Stripe** : la session Stripe expire avant notre
  réservation, donc quand la place est libérée plus personne ne peut la payer.
- **Réessai** : l'ancienne inscription expirée est supprimée automatiquement. Une inscription encore en
  attente donne un 409 explicite.

### Limites connues (à assumer à l'oral)

- Si le paiement arrive après la suppression de l'inscription (webhook manqué puis nettoyage), le client
  est débité sans place. Il n'y a pas de remboursement automatique.
- Annuler une inscription déjà payée ne rembourse pas.
- Le nettoyage `app:registrations:expire` n'est pas planifié automatiquement : il faudrait un cron ou le
  Scheduler Symfony. Les places restent néanmoins libres sans lui.
- Deux webhooks identiques exactement simultanés ne sont pas testés automatiquement, seulement le rejeu
  l'un après l'autre.

---

## 4. Ticket 3 : billet PDF avec QR code, par mail, en asynchrone

**Objectif** : dès qu'une inscription est confirmée (gratuite, ou payée), le participant reçoit son billet
en PDF par mail, sans que la requête HTTP ni le webhook Stripe attendent la génération ni l'envoi.

### Ce qui a été fait

- **Entité `Ticket`** : identifiant **UUID v4** (aléatoire, non devinable, c'est lui qui est encodé dans le QR),
  lié en 1-1 à l'inscription par une contrainte d'unicité, `sentAt` (date de remise du mail). Migration commitée.
- **`TicketIssuer`** : `issueFor()` crée le billet **dans la transaction** qui confirme l'inscription
  (`RegistrationProcessor` pour un événement gratuit, webhook pour le passage à `paid`) ; `dispatch()` dépose le
  message **après le commit**.
- **Message `App\Message\GenerateTicket(registrationId)`** : seulement l'id, routé vers `async` (RabbitMQ).
- **`GenerateTicketHandler`** (exécuté par le worker) : charge l'inscription, génère le QR (endroid, SVG : pas besoin
  de l'extension GD) et le PDF (dompdf, template `templates/ticket/ticket.html.twig`), l'écrit dans
  `var/tickets/<env>/<uuid>.pdf`, envoie le mail avec le PDF en pièce jointe, puis pose `sentAt`.
- **Téléchargement** : `GET /api/tickets/{id}/pdf` sert le fichier déjà produit (rien n'est généré dans la requête).
  403 pour le billet d'un autre, 401 sans jeton, 404 si inconnu, 409 si le PDF n'est pas encore prêt.
  L'API expose `ticketId` dans `/api/registrations`. Le front a un bouton « Télécharger mon billet » (appel
  authentifié en blob : le JWT ne passe jamais dans une URL).
- **Rattrapage** : `app:tickets:dispatch-pending` remet en file les billets sans `sentAt`.
- **Tests** : 12 tests PHPUnit (message déposé dans `async`, un seul message pour 3 webhooks, broker en panne,
  PDF non vide + mail avec pièce jointe, double traitement, inscription annulée, téléchargement 200/401/403/404/409,
  commande de rattrapage) et 1 test Angular.

### Le trajet d'un message

```
Navigateur ─► POST /api/registrations ─► API : BEGIN ... INSERT registration + INSERT ticket ... COMMIT
                                              │
   (ou Stripe ─► webhook ─► API : paid + ticket, même transaction)
                                              │ après le COMMIT : bus->dispatch(GenerateTicket(id))
                                              ▼
                                  RabbitMQ  file « messages » (transport async)
                                              │ messenger:consume async  (conteneur worker)
                                              ▼
              GenerateTicketHandler : charge l'inscription ─► QR + PDF (var/tickets) ─► mailer->send()
                                              │ le mail est lui aussi un message (SendEmailMessage, routé async)
                                              ▼
                                  RabbitMQ ─► worker ─► SMTP ─► Mailpit (http://localhost:8025)
```

La requête HTTP répond dès le dépôt du message (de l'ordre de 0,4 s pour une inscription gratuite). Le message
ne porte que l'id : le handler relit l'état réel (une inscription annulée entre-temps est ignorée).

### Pas de doublon

- **Billet** : unique par inscription (contrainte en base + `issueFor` qui réutilise l'existant). Trois webhooks pour
  la même session (même événement rejoué, ou deux événements différents) : un seul billet, un seul message.
- **Message retraité** : le handler regarde `sentAt`. S'il est posé, il ne fait rien. Le PDF déjà écrit lors d'une
  tentative précédente est réutilisé (il ne change pas).
- Garantie de Messenger : « au moins une fois ». Cas résiduel assumé : si le worker plante exactement entre
  l'envoi du mail et l'écriture de `sentAt`, un second mail **du même billet** (même UUID, même PDF) peut partir.
  Jamais deux billets différents.

### Ce qui se passe quand un maillon tombe (démontré en vrai)

| Panne | Comportement | Reprise |
|---|---|---|
| **Worker arrêté** (`docker compose stop worker`) | Les inscriptions répondent toujours 201. Les messages s'accumulent dans RabbitMQ (2 messages prêts dans la file, visibles sur http://localhost:15672). | `docker compose start worker` : tout est traité, les 2 mails arrivent dans Mailpit. |
| **Mailpit / SMTP arrêté** | Le `SendEmailMessage` échoue : 3 retries espacés (2 s, 6 s, 18 s : `retry_strategy`), puis le message passe dans la file `failed` (`messenger:failed:show`). L'inscription n'est pas affectée. | `docker compose start mailpit` puis `php bin/console messenger:failed:retry --force` : le billet arrive avec son PDF. |
| **RabbitMQ arrêté** pendant une inscription | L'inscription **réussit** (201) et le billet existe en base avec `sentAt` vide. L'échec du dépôt est journalisé (niveau error), pas propagé. La réponse met environ 4 s (attente de connexion au broker). | Après le redémarrage de RabbitMQ : `app:tickets:dispatch-pending` remet le billet en file, le mail arrive. Le worker redémarre seul (`restart: unless-stopped`). |

### Choix à défendre

- **Pourquoi créer le billet avant le message, dans la transaction** : le billet fait partie de l'état
  « inscription confirmée », donc il doit être atomique avec lui. Il est idempotent et ne dépend d'aucun service
  externe. Seul le travail lent ou faillible (PDF, SMTP) part en asynchrone.
- **RabbitMQ en panne : pourquoi ne pas refuser l'inscription ?** La place est déjà prise en base ; refuser
  pour un mail qui peut partir plus tard serait disproportionné. Pour le webhook c'est encore plus net : le
  client a **payé**, et l'événement Stripe est déjà marqué traité, donc renvoyer une erreur n'apporterait rien
  (Stripe rejouerait un événement qui ne ferait plus rien). Disponibilité de la confirmation avant livraison
  immédiate du mail, avec un rattrapage explicite.
- **Alternative écartée : outbox transactionnelle** (message écrit en base dans la transaction, puis relayé).
  Plus robuste (aucun trou), mais plus lourde. La commande de rattrapage couvre le trou à moindre coût.
- **PDF stocké dans `var/` (volume partagé api/worker)** plutôt que régénéré à la demande : le téléchargement
  reste rapide et ne fait jamais le travail du worker dans une requête HTTP. En production : stockage objet.
- **QR en SVG** : net à toute taille et l'image PHP n'a pas l'extension GD. Le QR contient l'UUID du billet.
- **`assertQueuedEmailCount` plutôt que `assertEmailCount`** dans le test du handler : le mail est lui-même routé vers
  `async`, il est donc « en file » au moment de l'assertion, pas encore envoyé.

### Limites connues

- `app:tickets:dispatch-pending` n'est pas planifiée (cron ou Scheduler Symfony à prévoir).
- Pas de lecture du QR à l'entrée (ticket bonus). Annuler une inscription supprime le billet (cascade) ; un
  ancien PDF reste dans `var/tickets` (nettoyage non fait).
- Le fichier PDF est sur un volume local : plusieurs serveurs web nécessiteraient un stockage partagé.

---

## 5. Pièges rencontrés (utile pour la démo)

1. **Les tests écrasaient la base de dev.** Dans le conteneur, la variable `DATABASE_URL` de Docker
   (PostgreSQL) l'emportait sur `.env.test`, et chaque lancement des tests vidait la base de dev. Corrigé
   en forçant SQLite dans `api/phpunit.dist.xml`.
2. **Secrets.** Les clés Stripe vont **uniquement** dans `api/.env.local` (clé secrète et secret du
   webhook) et dans le `.env` racine (`STRIPE_API_KEY`, pour le conteneur Stripe CLI). Ces deux fichiers
   sont ignorés par Git. Jamais dans `api/.env`, qui est commité. Ces fichiers sont à **copier** depuis
   les exemples, pas à renommer : `api/.env.test` est indispensable aux tests.
3. **Stripe CLI** : sa version récente refuse de démarrer sans `--events`. `compose.yaml` relaie
   uniquement `checkout.session.completed` et `checkout.session.expired`.
4. **Identifiants d'événements** : ils changent si la base est recréée. Le script de concurrence retrouve
   donc l'événement par son titre, pas par son id.
5. **Après un changement du code des handlers** (ticket 3), le worker ne recharge pas tout seul :
   `docker compose restart worker`.
7. **Les tests lisent la file en mémoire** : chaque `createClient()` redémarre le noyau et donc le transport
   `in-memory`. Pour compter les messages d'une série de requêtes, compter après chaque requête.
6. **Clone propre** : la démo se fait depuis un clone vierge (`docker compose down -v && docker compose up`).
   Les migrations sont commitées. Les clés Stripe doivent être recréées dans `api/.env.local`.

---

## 6. Questions probables à l'oral

- *Le trajet d'un message, de la requête à la boîte mail ?* Section 4.
- *Que se passe-t-il si le worker, RabbitMQ ou le SMTP tombent ?* Tableau de la section 4.
- *Comment éviter deux billets ?* Unicité en base + `sentAt` dans le handler.

- *Que se passe-t-il, requête SQL par requête SQL, quand deux personnes cliquent sur la dernière
  place ?* Voir la section 2 : `FOR UPDATE`, la seconde attend, puis refait son `COUNT`.
- *Pourquoi la contrainte d'unicité en plus du code ?* Le code PHP peut être contourné par une course.
  La base est la seule source de vérité fiable.
- *Le trajet complet d'un paiement ?* Section 3.
- *Pourquoi le webhook plutôt que le navigateur ? À quoi sert la signature ?* Section 3.
- *Que se passe-t-il si Stripe est en panne ?* 503, inscription supprimée, nouvel essai possible.
- *Et si le webhook est reçu deux fois ?* Idempotence par clé primaire, dans la même transaction.
- *Et si l'utilisateur ne paie jamais ?* La place redevient libre à l'expiration.
