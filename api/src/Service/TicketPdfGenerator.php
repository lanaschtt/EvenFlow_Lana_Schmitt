<?php

namespace App\Service;

use App\Entity\Ticket;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Twig\Environment;

/** Template Twig -> HTML -> PDF (dompdf). Le QR code contient l'identifiant du billet. */
final class TicketPdfGenerator
{
    public function __construct(private readonly Environment $twig)
    {
    }

    public function generate(Ticket $ticket): string
    {
        $html = $this->twig->render('ticket/ticket.html.twig', [
            'ticket' => $ticket,
            'event' => $ticket->getRegistration()->getEvent(),
            'email' => $ticket->getRegistration()->getUser()?->getUserIdentifier(),
            'qr' => $this->qrCodeDataUri($ticket->getId()->toRfc4122()),
        ]);

        $options = new Options();
        $options->set('isRemoteEnabled', false); // rien n'est téléchargé pendant le rendu
        $options->set('defaultFont', 'DejaVu Sans'); // accents français
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }

    /** SVG : pas besoin de l'extension GD (absente de l'image) et net à toute taille. */
    private function qrCodeDataUri(string $content): string
    {
        $result = (new Builder(writer: new SvgWriter(), data: $content, size: 260, margin: 0))->build();

        return $result->getDataUri();
    }
}
