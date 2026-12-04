<?php

namespace App\Tests\Handler;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Ticket;
use App\Entity\User;
use App\Message\GenerateTicket;
use App\MessageHandler\GenerateTicketHandler;
use App\Service\TicketStorage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GenerateTicketHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private GenerateTicketHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        $tool = new SchemaTool($this->em);
        $tool->dropSchema($this->em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->handler = self::getContainer()->get(GenerateTicketHandler::class);
    }

    private function registration(): Registration
    {
        $user = (new User('alice@eventflow.test'))->setPassword('x');
        $event = (new Event())->setTitle('Concert de printemps')->setLocation('Amphi A')->setCapacity(5)
            ->setStartsAt(new \DateTimeImmutable('2027-03-20 20:30'));
        $registration = (new Registration())->setUser($user)->setEvent($event);
        $ticket = new Ticket($registration);
        $this->em->persist($user);
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->persist($ticket);
        $this->em->flush();

        return $registration;
    }

    public function testProducesANonEmptyPdfAndMailsItAsAttachment(): void
    {
        $registration = $this->registration();
        $ticket = $registration->getTicket();

        ($this->handler)(new GenerateTicket($registration->getId()));

        $pdf = file_get_contents(self::getContainer()->get(TicketStorage::class)->pathFor($ticket));
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, \strlen($pdf));

        $this->assertQueuedEmailCount(1);
        // Le mail est lui-même routé vers `async` (SendEmailMessage) : il est « en file », pas encore envoyé.
        $email = $this->getMailerMessage();
        $this->assertEmailAddressContains($email, 'To', 'alice@eventflow.test');
        $this->assertEmailAttachmentCount($email, 1);
        $this->assertStringContainsString('Concert de printemps', $email->getSubject());
        $this->assertNotNull($ticket->getSentAt());
    }

    public function testProcessingTheMessageTwiceSendsOnlyOneMail(): void
    {
        $registration = $this->registration();

        ($this->handler)(new GenerateTicket($registration->getId()));
        ($this->handler)(new GenerateTicket($registration->getId()));

        $this->assertQueuedEmailCount(1);
    }

    public function testCancelledRegistrationIsIgnored(): void
    {
        $registration = $this->registration();
        $id = $registration->getId();
        $this->em->remove($registration);
        $this->em->flush();
        $this->em->clear();

        ($this->handler)(new GenerateTicket($id));

        $this->assertQueuedEmailCount(0);
    }
}
