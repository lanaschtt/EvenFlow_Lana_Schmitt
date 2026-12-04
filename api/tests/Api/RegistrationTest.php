<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;

final class RegistrationTest extends ApiTestCase
{
    private function createEvent(int $capacity = 10, string $startsAt = '+1 week'): Event
    {
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setCapacity($capacity)
            ->setStartsAt(new \DateTimeImmutable($startsAt));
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

    public function testUserCanRegisterAndRemainingPlacesDecrease(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = $this->createEvent(10);

        $this->register('alice@eventflow.test', $event);
        $this->assertResponseStatusCodeSame(201);

        $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/events/'.$event->getId());
        $this->assertJsonContains(['remainingPlaces' => 9]);
    }

    public function testRegistrationIsRefusedWhenEventIsFull(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = $this->createEvent(1);

        $this->register('alice@eventflow.test', $event);
        $this->assertResponseStatusCodeSame(201);

        $this->register('bob@eventflow.test', $event);
        $this->assertResponseStatusCodeSame(409);
        $this->assertJsonContains(['detail' => 'Cet événement est complet.']);
    }

    public function testCannotRegisterTwiceToTheSameEvent(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = $this->createEvent();

        $this->register('alice@eventflow.test', $event);
        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(409);
        $this->assertJsonContains(['detail' => 'Vous êtes déjà inscrit à cet événement.']);
    }

    public function testCannotRegisterToAPastEvent(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = $this->createEvent(10, '-1 day');

        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testUserOnlySeesTheirOwnRegistrations(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = $this->createEvent();
        $registration = (new Registration())->setUser($alice)->setEvent($event);
        $this->em->persist($registration);
        $this->em->flush();

        $client = $this->createAuthenticatedClient('bob@eventflow.test');
        $client->request('GET', '/api/registrations');
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['totalItems' => 0]);

        $client->request('GET', '/api/registrations/'.$registration->getId());
        $this->assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/api/registrations/'.$registration->getId());
        $this->assertResponseStatusCodeSame(403);

        $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/registrations');
        $this->assertJsonContains(['totalItems' => 1]);
    }

    public function testCancellingFreesThePlace(): void
    {
        $alice = $this->createUser('alice@eventflow.test');
        $event = $this->createEvent(1);
        $registration = (new Registration())->setUser($alice)->setEvent($event);
        $this->em->persist($registration);
        $this->em->flush();
        $id = $registration->getId();
        $this->em->clear();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('DELETE', '/api/registrations/'.$id);
        $this->assertResponseStatusCodeSame(204);

        $client->request('GET', '/api/events/'.$event->getId());
        $this->assertJsonContains(['remainingPlaces' => 1]);
        $this->assertSame(0, $this->em->getRepository(Registration::class)->count([]));
    }
}
