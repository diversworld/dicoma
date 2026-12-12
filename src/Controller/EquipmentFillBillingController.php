<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CompressorFillCylinder;
use App\Entity\EquipmentFillCharge;
use App\Entity\User;
use App\Service\EquipmentCashGuard;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EQUIPMENT_MANAGER')]
#[IsGranted('ROLE_EQUIPMENT_CASH')]
final class EquipmentFillBillingController extends AbstractController
{
    use EquipmentManagerClubTrait;
    #[Route('/equipment-manager/fill-billing', name: 'equipment_manager_fill_billing', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        $charges = $em->getRepository(EquipmentFillCharge::class)->findBy(['club' => $this->clubId()], ['id' => 'DESC'], 200);
        $batchIds = [];
        foreach ($charges as $charge) {
            if ($charge->getBatch()) {
                $batchIds[] = $charge->getBatch()->getId();
            }
        }

        $cylindersByBatchId = [];
        if ($batchIds) {
            foreach (array_unique($batchIds) as $batchId) {
                $cylindersByBatchId[$batchId] = [];
            }
            $cylinders = $em->getRepository(CompressorFillCylinder::class)
                ->createQueryBuilder('c')
                ->where('c.batch IN (:batches)')
                ->setParameter('batches', array_keys($cylindersByBatchId))
                ->orderBy('c.id', 'ASC')
                ->getQuery()
                ->getResult();
            foreach ($cylinders as $cylinder) {
                $batchId = $cylinder->getBatch()->getId();
                $cylindersByBatchId[$batchId][] = $cylinder;
            }
        }

        $breakdowns = [];
        foreach ($charges as $charge) {
            if (!$charge->getId()) {
                continue;
            }
            $rateCents = $charge->getCalculationRateCentsPerBarLiter();
            $totalTenths = $charge->getCalculationVolumeLitersTenths();
            if ($rateCents === null || $totalTenths === null) {
                continue;
            }

            $items = [];
            if ($charge->getBatch()) {
                $batchId = $charge->getBatch()->getId();
                foreach (($cylindersByBatchId[$batchId] ?? []) as $cylinder) {
                    $volume = $cylinder->getVolumeLiters();
                    $volumeTenths = $volume === null ? null : (int) round(((float) $volume) * 10);
                    $items[] = [
                        'label' => $cylinder->getIdentification(),
                        'volumeTenths' => $volumeTenths,
                    ];
                }
            } elseif ($charge->getLog()) {
                $items[] = [
                    'label' => $charge->getLog()->getCylinderIdentification(),
                    'volumeTenths' => $totalTenths,
                ];
            }

            $amountSum = 0;
            foreach ($items as $i => $item) {
                $volumeTenths = $item['volumeTenths'];
                $itemAmount = $volumeTenths === null ? null : (int) round(($volumeTenths / 10) * $rateCents);
                $items[$i]['amountCents'] = $itemAmount;
                if ($itemAmount !== null) {
                    $amountSum += $itemAmount;
                }
            }
            $diff = $charge->getAmountCents() - $amountSum;
            if ($diff !== 0) {
                for ($i = count($items) - 1; $i >= 0; $i--) {
                    if ($items[$i]['amountCents'] !== null) {
                        $items[$i]['amountCents'] += $diff;
                        break;
                    }
                }
            }

            $breakdowns[$charge->getId()] = [
                'rateCents' => $rateCents,
                'totalTenths' => $totalTenths,
                'items' => $items,
            ];
        }

        return $this->render('equipment_manager/fill_billing.html.twig', [
            'charges' => $charges,
            'breakdowns' => $breakdowns,
        ]);
    }

    #[Route('/equipment-manager/fill-billing/{id}/collect', name: 'equipment_manager_fill_collect', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function collect(int $id, Request $request, EntityManagerInterface $em, EquipmentCashGuard $guard): Response
    {
        $clubId = $this->clubId();
        if (!$this->isCsrfTokenValid('fill_collect_'.$id, $request->request->getString('_token'))) { throw $this->createAccessDeniedException(); }
        try {
            $em->wrapInTransaction(function () use ($em, $guard, $id, $clubId, $request): void {
                $charge = $em->find(EquipmentFillCharge::class, $id);
                if (!$charge || $charge->getClub()->getId() !== $clubId) { throw new \DomainException('Füllgebühr nicht gefunden.'); }
                $guard->lockAndAssertOpen($charge->getClub());
                $em->refresh($charge, LockMode::PESSIMISTIC_WRITE);
                $charge->collect($request->request->getString('method'), $this->getUser()->getUserIdentifier());
            });
            $this->addFlash('success', 'Füllgebühr bezahlt und im Kassenbuch erfasst.');
        } catch (\DomainException $e) { $this->addFlash('danger', $e->getMessage()); }
        return $this->redirectToRoute('equipment_manager_fill_billing', [], Response::HTTP_SEE_OTHER);
    }

    private function clubId(): int
    {
        return $this->equipmentClubId();
    }
}
