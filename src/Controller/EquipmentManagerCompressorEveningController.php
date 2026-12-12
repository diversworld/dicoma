<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Club;
use App\Entity\CompressorConfiguration;
use App\Entity\CompressorFillBatch;
use App\Entity\CompressorFillCylinder;
use App\Entity\CompressorFillSession;
use App\Entity\CompressorMaintenance;
use App\Entity\Tank;
use App\Entity\User;
use App\Service\EquipmentFillingService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
final class EquipmentManagerCompressorEveningController extends AbstractController
{
    use EquipmentManagerClubTrait;
    use CompressorAccessTrait;

    private function club(): Club
    {
        return $this->equipmentClub();
    }

    private function user(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function hours(string $raw): ?int
    {
        if (!preg_match('/^\d{1,6}([.,]\d)?$/D', $raw)) {
            return null;
        }

        return (int) round((float) str_replace(',', '.', $raw) * 10);
    }

    private function resolveFillingStations(EntityManagerInterface $em, Club $club, string $compressorName): int
    {
        $config = $em->getRepository(CompressorConfiguration::class)
            ->findOneBy(['club' => $club, 'name' => $compressorName]);

        return $config instanceof CompressorConfiguration
            ? $config->getFillingStations()
            : 4;
    }

    #[Route('/equipment-manager/compressor-evenings', name: 'equipment_manager_compressor_evenings', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $em, EquipmentFillingService $filling): Response
    {
        $this->denyUnlessCompressorViewer();

        $club = $this->club();
        $action = (string) $request->request->get('action', '');

        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted('ROLE_COMPRESSOR_OPERATOR');

            if (!$this->isCsrfTokenValid('compressor_evening_'.$action.'_'.$club->getId(), (string) $request->request->get('_token', ''))) {
                throw $this->createAccessDeniedException('CSRF');
            }

            if ($action === 'open') {
                $configId = filter_var($request->request->get('compressor_config'), FILTER_VALIDATE_INT) ?: null;
                $compressorName = trim((string) $request->request->get('compressor', ''));
                $hours = $this->hours(trim((string) $request->request->get('hours', '')));
                $notes = trim((string) $request->request->get('notes', ''));

                $compressorConfig = null;
                if ($configId !== null) {
                    $candidate = $em->find(CompressorConfiguration::class, $configId);
                    if ($candidate instanceof CompressorConfiguration && $candidate->getClub()->getId() === $club->getId()) {
                        $compressorConfig = $candidate;
                        $compressorName = $candidate->getName();
                    }
                }

                $lastFilter = $em->getRepository(CompressorMaintenance::class)
                    ->findOneBy(['club' => $club, 'compressor' => $compressorName, 'kind' => 'filter'], ['performedAt' => 'DESC']);
                $today = new \DateTimeImmutable('today');

                if (
                    $compressorName === ''
                    || mb_strlen($compressorName) > 100
                    || $hours === null
                    || mb_strlen($notes) > 2000
                    || $request->request->get('system_check') !== '1'
                    || $request->request->get('filter_check') !== '1'
                    || $request->request->get('air_check') !== '1'
                ) {
                    $this->addFlash('danger', 'Anlagenkennung, Betriebsstunden und alle drei tatsaechlich durchgefuehrten Kontrollen sind erforderlich.');
                } elseif (!$lastFilter || !$lastFilter->getDueAt() || $lastFilter->getDueAt() < $today) {
                    $this->addFlash('danger', 'Keine gueltige Filterwartung dokumentiert. Zuerst Filterwechsel und Faelligkeit im Wartungsbuch eintragen.');
                } else {
                    $fillingStations = $compressorConfig?->getFillingStations() ?? $this->resolveFillingStations($em, $club, $compressorName);
                    $session = new CompressorFillSession($club, $this->user(), $compressorName, $hours, $notes ?: null, $fillingStations);
                    $em->persist($session);
                    $em->flush();

                    $this->addFlash('success', 'Fuellabend gestartet.');

                    return $this->redirectToRoute(
                        'equipment_manager_compressor_evenings',
                        ['session' => $session->getId()],
                        Response::HTTP_SEE_OTHER
                    );
                }
            } elseif ($action === 'batch' || $action === 'close') {
                $id = filter_var($request->request->get('session_id'), FILTER_VALIDATE_INT);
                $session = $id ? $em->find(CompressorFillSession::class, $id) : null;
                if (!$session || $session->getClub()->getId() !== $club->getId() || $session->getClosedAt()) {
                    throw $this->createNotFoundException('Offener Fuellabend nicht gefunden.');
                }

                if ($action === 'close') {
                    $hours = $this->hours(trim($request->request->getString('closing_hours')));
                    try {
                        $em->wrapInTransaction(function () use ($em, $session, $club, $hours): void {
                            $em->refresh($session, LockMode::PESSIMISTIC_WRITE);
                            if ($session->getClub()->getId() !== $club->getId() || $session->getClosedAt()) {
                                throw new \DomainException('Fuellabend ist bereits geschlossen oder gehoert nicht zum Verein.');
                            }
                            if ($hours === null || $hours < $session->getOpeningHoursTenths()) {
                                throw new \DomainException('Abschliessende Betriebsstunden fehlen oder liegen vor dem Anfangsstand.');
                            }
                            $session->close($hours);
                        });
                        $this->addFlash('success', 'Fuellabend abgeschlossen.');
                    } catch (\DomainException $e) {
                        $this->addFlash('danger', $e->getMessage());
                    }

                    return $this->redirectToRoute(
                        'equipment_manager_compressor_evenings',
                        ['session' => $session->getId()],
                        Response::HTTP_SEE_OTHER
                    );
                }

                $pressure = filter_var($request->request->get('pressure'), FILTER_VALIDATE_INT);
                $notes = trim((string) $request->request->get('notes', ''));
                $cylinders = [];
                $seen = [];
                $error = null;

                $maxStations = max(1, $session->getFillingStations());
                for ($i = 1; $i <= $maxStations; ++$i) {
                    $name = trim((string) $request->request->get('cylinder_'.$i, ''));
                    $tankId = filter_var($request->request->get('tank_'.$i), FILTER_VALIDATE_INT);
                    $volumeRaw = trim((string) $request->request->get('volume_'.$i, ''));
                    if ($name === '' && !$tankId && $volumeRaw === '') {
                        continue;
                    }

                    $tank = $tankId ? $em->find(Tank::class, $tankId) : null;
                    if ($tankId && (!$tank || $tank->getClub()?->getId() !== $club->getId())) {
                        $error = 'Die ausgewaehlte Flasche gehoert nicht zum Verein.';
                        break;
                    }

                    $volume = $volumeRaw !== '' ? (float) str_replace(',', '.', $volumeRaw) : null;
                    if ($volume !== null && ($volume < 0.1 || $volume > 100.0)) {
                        $error = 'Flaschengroesse ist ungueltig.';
                        break;
                    }

                    if ($tank instanceof Tank) {
                        $name = $tank->getInventory().' – '.$tank->getSerialnumber();
                        $volume = $tank->getVolumeLiters();
                    }
                    if ($name === '' || $volume === null) {
                        $error = 'Jede Flasche benoetigt Kennung und Flaschengroesse.';
                        break;
                    }
                    if (mb_strlen($name) > 100) {
                        $error = 'Flaschenkennung ist zu lang.';
                        break;
                    }
                    if (isset($seen[$name])) {
                        $error = 'Flaschenkennung wurde doppelt eingetragen.';
                        break;
                    }
                    $seen[$name] = true;

                    $cylinders[] = [$name, $tank, $volume];
                }

                if ($error !== null) {
                    $this->addFlash('danger', $error);
                    return $this->redirectToRoute('equipment_manager_compressor_evenings', ['session' => $session->getId()], Response::HTTP_SEE_OTHER);
                }
                if (!$pressure || $pressure < 1 || $pressure > 350 || mb_strlen($notes) > 2000) {
                    $this->addFlash('danger', 'Enddruck und Bemerkung sind ungueltig.');
                    return $this->redirectToRoute('equipment_manager_compressor_evenings', ['session' => $session->getId()], Response::HTTP_SEE_OTHER);
                }
                if ($cylinders === []) {
                    $this->addFlash('danger', 'Bitte mindestens eine Flasche angeben.');
                    return $this->redirectToRoute('equipment_manager_compressor_evenings', ['session' => $session->getId()], Response::HTTP_SEE_OTHER);
                }
                if ($request->request->get('cylinder_check') !== '1') {
                    $this->addFlash('danger', 'Bitte bestaetigen, dass alle Flaschen tatsaechlich gefuellt wurden.');
                    return $this->redirectToRoute('equipment_manager_compressor_evenings', ['session' => $session->getId()], Response::HTTP_SEE_OTHER);
                }

                $batch = new CompressorFillBatch($session, $this->user(), $pressure, $notes ?: null);
                $entries = [];
                foreach ($cylinders as $cylinder) {
                    $entries[] = new CompressorFillCylinder($batch, $cylinder[0], $cylinder[1], $cylinder[2]);
                }

                $priceCents = $club->getCompressorFillPricePerBarLiterCents();
                if ($priceCents === null) {
                    $this->addFlash('danger', 'Preis pro Bar-Liter ist nicht konfiguriert. Bitte in den Vereinsdaten hinterlegen.');
                    return $this->redirectToRoute('equipment_manager_compressor_evenings', ['session' => $session->getId()], Response::HTTP_SEE_OTHER);
                }

                $totalLiters = 0.0;
                $totalLitersTenths = 0;
                foreach ($cylinders as $cylinder) {
                    $totalLiters += (float) $cylinder[2];
                    $totalLitersTenths += (int) round(((float) $cylinder[2]) * 10);
                }
                $feeCents = (int) round($totalLiters * $priceCents);
                $fee = intdiv($feeCents, 100).'.'.str_pad((string) ($feeCents % 100), 2, '0', STR_PAD_LEFT);

                try {
                    $filling->save($club, $batch, $fee, $entries, $priceCents, $totalLitersTenths);
                } catch (\DomainException $e) {
                    $this->addFlash('danger', $e->getMessage());
                    return $this->redirectToRoute('equipment_manager_compressor_evenings', ['session' => $session->getId()], Response::HTTP_SEE_OTHER);
                }

                $this->addFlash(
                    'success',
                    new TranslatableMessage(
                        'Füllvorgang dokumentiert: Anzahl Flaschen %count%, gemeinsamer Enddruck %pressure% bar.',
                        ['%count%' => count($cylinders), '%pressure%' => $pressure]
                    )
                );

                return $this->redirect(
                    $this->generateUrl('equipment_manager_compressor_evenings', ['session' => $session->getId()]).'#naechste-fuellung',
                    Response::HTTP_SEE_OTHER
                );
            } elseif ($action === 'maintenance') {
                $name = trim((string) $request->request->get('compressor', ''));
                $kind = (string) $request->request->get('kind', '');
                $desc = trim((string) $request->request->get('description', ''));
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('performed', ''));
                $dueRaw = (string) $request->request->get('due', '');
                $due = $dueRaw !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dueRaw) : null;

                if (
                    $name === ''
                    || mb_strlen($name) > 100
                    || !in_array($kind, ['filter', 'air_analysis', 'inspection', 'repair'], true)
                    || $desc === ''
                    || mb_strlen($desc) > 2000
                    || !$date
                    || ($dueRaw !== '' && !$due)
                    || ($due && $due < $date)
                ) {
                    $this->addFlash('danger', 'Wartungsangaben ungueltig.');
                } else {
                    $em->persist(new CompressorMaintenance($club, $this->user(), $name, $kind, $desc, $date, $due ?: null));
                    $em->flush();

                    $this->addFlash('success', 'Wartungsnachweis erfasst.');

                    return $this->redirectToRoute('equipment_manager_compressor_evenings', [], Response::HTTP_SEE_OTHER);
                }
            }
        }

        $selectedId = filter_var($request->query->get('session'), FILTER_VALIDATE_INT);
        $selected = $selectedId ? $em->find(CompressorFillSession::class, $selectedId) : null;
        if ($selected && $selected->getClub()->getId() !== $club->getId()) {
            throw $this->createNotFoundException();
        }

        $compressorConfigs = $em->getRepository(CompressorConfiguration::class)
            ->findBy(['club' => $club], ['name' => 'ASC']);

        $sessions = $em->getRepository(CompressorFillSession::class)
            ->findBy(['club' => $club], ['openedAt' => 'DESC'], 100);
        $batches = $selected
            ? $em->getRepository(CompressorFillBatch::class)->findBy(['session' => $selected], ['filledAt' => 'DESC'])
            : [];
        $items = [];
        foreach ($batches as $batch) {
            $items[$batch->getId()] = $em->getRepository(CompressorFillCylinder::class)->findBy(['batch' => $batch]);
        }

        return $this->render('equipment_manager/compressor_evenings.html.twig', [
            'sessions' => $sessions,
            'selected' => $selected,
            'batches' => $batches,
            'items' => $items,
            'tanks' => $em->getRepository(Tank::class)->findBy(['club' => $club], ['id' => 'ASC']),
            'maintenance' => $em->getRepository(CompressorMaintenance::class)->findBy(['club' => $club], ['performedAt' => 'DESC'], 30),
            'compressorConfigs' => $compressorConfigs,
        ]);
    }

    #[Route('/equipment-manager/compressor-evenings/export.csv', name: 'equipment_manager_compressor_evenings_csv', methods: ['GET'])]
    public function csv(Request $request, EntityManagerInterface $em, TranslatorInterface $translator): Response
    {
        $this->denyUnlessCompressorViewer();

        $club = $this->club();
        $sessions = $em->getRepository(CompressorFillSession::class)->findBy(['club' => $club], ['openedAt' => 'ASC']);

        $rows = [];
        foreach ($sessions as $session) {
            foreach ($em->getRepository(CompressorFillBatch::class)->findBy(['session' => $session], ['filledAt' => 'ASC']) as $batch) {
                foreach ($em->getRepository(CompressorFillCylinder::class)->findBy(['batch' => $batch]) as $cylinder) {
                    $rows[] = [$session, $batch, $cylinder];
                }
            }
        }

        $locale = $request->getLocale();

        $response = new StreamedResponse(static function () use ($rows, $translator, $locale): void {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");

            $headers = ['Fuellabend', 'Datum', 'Kompressor', 'Bediener', 'Betriebsstunden', 'Fuellvorgang', 'Fueller', 'Flasche', 'Enddruck bar'];
            fputcsv($out, array_map(static fn (string $key): string => $translator->trans($key, [], 'messages', $locale), $headers), ';', escape: '\\');

            foreach ($rows as $row) {
                [$session, $batch, $cylinder] = $row;

                $safe = static function ($value): string {
                    $value = (string) $value;
                    return preg_match('/^[=+@\-\t\r]/u', $value) ? "'".$value : $value;
                };

                fputcsv($out, [
                    $session->getId(),
                    $session->getOpenedAt()->format('Y-m-d H:i'),
                    $safe($session->getCompressor()),
                    $safe($session->getOperator()),
                    $session->getOpeningHoursTenths() / 10,
                    $batch->getId(),
                    $safe($batch->getRecordedBy()),
                    $safe($cylinder->getIdentification()),
                    $batch->getEndPressureBar(),
                ], ';', escape: '\\');
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="kompressor-fuellungen.csv"');

        return $response;
    }
}

