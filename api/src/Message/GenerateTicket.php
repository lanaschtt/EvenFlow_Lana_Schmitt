<?php

namespace App\Message;

/**
 * Demande de génération du PDF du billet et d'envoi du mail. Routé vers `async` (RabbitMQ).
 * On transporte l'id et non l'entité : le message reste minuscule et le handler relit l'état réel
 * (une inscription annulée entre-temps n'a plus de billet à envoyer).
 */
final readonly class GenerateTicket
{
    public function __construct(public int $registrationId)
    {
    }
}
