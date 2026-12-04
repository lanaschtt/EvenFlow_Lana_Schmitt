<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Création d'une inscription, en une transaction :
 *
 *   BEGIN
 *   SELECT ... FROM event WHERE id = ? FOR UPDATE   -- verrou : les inscriptions concurrentes à ce
 *                                                      même événement font la queue ici
 *   SELECT COUNT(*) FROM registration WHERE event_id = ?
 *   INSERT INTO registration ...                     -- seulement s'il reste de la place
 *   COMMIT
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
        $eventId = $data->getEvent()?->getId();
        \assert(null !== $eventId);

        try {
            return $this->em->wrapInTransaction(function () use ($data, $user, $eventId): Registration {
                $event = $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE);
                if (null === $event) {
                    throw new UnprocessableEntityHttpException("Cet événement n'existe pas.");
                }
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
                $data->setEvent($event);
                $this->em->persist($data);
                $this->em->flush();

                return $data;
            });
        } catch (UniqueConstraintViolationException) {
            // Filet de sécurité : la contrainte d'unicité de la base a eu le dernier mot.
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        }
    }
}
