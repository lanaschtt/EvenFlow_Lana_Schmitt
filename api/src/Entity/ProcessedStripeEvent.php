<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Mémorise les événements Stripe déjà traités (idempotence du webhook).
 * Stripe peut livrer plusieurs fois le même événement : la clé primaire empêche un second traitement.
 */
#[ORM\Entity]
class ProcessedStripeEvent
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $processedAt;

    public function __construct(string $id)
    {
        $this->id = $id;
        $this->processedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProcessedAt(): \DateTimeImmutable
    {
        return $this->processedAt;
    }
}
