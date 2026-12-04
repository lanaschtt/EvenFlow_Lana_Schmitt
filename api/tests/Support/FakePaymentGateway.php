<?php

namespace App\Tests\Support;

use App\Entity\Registration;
use App\Payment\CheckoutSession;
use App\Payment\PaymentGateway;
use App\Payment\PaymentUnavailableException;

/** Remplace Stripe dans les tests : aucun appel réseau, et une panne qu'on peut déclencher. */
final class FakePaymentGateway implements PaymentGateway
{
    public static bool $unavailable = false;

    public function createCheckout(Registration $registration): CheckoutSession
    {
        if (self::$unavailable) {
            throw new PaymentUnavailableException('Stripe est en panne (simulation).');
        }

        return new CheckoutSession('cs_test_'.$registration->getId(), 'https://checkout.stripe.test/pay/'.$registration->getId());
    }
}
