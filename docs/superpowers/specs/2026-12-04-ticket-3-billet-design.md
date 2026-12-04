# Ticket 3 : billet PDF + mail asynchrone, conception

## But
Le participant reçoit son billet (PDF + QR code) par mail dès que son inscription est confirmée, sans que la
requête HTTP ni le webhook Stripe n'attendent la génération du PDF ni l'envoi du mail.

## Hors périmètre
Scan du QR à l'entrée (ticket bonus), remboursement, billets multiples par inscription.

## Approches considérées
1. **Billet créé par le handler** (asynchrone) : le message ne porte que l'id d'inscription. Simple, mais le
   billet n'existe pas tant que le worker n'a pas tourné : le front ne sait rien afficher et RabbitMQ en panne
   = pas de billet du tout.
2. **Billet créé dans la transaction de confirmation, PDF + mail par le worker** (retenue). La ligne `ticket`
   (UUID v4, unique par inscription) est insérée en même temps que le changement de statut : atomique,
   idempotent (contrainte d'unicité), et l'inscription est confirmée même si RabbitMQ est en panne.
3. **Outbox transactionnelle** (message écrit en base dans la même transaction, relayé ensuite) : la plus
   robuste, mais trop lourde ici. Une commande de rattrapage sur les billets non envoyés donne 90 % du bénéfice.

## Conception retenue
- `Ticket` : `id` UUID v4 (non devinable), `registration` (OneToOne unique, suppression en cascade),
  `createdAt`, `sentAt` (null tant que le mail n'est pas posté).
- `TicketIssuer` : crée le billet pour une inscription confirmée s'il n'existe pas, puis dépose
  `GenerateTicket(registrationId)` **après** le commit. Appelé par `RegistrationProcessor` (gratuit) et par le
  webhook (passage à `paid`). Un webhook rejoué ne repasse pas par là (idempotence) ; un message rejoué est
  neutralisé par le handler.
- `GenerateTicketHandler` (async) : charge l'inscription (absente = annulée : on ignore), récupère le billet,
  si `sentAt` est posé : rien. Sinon génère le QR (endroid) puis le PDF (dompdf, template Twig), l'écrit dans
  `var/tickets/<uuid>.pdf` (volume partagé api/worker), envoie le mail avec pièce jointe, pose `sentAt`.
  Une exception relance le message (retry_strategy puis file `failed`).
- Le mail passe lui-même par `SendEmailMessage` (routé `async`) : Mailpit coupé = retries de ce message puis
  file `failed`, `messenger:failed:retry` le renvoie.
- Téléchargement : `GET /api/tickets/{id}/pdf` sert le fichier déjà généré (rien n'est généré dans la requête).
  403 si le billet est celui d'un autre, 404 si inconnu, 409 si le PDF n'est pas encore prêt.
  `Registration` expose `ticketId` pour que le front construise le lien.
- **RabbitMQ en panne** : l'inscription et le paiement restent valides (le billet existe en base),
  l'échec du dépôt est journalisé et n'échoue ni la requête ni le webhook (sinon Stripe aurait déjà
  l'événement marqué traité, ou l'utilisateur serait bloqué alors que sa place est prise).
  Rattrapage : `app:tickets:dispatch-pending` redépose un message pour chaque billet sans `sentAt`.
  Choix à défendre : disponibilité de l'inscription > livraison immédiate du mail.
- Front : bouton « Télécharger mon billet » sur les inscriptions `confirmed`/`paid` ayant un billet
  (appel authentifié en blob, le JWT ne passe pas dans l'URL).
