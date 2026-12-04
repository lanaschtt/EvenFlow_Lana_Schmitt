<?php

namespace App\Command;

use App\Entity\Ticket;
use App\Service\TicketIssuer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rattrapage : remet en file les billets dont le mail n'est jamais parti (`sentAt` vide).
 *
 * Cas typique : RabbitMQ était en panne au moment de la confirmation. Le billet existait, l'inscription
 * aussi, mais le message n'a pas pu être déposé. Sans danger si on la lance trop tôt : le handler
 * est idempotent, un billet déjà envoyé n'est jamais renvoyé. Le délai évite de doubler les messages
 * encore en cours de traitement.
 */
#[AsCommand(name: 'app:tickets:dispatch-pending', description: 'Remet en file les billets jamais envoyés')]
final class DispatchPendingTicketsCommand
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TicketIssuer $tickets,
    ) {
    }

    public function __invoke(OutputInterface $output, #[Option(description: 'Ignorer les billets créés il y a moins de N secondes')] int $minAge = 120): int
    {
        $pending = $this->em->createQuery('SELECT t FROM '.Ticket::class.' t WHERE t.sentAt IS NULL AND t.createdAt <= :limit')
            ->setParameter('limit', new \DateTimeImmutable("-$minAge seconds"))
            ->getResult();

        foreach ($pending as $ticket) {
            $this->tickets->dispatch($ticket->getRegistration());
        }

        $output->writeln(\count($pending).' billet(s) remis en file');

        return Command::SUCCESS;
    }
}
