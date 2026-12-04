<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\EventRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Seule entité métier du starter.
 * Inscriptions, paiements, billets : tout le reste est à construire (voir docs/tickets).
 */
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('ROLE_USER')"),
        new Get(security: "is_granted('ROLE_USER')"),
        new Post(security: "is_granted('ROLE_ADMIN')"),
        new Patch(security: "is_granted('ROLE_ADMIN')"),
        new Delete(security: "is_granted('ROLE_ADMIN')"),
    ],
    order: ['startsAt' => 'ASC'],
)]
class Event
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $title = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $location = '';

    /** Nombre maximum de participants (la « jauge »). */
    #[ORM\Column]
    #[Assert\Positive]
    private int $capacity = 50;

    /** Prix d'une place en centimes d'euro. 0 = événement gratuit (pas de passage par Stripe). */
    #[ORM\Column(options: ['default' => 0])]
    #[Assert\PositiveOrZero]
    private int $priceCents = 0;

    /**
     * Pas de getter volontairement : la collection n'est pas exposée par l'API,
     * elle sert seulement à compter les inscriptions (EXTRA_LAZY : COUNT sans tout charger).
     *
     * @var Collection<int, Registration>
     */
    #[ORM\OneToMany(targetEntity: Registration::class, mappedBy: 'event', fetch: 'EXTRA_LAZY')]
    private Collection $registrations;

    public function __construct()
    {
        $this->registrations = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function setStartsAt(\DateTimeImmutable $startsAt): static
    {
        $this->startsAt = $startsAt;

        return $this;
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function setLocation(string $location): static
    {
        $this->location = $location;

        return $this;
    }

    public function getCapacity(): int
    {
        return $this->capacity;
    }

    public function setCapacity(int $capacity): static
    {
        $this->capacity = $capacity;

        return $this;
    }

    public function getPriceCents(): int
    {
        return $this->priceCents;
    }

    public function setPriceCents(int $priceCents): static
    {
        $this->priceCents = $priceCents;

        return $this;
    }

    public function requiresPayment(): bool
    {
        return $this->priceCents > 0;
    }

    /**
     * Inscriptions qui occupent une place : confirmées, payées, ou en attente de paiement
     * et pas encore expirées. Une inscription expirée libère sa place sans attendre un nettoyage.
     */
    public function countRegistrations(): int
    {
        $expr = Criteria::expr();
        $criteria = Criteria::create()->where($expr->orX(
            $expr->in('status', [RegistrationStatus::Confirmed, RegistrationStatus::Paid]),
            $expr->andX(
                $expr->eq('status', RegistrationStatus::PendingPayment),
                $expr->gt('expiresAt', new \DateTimeImmutable()),
            ),
        ));

        return $this->registrations->matching($criteria)->count();
    }

    /** Places restantes, calculées par COUNT : toujours cohérentes avec les inscriptions réelles. */
    public function getRemainingPlaces(): int
    {
        return max(0, $this->capacity - $this->countRegistrations());
    }
}
