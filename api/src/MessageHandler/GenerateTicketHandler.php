<?php

namespace App\MessageHandler;

use App\Entity\Registration;
use App\Message\GenerateTicket;
use App\Service\TicketPdfGenerator;
use App\Service\TicketStorage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

/**
 * Exécuté par le worker (jamais dans une requête HTTP).
 *
 * Idempotent : on peut recevoir le message plusieurs fois (retry, webhook rejoué, `failed:retry`).
 * Le billet existe déjà (créé à la confirmation) et `sentAt` dit si le mail est déjà parti : dans ce cas on
 * ne fait rien, le participant ne reçoit jamais deux billets. Toute exception fait relancer le message
 * (retry_strategy, puis file `failed`).
 */
#[AsMessageHandler]
final class GenerateTicketHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TicketPdfGenerator $generator,
        private readonly TicketStorage $storage,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(GenerateTicket $message): void
    {
        $registration = $this->em->find(Registration::class, $message->registrationId);
        $ticket = $registration?->getTicket();
        if (null === $registration || null === $ticket) {
            // Inscription annulée entre le dépôt du message et son traitement : rien à envoyer.
            $this->logger->info('GenerateTicket ignoré : inscription introuvable.', ['registration' => $message->registrationId]);

            return;
        }
        if (null !== $ticket->getSentAt()) {
            $this->logger->info('GenerateTicket ignoré : billet déjà envoyé.', ['ticket' => (string) $ticket->getId()]);

            return;
        }

        // Le PDF d'un billet ne change pas : si une tentative précédente l'a écrit avant d'échouer, on le réutilise.
        if (!$this->storage->has($ticket)) {
            $this->storage->write($ticket, $this->generator->generate($ticket));
        }

        $event = $registration->getEvent();
        $this->mailer->send((new Email())
            ->from('billets@eventflow.test')
            ->to((string) $registration->getUser()?->getUserIdentifier())
            ->subject('Votre billet : '.$event->getTitle())
            ->text(\sprintf("Bonjour,\n\nVotre inscription à « %s » est confirmée (%s, %s).\nVotre billet est en pièce jointe : présentez son QR code à l'entrée.\n\nL'équipe EventFlow", $event->getTitle(), $event->getStartsAt()->format('d/m/Y H:i'), $event->getLocation()))
            ->attachFromPath($this->storage->pathFor($ticket), 'billet-eventflow.pdf', 'application/pdf'));

        $ticket->markSent();
        $this->em->flush();
    }
}
