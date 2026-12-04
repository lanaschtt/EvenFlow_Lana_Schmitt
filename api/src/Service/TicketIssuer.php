<?php

namespace App\Service;

use App\Entity\Registration;
use App\Entity\Ticket;
use App\Message\GenerateTicket;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deux temps volontairement séparés :
 *  1. issueFor() : crée la ligne `ticket` DANS la transaction qui confirme l'inscription (atomique, idempotent) ;
 *  2. dispatch() : dépose le message APRÈS le commit. Si RabbitMQ est en panne, on journalise et on continue :
 *     l'inscription (ou le paiement, déjà encaissé) reste valide, et `app:tickets:dispatch-pending` rattrape
 *     les billets jamais partis.
 */
final class TicketIssuer
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Crée le billet s'il n'existe pas déjà (ne flush pas : c'est à l'appelant, dans sa transaction). */
    public function issueFor(Registration $registration): Ticket
    {
        $ticket = $registration->getTicket();
        if (null === $ticket) {
            $ticket = new Ticket($registration);
            $this->em->persist($ticket);
        }

        return $ticket;
    }

    /** À appeler après le commit. Ne lève jamais : un broker en panne ne doit pas casser la confirmation. */
    public function dispatch(Registration $registration): void
    {
        try {
            $this->bus->dispatch(new GenerateTicket((int) $registration->getId()));
        } catch (\Throwable $e) {
            $this->logger->error('Billet non mis en file (broker injoignable ?) : rattrapage par app:tickets:dispatch-pending.', [
                'registration' => $registration->getId(),
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
