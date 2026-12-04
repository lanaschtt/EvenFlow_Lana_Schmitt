<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Création d'une inscription : l'utilisateur connecté s'inscrit à un événement à venir.
 *
 * @implements ProcessorInterface<Registration, Registration>
 */
final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);
        $event = $data->getEvent();
        \assert(null !== $event);

        if ($event->getStartsAt() <= new \DateTimeImmutable()) {
            throw new UnprocessableEntityHttpException('Cet événement est passé : les inscriptions sont closes.');
        }
        if ($this->em->getRepository(Registration::class)->count(['user' => $user, 'event' => $event]) > 0) {
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        }
        if ($event->countRegistrations() >= $event->getCapacity()) {
            throw new ConflictHttpException('Cet événement est complet.');
        }

        $data->setUser($user);
        $this->em->persist($data);
        $this->em->flush();

        return $data;
    }
}
