<?php

namespace App\Entity;

/** Statut d'une inscription. */
enum RegistrationStatus: string
{
    /** Inscription à un événement gratuit : acquise immédiatement. */
    case Confirmed = 'confirmed';

    /** Événement payant : la place est réservée jusqu'à l'expiration, en attendant le paiement. */
    case PendingPayment = 'pending_payment';

    /** Événement payant : paiement confirmé par le webhook Stripe. */
    case Paid = 'paid';
}
