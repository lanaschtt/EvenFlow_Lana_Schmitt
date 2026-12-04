<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Entity\User;
use App\Payment\PaymentGateway;
use App\Payment\PaymentUnavailableException;
use App\Service\TicketIssuer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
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
    /**
     * Durée de réservation d'une place en attente de paiement. Plus longue que la session Stripe
     * (31 min) : quand la place est libérée, plus personne ne peut la payer.
     */
    private const PAYMENT_TTL = '+35 minutes';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly PaymentGateway $payments,
        private readonly TicketIssuer $tickets,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);
        $eventId = $data->getEvent()?->getId();
        \assert(null !== $eventId);

        try {
            $registration = $this->em->wrapInTransaction(function () use ($data, $user, $eventId): Registration {
                $event = $this->em->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE);
                if (null === $event) {
                    throw new UnprocessableEntityHttpException("Cet événement n'existe pas.");
                }
                if ($event->getStartsAt() <= new \DateTimeImmutable()) {
                    throw new UnprocessableEntityHttpException('Cet événement est passé : les inscriptions sont closes.');
                }
                $existing = $this->em->getRepository(Registration::class)->findOneBy(['user' => $user, 'event' => $event]);
                if (null !== $existing && $existing->isPendingPayment() && $existing->getExpiresAt() <= new \DateTimeImmutable()) {
                    // Paiement abandonné : la place est déjà libre, on repart de zéro.
                    $this->em->remove($existing);
                    $this->em->flush();
                    $existing = null;
                }
                if (null !== $existing) {
                    throw new ConflictHttpException($existing->isPendingPayment() ? 'Un paiement est déjà en attente pour cet événement : finalisez-le ou attendez son expiration.' : 'Vous êtes déjà inscrit à cet événement.');
                }
                if ($event->countRegistrations() >= $event->getCapacity()) {
                    throw new ConflictHttpException('Cet événement est complet.');
                }

                $data->setUser($user);
                $data->setEvent($event);
                if ($event->requiresPayment()) {
                    // La place compte dans la jauge dès maintenant, jusqu'au paiement ou à l'expiration.
                    $data->setStatus(RegistrationStatus::PendingPayment);
                    $data->setExpiresAt(new \DateTimeImmutable(self::PAYMENT_TTL));
                } else {
                    // Gratuit : confirmé tout de suite, le billet naît dans la même transaction.
                    $this->tickets->issueFor($data);
                }
                $this->em->persist($data);
                $this->em->flush();

                return $data;
            });
        } catch (UniqueConstraintViolationException) {
            // Filet de sécurité : la contrainte d'unicité de la base a eu le dernier mot.
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        }

        if ($registration->isPendingPayment()) {
            $this->startCheckout($registration);
        } else {
            // Après le commit : le PDF et le mail sont l'affaire du worker, jamais de cette requête.
            $this->tickets->dispatch($registration);
        }

        return $registration;
    }

    /**
     * Appelé APRÈS la transaction : on ne garde jamais un verrou de base pendant un appel réseau.
     * Si Stripe est indisponible, l'inscription est annulée et l'utilisateur peut réessayer plus tard.
     */
    private function startCheckout(Registration $registration): void
    {
        try {
            $checkout = $this->payments->createCheckout($registration);
        } catch (PaymentUnavailableException) {
            $this->em->remove($registration);
            $this->em->flush();

            throw new ServiceUnavailableHttpException(null, 'Le paiement est momentanément indisponible. Votre inscription n\'a pas été enregistrée, réessayez dans quelques minutes.');
        }

        $registration->attachCheckoutSession($checkout->id, $checkout->url);
        $this->em->flush();
    }
}
