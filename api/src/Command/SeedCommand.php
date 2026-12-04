<?php

namespace App\Command;

use App\Entity\Event;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données de démo. Idempotent : peut être relancé sans rien dupliquer.
 * Exécuté automatiquement au démarrage du conteneur api.
 */
#[AsCommand(name: 'app:seed', description: 'Crée les comptes et événements de démonstration (idempotent)')]
final class SeedCommand
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $users = [
            ['user@eventflow.test', []],
            ['admin@eventflow.test', ['ROLE_ADMIN']],
        ];
        // Comptes dédiés au script de démonstration de concurrence (scripts/concurrency-test.sh)
        for ($i = 1; $i <= 10; ++$i) {
            $users[] = ["load$i@eventflow.test", []];
        }
        foreach ($users as [$email, $roles]) {
            if ($this->em->getRepository(User::class)->findOneBy(['email' => $email])) {
                continue;
            }
            $user = (new User($email))->setRoles($roles);
            $user->setPassword($this->hasher->hashPassword($user, 'password'));
            $this->em->persist($user);
            $output->writeln("Utilisateur créé : $email / password");
        }

        if (0 === $this->em->getRepository(Event::class)->count([])) {
            $events = [
                ['Soirée jeux de société', 'Salle polyvalente', 30, '+7 days 19:00', 0],
                ["Concert de l'orchestre étudiant", 'Amphi A', 200, '+14 days 20:30', 1500],
                ['Atelier réparation vélo', 'Parking IUT', 3, '+21 days 14:00', 0],
            ];
            foreach ($events as [$title, $location, $capacity, $when, $priceCents]) {
                $this->em->persist((new Event())
                    ->setTitle($title)
                    ->setLocation($location)
                    ->setCapacity($capacity)
                    ->setPriceCents($priceCents)
                    ->setStartsAt(new \DateTimeImmutable($when)));
            }
            $output->writeln(\count($events).' événements créés');
        }

        // Le concert (15 €) sert aux démonstrations de paiement ; rattrape les bases créées avant le ticket 2.
        $concert = $this->em->getRepository(Event::class)->findOneBy(['title' => "Concert de l'orchestre étudiant"]);
        if (null !== $concert && 0 === $concert->getPriceCents()) {
            $concert->setPriceCents(1500);
        }

        $this->em->flush();

        return Command::SUCCESS;
    }
}
