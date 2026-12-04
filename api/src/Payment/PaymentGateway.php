<?php

namespace App\Payment;

use App\Entity\Registration;

/**
 * Le reste de l'application ne connaît pas Stripe : seulement cette interface.
 * Les tests la remplacent par un faux, et changer de prestataire ne touche qu'une classe.
 */
interface PaymentGateway
{
    /**
     * Crée une page de paiement pour une inscription en attente.
     *
     * @throws PaymentUnavailableException si le prestataire est injoignable ou refuse la demande
     */
    public function createCheckout(Registration $registration): CheckoutSession;
}
