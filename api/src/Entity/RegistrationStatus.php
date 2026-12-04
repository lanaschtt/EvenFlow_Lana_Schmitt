<?php

namespace App\Entity;

/** Statut d'une inscription. Le ticket 2 ajoutera « en attente de paiement » et « payée ». */
enum RegistrationStatus: string
{
    case Confirmed = 'confirmed';
}
