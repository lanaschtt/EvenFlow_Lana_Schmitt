<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\RegistrationStatus;
use App\Entity\Ticket;
use App\Message\GenerateTicket;
use App\Service\TicketIssuer;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/** Confirmer une inscription crée un billet et dépose UN message dans la file async (rien n'est généré ici). */
final class TicketDispatchTest extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'whsec_test_secret';

    private function event(int $priceCents): Event
    {
        $event = (new Event())->setTitle('Concert')->setLocation('Amphi A')->setCapacity(10)
            ->setPriceCents($priceCents)->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function register(string $email, Event $event): void
    {
        $this->createAuthenticatedClient($email)->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);
    }

    /** @return list<Envelope> */
    private function sent(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);

        return array_values(array_filter(
            $transport->getSent(),
            static fn (Envelope $e) => $e->getMessage() instanceof GenerateTicket,
        ));
    }

    /** @return int nombre de GenerateTicket déposés par CE webhook (chaque client redémarre le noyau, donc le transport) */
    private function webhook(string $eventId, string $sessionId): int
    {
        $payload = json_encode([
            'id' => $eventId, 'object' => 'event', 'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => $sessionId, 'object' => 'checkout.session', 'payment_status' => 'paid']],
        ], \JSON_THROW_ON_ERROR);
        $t = time();
        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => ['Content-Type' => 'application/json', 'Stripe-Signature' => "t=$t,v1=".hash_hmac('sha256', "$t.$payload", self::WEBHOOK_SECRET)],
        ]);

        return \count($this->sent());
    }

    public function testFreeRegistrationCreatesATicketAndQueuesOneMessage(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->register('alice@eventflow.test', $this->event(0));

        $this->assertResponseStatusCodeSame(201);
        $registration = $this->em->getRepository(Registration::class)->findOneBy([]);
        $ticket = $this->em->getRepository(Ticket::class)->findOneBy(['registration' => $registration]);
        $this->assertNotNull($ticket);
        $this->assertTrue(Uuid::isValid((string) $ticket->getId()));
        $this->assertCount(1, $this->sent());
        $this->assertSame($registration->getId(), $this->sent()[0]->getMessage()->registrationId);
    }

    public function testPendingPaymentHasNoTicketYet(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->register('alice@eventflow.test', $this->event(1500));

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(0, $this->em->getRepository(Ticket::class)->count([]));
        $this->assertCount(0, $this->sent());
    }

    public function testWebhookCreatesTheTicketOnceEvenIfReceivedTwice(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->register('alice@eventflow.test', $this->event(1500));
        $registration = $this->em->getRepository(Registration::class)->findOneBy([]);
        $session = $registration->getStripeSessionId();

        $queued = $this->webhook('evt_1', $session);
        $queued += $this->webhook('evt_1', $session);
        // Deux événements différents pour la même session (rejeu côté Stripe) : toujours un seul billet.
        $queued += $this->webhook('evt_2', $session);

        $this->assertResponseStatusCodeSame(200);
        $this->em->clear();
        $this->assertSame(RegistrationStatus::Paid, $this->em->getRepository(Registration::class)->findOneBy([])->getStatus());
        $this->assertSame(1, $this->em->getRepository(Ticket::class)->count([]));
        $this->assertSame(1, $queued, 'un seul message pour trois webhooks');
    }

    public function testTicketsAreUniquePerRegistrationAndNotGuessable(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = $this->event(0);
        $registration = (new Registration())->setUser($user)->setEvent($event);
        $this->em->persist($registration);
        $this->em->flush();

        $issuer = new TicketIssuer($this->em, $this->createStub(MessageBusInterface::class), new NullLogger());
        $first = $issuer->issueFor($registration);
        $this->em->flush();
        $second = $issuer->issueFor($registration);

        $this->assertSame($first, $second);
        $this->assertSame('4', $first->getId()->toRfc4122()[14], 'UUID v4 : aléatoire, donc non devinable');
    }

    public function testBrokerOutageDoesNotBreakTheConfirmation(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $registration = (new Registration())->setUser($user)->setEvent($this->event(0));
        $this->em->persist($registration);
        $this->em->flush();

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('RabbitMQ injoignable'));
        $issuer = new TicketIssuer($this->em, $bus, new NullLogger());
        $ticket = $issuer->issueFor($registration);
        $this->em->flush();

        // Pas d'exception : le billet existe, il sera repris par app:tickets:dispatch-pending.
        $issuer->dispatch($registration);

        $this->assertNull($ticket->getSentAt());
        $this->assertSame(1, $this->em->getRepository(Ticket::class)->count([]));
    }
}
