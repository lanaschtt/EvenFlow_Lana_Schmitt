<?php

namespace App\Controller;

use App\Entity\Ticket;
use App\Service\TicketStorage;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Retéléchargement du billet. On sert le PDF déjà produit par le worker : rien n'est généré dans cette requête.
 * Voter implicite : seul le propriétaire de l'inscription passe (403 sinon).
 */
final class TicketDownloadController
{
    public function __construct(private readonly TicketStorage $storage)
    {
    }

    #[Route('/api/tickets/{id}/pdf', name: 'ticket_pdf', methods: ['GET'], requirements: ['id' => Requirement::UUID])]
    #[IsGranted('ROLE_USER')]
    #[IsGranted(new Expression('user === subject.getRegistration().getUser()'), subject: 'ticket', message: 'Ce billet ne vous appartient pas.')]
    public function __invoke(#[MapEntity(id: 'id')] Ticket $ticket): Response
    {
        if (!$this->storage->has($ticket)) {
            throw new ConflictHttpException('Votre billet est en cours de préparation, réessayez dans quelques instants.');
        }

        $response = new BinaryFileResponse($this->storage->pathFor($ticket), 200, ['Content-Type' => 'application/pdf']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'billet-eventflow.pdf');

        return $response;
    }
}
