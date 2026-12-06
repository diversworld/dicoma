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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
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
        $response = $this->render('admin/recycle_bin/index.html.twig', [
            'entries' => $em->getRepository(RecycleBinEntry::class)->findBy([], ['deletedAt' => 'DESC']),
            'now' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ]);
        $response->setPrivate()->headers->addCacheControlDirective('no-store');
        return $response;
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

    #[Route('/{id}/delete', name: 'admin_recycle_bin_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, Request $request, RecycleBin $recycleBin, LoggerInterface $logger): Response
    {
        if (!$this->isCsrfTokenValid('recycle_delete_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiger CSRF-Token.');
        }
        if ($request->request->getString('confirm') !== '1') {
            $this->addFlash('warning', 'Die endgültige Löschung muss bestätigt werden.');
            return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
        }
        try {
            $retainedFile = $recycleBin->deletePermanently($id);
        } catch (\DomainException $exception) {
            $this->addFlash('warning', $exception->getMessage());
            return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
        } catch (\RuntimeException $exception) {
            $logger->error('Permanent recycle bin deletion failed.', ['entry_id' => $id, 'exception' => $exception]);
            $this->addFlash('warning', 'Endgültige Löschung fehlgeschlagen. Datei und Verknüpfungen müssen geprüft werden.');
            return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
        }
        $logger->notice('Recycle bin entry permanently deleted.', ['entry_id' => $id, 'actor' => $this->getUser()?->getUserIdentifier(), 'file_retained' => $retainedFile]);
        $this->addFlash('success', $retainedFile
            ? 'Eintrag endgültig gelöscht. Die Datei bleibt für weitere Papierkorbeinträge erhalten.'
            : 'Eintrag endgültig gelöscht. Verknüpfte aktive Dateien bleiben bestehen.');
        return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/file', name: 'admin_recycle_bin_file', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function inspectFile(int $id, EntityManagerInterface $em, RecycleBin $recycleBin, LoggerInterface $logger): Response
    {
        $entry = $em->find(RecycleBinEntry::class, $id);
        if (!$entry instanceof RecycleBinEntry || $entry->getObjectType() !== 'media') {
            throw $this->createNotFoundException();
        }
        try {
            $path = $recycleBin->mediaInspectionPath($entry);
        } catch (\DomainException $exception) {
            $this->addFlash('warning', $exception->getMessage());
            return $this->redirectToRoute('admin_recycle_bin', [], Response::HTTP_SEE_OTHER);
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($path));
        $response->setPrivate()->headers->addCacheControlDirective('no-store');
        $logger->notice('Recycle bin file accessed.', ['entry_id' => $id, 'actor' => $this->getUser()?->getUserIdentifier()]);
        return $response;
    }
}
