<?php

namespace App\Command;

use App\Entity\RegistrationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Supprime les inscriptions dont le paiement n'a pas eu lieu avant l'expiration.
 *
 * Les places sont DÉJÀ libres dès l'expiration (Event::countRegistrations ignore ces inscriptions) :
 * cette commande ne fait que nettoyer la base, au cas où le webhook « checkout.session.expired »
 * de Stripe n'aurait pas été reçu. Lancez-la régulièrement (cron, par exemple toutes les 10 minutes).
 */
#[AsCommand(name: 'app:registrations:expire', description: 'Supprime les inscriptions dont le paiement a expiré')]
final class ExpireRegistrationsCommand
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $deleted = $this->em->createQuery(
            'DELETE FROM App\Entity\Registration r WHERE r.status = :status AND r.expiresAt <= :now'
        )
            ->setParameter('status', RegistrationStatus::PendingPayment)
            ->setParameter('now', new \DateTimeImmutable())
            ->execute();

        $output->writeln("$deleted inscription(s) expirée(s) supprimée(s)");

        return Command::SUCCESS;
    }
}
