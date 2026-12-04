<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Entity\User;
use App\Tests\Support\FakePaymentGateway;

final class PaymentTest extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        FakePaymentGateway::$unavailable = false;
    }

    private function createPaidEvent(int $capacity = 10): Event
    {
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity($capacity)
            ->setPriceCents(1500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function createPendingRegistration(User $user, Event $event, string $expiresAt = '+30 minutes'): Registration
    {
        $registration = (new Registration())
            ->setUser($user)
            ->setEvent($event)
            ->setStatus(RegistrationStatus::PendingPayment)
            ->setExpiresAt(new \DateTimeImmutable($expiresAt))
            ->attachCheckoutSession('cs_test_'.$user->getEmail(), 'https://checkout.stripe.test/pay');
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }

    private function register(string $email, Event $event): void
    {
        $this->createAuthenticatedClient($email)->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);
    }

    /** Envoie un webhook signé comme le ferait Stripe (en-tête Stripe-Signature : t=...,v1=HMAC). */
    private function sendWebhook(string $eventId, string $type, string $sessionId, ?string $signature = null): void
    {
        $payload = json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => ['id' => $sessionId, 'object' => 'checkout.session', 'payment_status' => 'paid']],
        ], \JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature ??= "t=$timestamp,v1=".hash_hmac('sha256', "$timestamp.$payload", self::WEBHOOK_SECRET);

        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => ['Content-Type' => 'application/json', 'Stripe-Signature' => $signature],
        ]);
    }

    private function reload(Registration $registration): Registration
    {
        $this->em->clear();

        return $this->em->find(Registration::class, $registration->getId());
    }

    public function testRegisteringToAPaidEventCreatesAPendingPaymentThatCountsInTheGauge(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = $this->createPaidEvent(10);

        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(201);
        $this->assertJsonContains([
            'status' => 'pending_payment',
            'checkoutUrl' => 'https://checkout.stripe.test/pay/1',
        ]);
        $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/events/'.$event->getId());
        $this->assertJsonContains(['remainingPlaces' => 9, 'priceCents' => 1500]);
    }

    public function testStripeOutageGivesAClearMessageAndKeepsNoRegistration(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = $this->createPaidEvent(10);
        FakePaymentGateway::$unavailable = true;

        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(503);
        $this->assertJsonContains(['detail' => "Le paiement est momentanément indisponible. Votre inscription n'a pas été enregistrée, réessayez dans quelques minutes."]);
        $this->assertSame(0, $this->em->getRepository(Registration::class)->count([]));

        // Une fois Stripe revenu, l'utilisateur peut réessayer.
        FakePaymentGateway::$unavailable = false;
        $this->register('alice@eventflow.test', $event);
        $this->assertResponseStatusCodeSame(201);
    }

    public function testWebhookWithInvalidSignatureIsRejectedAndChangesNothing(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $registration = $this->createPendingRegistration($alice, $this->createPaidEvent());

        $this->sendWebhook('evt_forged', 'checkout.session.completed', 'cs_test_alice@eventflow.test', 't='.time().',v1=deadbeef');

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(RegistrationStatus::PendingPayment, $this->reload($registration)->getStatus());
    }

    public function testWebhookWithoutSignatureIsRejected(): void
    {
        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'body' => '{"id":"evt_1","type":"checkout.session.completed"}',
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testValidWebhookMarksTheRegistrationAsPaid(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $registration = $this->createPendingRegistration($alice, $this->createPaidEvent());

        $this->sendWebhook('evt_1', 'checkout.session.completed', 'cs_test_alice@eventflow.test');

        $this->assertResponseStatusCodeSame(200);
        $paid = $this->reload($registration);
        $this->assertSame(RegistrationStatus::Paid, $paid->getStatus());
        $this->assertNull($paid->getExpiresAt());
    }

    public function testReplayedWebhookIsProcessedOnlyOnce(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $registration = $this->createPendingRegistration($alice, $this->createPaidEvent());

        $this->sendWebhook('evt_1', 'checkout.session.completed', 'cs_test_alice@eventflow.test');
        $this->sendWebhook('evt_1', 'checkout.session.completed', 'cs_test_alice@eventflow.test');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(1, $this->em->getRepository(ProcessedStripeEvent::class)->count([]));
        $this->assertSame(RegistrationStatus::Paid, $this->reload($registration)->getStatus());
    }

    public function testExpiredCheckoutSessionFreesThePlace(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createPendingRegistration($alice, $this->createPaidEvent());

        $this->sendWebhook('evt_2', 'checkout.session.expired', 'cs_test_alice@eventflow.test');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(0, $this->em->getRepository(Registration::class)->count([]));
    }

    public function testAbandonedPaymentNoLongerCountsInTheGauge(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = $this->createPaidEvent(1);
        $this->createPendingRegistration($alice, $event, '-1 minute');

        $this->register('bob@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(201);
    }

    public function testPendingPaymentStillHoldsThePlaceBeforeExpiry(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = $this->createPaidEvent(1);
        $this->createPendingRegistration($alice, $event, '+20 minutes');

        $this->register('bob@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(409);
        $this->assertJsonContains(['detail' => 'Cet événement est complet.']);
    }

    public function testUserCanRetryAfterAbandoningAPayment(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $event = $this->createPaidEvent();
        $this->createPendingRegistration($alice, $event, '-1 minute');

        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(201);
    }
}
