<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Ticket;
use App\Entity\User;
use App\Service\TicketPdfGenerator;
use App\Service\TicketStorage;

final class TicketDownloadTest extends ApiTestCase
{
    private function ticketOf(User $user, bool $withPdf = true): Ticket
    {
        $event = (new Event())->setTitle('Concert')->setLocation('Amphi A')->setCapacity(5)->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration())->setUser($user)->setEvent($event);
        $ticket = new Ticket($registration);
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->persist($ticket);
        $this->em->flush();
        if ($withPdf) {
            self::getContainer()->get(TicketStorage::class)->write($ticket, self::getContainer()->get(TicketPdfGenerator::class)->generate($ticket));
        }

        return $ticket;
    }

    public function testOwnerDownloadsHisTicket(): void
    {
        $ticket = $this->ticketOf($this->createUser('alice@eventflow.test'));

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $response = $client->request('GET', '/api/tickets/'.$ticket->getId().'/pdf');
        $headers = $response->getHeaders();

        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseHeaderSame('content-type', 'application/pdf');
        $this->assertStringContainsString('attachment', $headers['content-disposition'][0]);
        // Le corps d'un BinaryFileResponse n'est pas relayé par le client de test : on contrôle le fichier servi.
        $this->assertGreaterThan(1000, (int) $headers['content-length'][0]);
    }

    public function testSomeoneElseGetsA403(): void
    {
        $ticket = $this->ticketOf($this->createUser('alice@eventflow.test'));
        $this->createUser('bob@eventflow.test');

        $this->createAuthenticatedClient('bob@eventflow.test')->request('GET', '/api/tickets/'.$ticket->getId().'/pdf');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnonymousGetsA401(): void
    {
        $ticket = $this->ticketOf($this->createUser('alice@eventflow.test'));

        static::createClient()->request('GET', '/api/tickets/'.$ticket->getId().'/pdf');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testUnknownTicketIs404AndPdfNotReadyIs409(): void
    {
        $this->createUser('alice@eventflow.test');
        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('GET', '/api/tickets/'.'018f0000-0000-4000-8000-000000000000'.'/pdf');
        $this->assertResponseStatusCodeSame(404);

        $pending = $this->ticketOf($this->em->getRepository(User::class)->findOneBy(['email' => 'alice@eventflow.test']), withPdf: false);
        $client->request('GET', '/api/tickets/'.$pending->getId().'/pdf');
        $this->assertResponseStatusCodeSame(409);
    }

    public function testRegistrationExposesTheTicketId(): void
    {
        $ticket = $this->ticketOf($this->createUser('alice@eventflow.test'));

        $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/registrations');

        $this->assertJsonContains(['member' => [['ticketId' => $ticket->getId()->toRfc4122()]]]);
    }
}
