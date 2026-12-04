<?php

namespace App\Service;

use App\Entity\Ticket;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Où vivent les PDF générés. `var/` est un volume Docker partagé entre l'api et le worker :
 * le worker écrit, l'api sert le fichier au téléchargement sans jamais le (re)générer.
 */
final class TicketStorage
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/tickets/%kernel.environment%')]
        private readonly string $directory,
    ) {
    }

    public function pathFor(Ticket $ticket): string
    {
        return $this->directory.'/'.$ticket->getId()->toRfc4122().'.pdf';
    }

    public function has(Ticket $ticket): bool
    {
        return is_file($this->pathFor($ticket));
    }

    public function write(Ticket $ticket, string $pdf): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Dossier des billets inaccessible : '.$this->directory);
        }
        // Écriture atomique : un téléchargement ne voit jamais un PDF à moitié écrit.
        $tmp = $this->pathFor($ticket).'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, $pdf);
        rename($tmp, $this->pathFor($ticket));
    }
}
