# Ticket 3 : plan d'implémentation (TDD rouge/vert, un commit par point)

1. Dépendances : dompdf, endroid/qr-code, symfony/uid.
2. Entité `Ticket` + migration ; test : billet unique par inscription, UUID.
3. `GenerateTicket` + routage `async` + `TicketIssuer` branché sur inscription gratuite et webhook ;
   tests : un message dans `async` (gratuit, webhook), aucun doublon si webhook rejoué, RabbitMQ en panne = 201.
4. `GenerateTicketHandler` (QR, PDF Twig, mail) ; tests : PDF non vide, mail avec pièce jointe,
   second passage sans second mail, inscription annulée ignorée.
5. Téléchargement `GET /api/tickets/{id}/pdf` + `ticketId` ; tests : 200 propriétaire, 403 autre, 401.
6. Commande de rattrapage `app:tickets:dispatch-pending`.
7. Front : bouton de téléchargement.
8. Docs : COMPTE-RENDU section Ticket 3 ; démonstrations de panne (worker, Mailpit, RabbitMQ).
