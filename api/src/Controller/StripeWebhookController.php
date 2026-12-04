<?php

namespace App\Controller;

use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Service\TicketIssuer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Webhook Stripe : seul endroit où une inscription passe à « payée ».
 *
 * Public (pas de JWT, voir security.yaml) : c'est la signature Stripe qui prouve que l'appel est authentique.
 * Pourquoi pas le retour du navigateur sur success_url ? N'importe qui peut ouvrir cette URL à la main,
 * et un utilisateur qui ferme l'onglet avant le retour aurait payé sans être confirmé.
 */
final class StripeWebhookController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly TicketIssuer $tickets,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
    ) {
    }

    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if ('' === $this->webhookSecret) {
            // Sans secret, n'importe qui pourrait signer un faux événement avec une clé vide.
            $this->logger->error('STRIPE_WEBHOOK_SECRET est vide : webhook refusé.');

            return new Response('Webhook non configuré.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                $request->headers->get('Stripe-Signature', ''),
                $this->webhookSecret,
            );
        } catch (SignatureVerificationException|\UnexpectedValueException) {
            return new Response('Signature invalide.', Response::HTTP_BAD_REQUEST);
        }

        try {
            // Le marquage « déjà traité » et la mise à jour de l'inscription sont dans la même transaction :
            // si le traitement échoue, rien n'est mémorisé et Stripe renverra l'événement.
            $paid = $this->em->wrapInTransaction(function () use ($event): ?Registration {
                if (null !== $this->em->find(ProcessedStripeEvent::class, $event->id)) {
                    return null;
                }
                $this->em->persist(new ProcessedStripeEvent($event->id));
                $paid = $this->handle($event);
                $this->em->flush();

                return $paid;
            });
            if (null !== $paid) {
                // Après le commit, et sans attendre : le worker génère le PDF et envoie le mail.
                $this->tickets->dispatch($paid);
            }
        } catch (UniqueConstraintViolationException) {
            // Même événement reçu en double au même instant : l'autre requête s'en occupe.
        }

        // Réponse rapide : le billet et le mail sont traités en asynchrone (GenerateTicket).
        return new Response('', Response::HTTP_OK);
    }

    /** @return Registration|null l'inscription qui vient de passer à « payée », le cas échéant */
    private function handle(Event $event): ?Registration
    {
        $session = $event->data->object;
        $registration = $this->em->getRepository(Registration::class)->findOneBy(['stripeSessionId' => $session->id ?? null]);
        if (null === $registration) {
            $this->logger->warning('Webhook Stripe sans inscription correspondante', ['event' => $event->id, 'type' => $event->type]);

            return null;
        }

        return match ($event->type) {
            'checkout.session.completed' => $this->onPaymentCompleted($registration, $session->payment_status ?? ''),
            'checkout.session.expired' => $this->onSessionExpired($registration),
            default => null,
        };
    }

    private function onPaymentCompleted(Registration $registration, string $paymentStatus): ?Registration
    {
        if ('paid' === $paymentStatus && $registration->isPendingPayment()) {
            $registration->markPaid();
            // Le billet naît dans la même transaction que le passage à « payée ».
            $this->tickets->issueFor($registration);

            return $registration;
        }

        return null;
    }

    /** Paiement abandonné : on libère la place sans attendre le nettoyage planifié. */
    private function onSessionExpired(Registration $registration): ?Registration
    {
        if ($registration->isPendingPayment()) {
            $this->em->remove($registration);
        }

        return null;
    }
}
