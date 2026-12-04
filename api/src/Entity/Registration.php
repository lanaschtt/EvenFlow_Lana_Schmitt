<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Repository\RegistrationRepository;
use App\State\RegistrationProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Inscription d'un utilisateur à un événement.
 * La contrainte d'unicité (user, event) garantit l'absence de doublon au niveau de la base,
 * même si deux requêtes simultanées passent la vérification PHP en même temps.
 */
#[ORM\Entity(repositoryClass: RegistrationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_registration_user_event', columns: ['user_id', 'event_id'])]
#[ORM\Index(name: 'idx_registration_stripe_session', columns: ['stripe_session_id'])]
#[ApiResource(
    operations: [
        // GetCollection : filtrée sur l'utilisateur courant par MyRegistrationsExtension
        new GetCollection(security: "is_granted('ROLE_USER')"),
        new Get(security: "is_granted('ROLE_USER') and object.getUser() == user"),
        new Post(security: "is_granted('ROLE_USER')", processor: RegistrationProcessor::class),
        // Annuler = supprimer l'inscription : la place est libérée (calcul par COUNT)
        new Delete(security: "is_granted('ROLE_USER') and object.getUser() == user"),
    ],
    normalizationContext: ['groups' => ['registration:read']],
    denormalizationContext: ['groups' => ['registration:write']],
    order: ['createdAt' => 'DESC'],
)]
class Registration
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['registration:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(inversedBy: 'registrations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['registration:read', 'registration:write'])]
    private ?Event $event = null;

    #[ORM\Column(length: 20, enumType: RegistrationStatus::class)]
    #[Groups(['registration:read'])]
    private RegistrationStatus $status = RegistrationStatus::Confirmed;

    #[ORM\Column]
    #[Groups(['registration:read'])]
    private \DateTimeImmutable $createdAt;

    /** Paiement en attente : la place est libérée après cette date si le paiement n'a pas eu lieu. */
    #[ORM\Column(nullable: true)]
    #[Groups(['registration:read'])]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $stripeSessionId = null;

    /** Page de paiement Stripe Checkout (inscription en attente de paiement seulement). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['registration:read'])]
    private ?string $checkoutUrl = null;

    #[ORM\OneToOne(targetEntity: Ticket::class, mappedBy: 'registration')]
    private ?Ticket $ticket = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    public function setEvent(?Event $event): static
    {
        $this->event = $event;

        return $this;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }

    public function setStatus(RegistrationStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getStripeSessionId(): ?string
    {
        return $this->stripeSessionId;
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function attachCheckoutSession(string $sessionId, string $url): static
    {
        $this->stripeSessionId = $sessionId;
        $this->checkoutUrl = $url;

        return $this;
    }

    /** Le paiement est confirmé : la place est définitivement acquise. */
    public function markPaid(): static
    {
        $this->status = RegistrationStatus::Paid;
        $this->expiresAt = null;
        $this->checkoutUrl = null;

        return $this;
    }

    public function getTicket(): ?Ticket
    {
        return $this->ticket;
    }

    public function attachTicket(Ticket $ticket): static
    {
        $this->ticket = $ticket;

        return $this;
    }

    /** Identifiant du billet, pour que le front construise le lien de téléchargement. */
    #[Groups(['registration:read'])]
    public function getTicketId(): ?string
    {
        return $this->ticket?->getId()->toRfc4122();
    }

    public function isPendingPayment(): bool
    {
        return RegistrationStatus::PendingPayment === $this->status;
    }
}
