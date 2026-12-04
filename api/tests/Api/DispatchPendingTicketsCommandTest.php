<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Ticket;
use App\Message\GenerateTicket;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Rattrapage après une panne de RabbitMQ : les billets jamais partis sont remis en file. */
final class DispatchPendingTicketsCommandTest extends ApiTestCase
{
    public function testOnlyUnsentTicketsAreQueuedAgain(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())->setTitle('Concert')->setLocation('Amphi')->setCapacity(5)->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $unsent = (new Registration())->setUser($user)->setEvent($event);
        $this->em->persist($unsent);
        $this->em->persist(new Ticket($unsent));
        $this->em->flush();

        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:tickets:dispatch-pending'));
        $tester->execute(['--min-age' => 0]);

        $transport = self::getContainer()->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);
        $this->assertCount(1, $transport->getSent());
        $this->assertInstanceOf(GenerateTicket::class, $transport->getSent()[0]->getMessage());
        $this->assertStringContainsString('1 billet', $tester->getDisplay());

        // Une fois le billet marqué envoyé, la commande n'a plus rien à faire.
        $unsent->getTicket()->markSent();
        $this->em->flush();
        $tester->execute(['--min-age' => 0]);
        $this->assertCount(1, $transport->getSent());
    }
}
