<?php

namespace App\Payment;

/** Le prestataire de paiement ne répond pas, ou la clé API est absente ou invalide. */
final class PaymentUnavailableException extends \RuntimeException
{
}
