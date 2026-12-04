<?php

namespace App\Entity;

use App\Repository\TicketRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Billet d'une inscription confirmée. L'identifiant est un UUID v4 (aléatoire : on ne peut pas deviner
 * le billet d'un autre) et il est celui encodé dans le QR code.
 * La contrainte d'unicité sur l'inscription garantit UN seul billet, même si le message est retraité.
 */
#[ORM\Entity(repositoryClass: TicketRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_ticket_registration', columns: ['registration_id'])]
class Ticket
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\OneToOne(inversedBy: 'ticket')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Registration $registration;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Date de remise du mail à la file d'envoi. Null tant que le billet n'est pas parti. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    public function __construct(Registration $registration)
    {
        $this->id = Uuid::v4();
        $this->registration = $registration;
        $this->createdAt = new \DateTimeImmutable();
        $registration->attachTicket($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRegistration(): Registration
    {
        return $this->registration;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function markSent(): static
    {
        $this->sentAt = new \DateTimeImmutable();

        return $this;
    }
}
