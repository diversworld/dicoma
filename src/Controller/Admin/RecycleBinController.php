<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\RecycleBinEntry;
use App\Service\PortalNavigation;
use App\Service\RecycleBin;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/recycle-bin', defaults: DashboardController::ROUTE_DEFAULTS)]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class RecycleBinController extends AbstractController
{
    #[Route('', name: 'admin_recycle_bin', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        return $this->render('admin/recycle_bin/index.html.twig', [
            'entries' => $em->getRepository(RecycleBinEntry::class)->findBy([], ['deletedAt' => 'DESC']),
            'now' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ]);
    }

    #[Route('/{id}/restore', name: 'admin_recycle_bin_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restore(int $id, Request $request, RecycleBin $recycleBin, PortalNavigation $navigation, LoggerInterface $logger): Response
    {
        if (!$this->isCsrfTokenValid('recycle_restore_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiger CSRF-Token.');
        }
        try {
            $entry = $recycleBin->restore($id);
        } catch (\DomainException $exception) {
            $this->addFlash('warning', $exception->getMessage());
            return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
        } catch (ForeignKeyConstraintViolationException|UniqueConstraintViolationException $exception) {
            $logger->warning('Recycle bin restore blocked by a database conflict.', ['entry_id' => $id, 'exception' => $exception]);
            $this->addFlash('warning', 'Wiederherstellung nicht möglich: Ein verknüpftes Objekt fehlt oder ein Datensatz steht im Konflikt.');
            return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
        }
        if (!$navigation->invalidatePublicPages($entry->getClub()->getId())) {
            $logger->warning('Public navigation cache could not be invalidated.', ['club_id' => $entry->getClub()->getId()]);
        }
        $logger->notice('Recycle bin entry restored.', ['entry_id' => $id, 'actor' => $this->getUser()?->getUserIdentifier()]);
        $this->addFlash('success', 'Objekt wurde wiederhergestellt.');
        return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
    }
}
