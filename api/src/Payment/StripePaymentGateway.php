<?php

namespace App\Payment;

use App\Entity\Registration;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ExceptionInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Stripe Checkout, en mode test (clé sk_test_...). */
final class StripePaymentGateway implements PaymentGateway
{
    /** Durée minimale imposée par Stripe pour une session Checkout. */
    private const STRIPE_SESSION_TTL = 31 * 60;

    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
        #[Autowire('%env(FRONT_URL)%')]
        private readonly string $frontUrl,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function createCheckout(Registration $registration): CheckoutSession
    {
        if ('' === $this->secretKey) {
            throw new PaymentUnavailableException('STRIPE_SECRET_KEY est vide : renseignez-la dans api/.env.local.');
        }

        $event = $registration->getEvent();
        \assert(null !== $event);

        // L'API ne doit pas rester bloquée si Stripe est lent : on abandonne vite.
        CurlClient::instance()->setTimeout(10)->setConnectTimeout(5);

        try {
            $session = (new StripeClient($this->secretKey))->checkout->sessions->create([
                'mode' => 'payment',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $event->getPriceCents(),
                        'product_data' => ['name' => $event->getTitle()],
                    ],
                ]],
                'customer_email' => $registration->getUser()?->getEmail(),
                'client_reference_id' => (string) $registration->getId(),
                'success_url' => $this->frontUrl.'/events?payment=success',
                'cancel_url' => $this->frontUrl.'/events?payment=cancelled',
                // Stripe expire la session AVANT que notre inscription n'expire : impossible de payer
                // une place déjà libérée (voir RegistrationProcessor::PAYMENT_TTL).
                'expires_at' => time() + self::STRIPE_SESSION_TTL,
            ]);
        } catch (ExceptionInterface $e) {
            $this->logger->error('Stripe : création de la session de paiement impossible', ['exception' => $e]);
            throw new PaymentUnavailableException('Stripe est indisponible.', 0, $e);
        }

        if (null === $session->url) {
            throw new PaymentUnavailableException('Stripe n\'a pas renvoyé d\'URL de paiement.');
        }

        return new CheckoutSession($session->id, $session->url);
    }
}
