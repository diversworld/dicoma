<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Courses;
use App\Entity\Member;
use App\Entity\Schedule;
use App\Entity\User;
use App\Enum\CourseParticipantStatus;
use App\Repository\MemberRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(User::ROLE_TRAINING_MANAGER)]
final class TrainingManagerPortalController extends AbstractController
{
    #[Route('/training-manager-portal', name: 'training_manager_portal_dashboard', methods: ['GET'])]
    public function dashboard(EntityManagerInterface $em, MemberRepository $members): Response
    {
        $club = $this->getClub();
        $instructors = $members->findInstructors($club);
        $courses = $this->loadManageableCourses($em, $club);

        $today = new \DateTimeImmutable('today');
        $active = 0;
        $missingLead = 0;
        $missingScheduleInstructor = 0;
        $totals = [
            'courses' => count($courses),
            'participants' => 0,
            'appointmentsUpcoming' => 0,
            'appointmentsPast' => 0,
        ];

        foreach ($courses as $course) {
            $totals['participants'] += $course->getParticipants()->count();
            if ($course->getLeadInstructor() === null) {
                ++$missingLead;
            }

            $hasUpcoming = false;
            foreach ($course->getSchedule() as $appointment) {
                $date = $appointment->getStartDate();
                if ($date === null) {
                    continue;
                }
                if ($date->format('Y-m-d') >= $today->format('Y-m-d')) {
                    ++$totals['appointmentsUpcoming'];
                    $hasUpcoming = true;
                    if ($appointment->getInstructor() === null) {
                        ++$missingScheduleInstructor;
                    }
                } else {
                    ++$totals['appointmentsPast'];
                }
            }
            if ($hasUpcoming) {
                ++$active;
            }
        }

        $instructorLoad = $this->includeAllInstructors($this->calculateInstructorLoad($em, $club, 90), $instructors);
        $instructorBalance = $this->calculateInstructorBalance($instructorLoad);

        $instructorStatsThisYear = $this->calculateInstructorYearStats($em, $club);
        $instructorYearRows = $this->buildInstructorYearRows($instructorStatsThisYear, $instructors);
        $kpis = $this->calculateYearlyKpis($em, $club);

        return $this->render('training_manager_portal/dashboard.html.twig', [
            'totals' => $totals,
            'active' => $active,
            'missingLead' => $missingLead,
            'missingScheduleInstructor' => $missingScheduleInstructor,
            'instructorLoad' => $instructorLoad,
            'instructorYearRows' => $instructorYearRows,
            'instructorBalance' => $instructorBalance,
            'kpis' => $kpis,
        ]);
    }

    #[Route('/training-manager-portal/courses', name: 'training_manager_portal_courses', methods: ['GET'])]
    public function courses(EntityManagerInterface $em, MemberRepository $members): Response
    {
        $club = $this->getClub();
        $courses = $this->loadManageableCourses($em, $club);
        $instructors = $members->findInstructors($club);

        $instructorLoad = $this->includeAllInstructors($this->calculateInstructorLoad($em, $club, 90), $instructors);
        $instructorBalance = $this->calculateInstructorBalance($instructorLoad);
        $instructorMeta = [];
        foreach ($instructorLoad as $row) {
            $instructorMeta[(int) $row['id']] = $row;
        }

        $recommendedInstructorId = null;
        $recommendedHours = null;
        $recommendedCourses = null;
        foreach ($instructorMeta as $id => $row) {
            $hours = (float) $row['hours'];
            $courses = (int) $row['courseCount'];
            if ($recommendedHours === null
                || $hours < $recommendedHours
                || ($hours === $recommendedHours && $courses < (int) $recommendedCourses)
            ) {
                $recommendedInstructorId = $id;
                $recommendedHours = $hours;
                $recommendedCourses = $courses;
            }
        }
        usort($instructors, static function (Member $a, Member $b) use ($instructorMeta): int {
            $hoursA = (float) ($instructorMeta[$a->getId() ?? 0]['hours'] ?? 0.0);
            $hoursB = (float) ($instructorMeta[$b->getId() ?? 0]['hours'] ?? 0.0);
            $cmp = $hoursA <=> $hoursB;
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcasecmp((string) $a, (string) $b);
        });

        $today = new \DateTimeImmutable('today');
        $rows = [];
        foreach ($courses as $course) {
            $participants = $course->getParticipants()->count();
            $capacity = $course->getMaxParticipants();
            $past = 0;
            $upcoming = 0;
            $unassigned = 0;
            foreach ($course->getSchedule() as $appointment) {
                $date = $appointment->getStartDate();
                if ($date === null) {
                    continue;
                }
                if ($date->format('Y-m-d') >= $today->format('Y-m-d')) {
                    ++$upcoming;
                    if ($appointment->getInstructor() === null) {
                        ++$unassigned;
                    }
                } else {
                    ++$past;
                }
            }
            $rows[] = [
                'course' => $course,
                'id' => $course->getId(),
                'title' => (string) $course,
                'status' => $course->getStatus()->label(),
                'leadInstructor' => $course->getLeadInstructor(),
                'participants' => $participants,
                'capacity' => $capacity,
                'occupancy' => $capacity && $capacity > 0 ? round(100 * $participants / $capacity) : null,
                'past' => $past,
                'upcoming' => $upcoming,
                'unassignedUpcoming' => $unassigned,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['upcoming'] <=> $a['upcoming']) ?: ($b['id'] <=> $a['id']));

        return $this->render('training_manager_portal/courses.html.twig', [
            'courses' => $rows,
            'instructors' => $instructors,
            'instructorMeta' => $instructorMeta,
            'instructorBalance' => $instructorBalance,
            'recommendedInstructorId' => $recommendedInstructorId,
        ]);
    }

    /** @param list<array{id:int,name:string,appointments:int,hours:float,upcoming:int,courseCount:int,parallelDays:int,maxParallel:int}> $instructorLoad
     *  @param list<Member> $instructors
     *  @return list<array{id:int,name:string,appointments:int,hours:float,upcoming:int,courseCount:int,parallelDays:int,maxParallel:int}>
     */
    private function includeAllInstructors(array $instructorLoad, array $instructors): array
    {
        $byId = [];
        foreach ($instructorLoad as $row) {
            $byId[(int) $row['id']] = $row;
        }

        foreach ($instructors as $instructor) {
            $id = $instructor->getId();
            if ($id === null) {
                continue;
            }
            if (!isset($byId[$id])) {
                $byId[$id] = [
                    'id' => $id,
                    'name' => (string) $instructor,
                    'appointments' => 0,
                    'hours' => 0.0,
                    'upcoming' => 0,
                    'courseCount' => 0,
                    'parallelDays' => 0,
                    'maxParallel' => 0,
                ];
            }
        }

        $items = array_values($byId);
        usort($items, static fn (array $a, array $b): int =>
            ($b['hours'] <=> $a['hours'])
            ?: ($b['courseCount'] <=> $a['courseCount'])
            ?: ($b['appointments'] <=> $a['appointments']));

        return $items;
    }

    /** @param array<int, array{courses:int, appointments:int, hours:float, maxParallel:int, parallelDays:int}> $instructorStats
     *  @param list<Member> $instructors
     *  @return list<array{id:int,name:string,courses:int,appointments:int,hours:float,maxParallel:int,parallelDays:int}>
     */
    private function buildInstructorYearRows(array $instructorStats, array $instructors): array
    {
        $rows = [];
        foreach ($instructors as $instructor) {
            $id = $instructor->getId();
            if ($id === null) {
                continue;
            }

            $stat = $instructorStats[$id] ?? ['courses' => 0, 'appointments' => 0, 'hours' => 0.0, 'maxParallel' => 0, 'parallelDays' => 0];
            $rows[] = [
                'id' => $id,
                'name' => (string) $instructor,
                'courses' => (int) $stat['courses'],
                'appointments' => (int) $stat['appointments'],
                'hours' => (float) $stat['hours'],
                'parallelDays' => (int) $stat['parallelDays'],
                'maxParallel' => (int) $stat['maxParallel'],
            ];
        }

        usort($rows, static fn (array $a, array $b): int =>
            ($b['hours'] <=> $a['hours'])
            ?: ($b['courses'] <=> $a['courses'])
            ?: ($b['appointments'] <=> $a['appointments'])
            ?: strcasecmp((string) $a['name'], (string) $b['name']));

        return $rows;
    }

    #[Route('/training-manager-portal/courses/{id}/assign', name: 'training_manager_portal_course_assign', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function assignCourseInstructor(int $id, Request $request, EntityManagerInterface $em, MemberRepository $members): Response
    {
        $club = $this->getClub();
        $course = $em->getRepository(Courses::class)->find($id);
        if (!$course instanceof Courses || $course->getClub()?->getId() !== $club->getId()) {
            throw $this->createNotFoundException('Kurs nicht gefunden.');
        }
        if (!$this->isGranted(\App\Security\Voter\CourseManagementVoter::MANAGE, $course)) {
            throw $this->createAccessDeniedException('Keine Berechtigung für diesen Kurs.');
        }

        $token = (string) $request->request->get('_token', '');
        if (!$this->isCsrfTokenValid('training_manager_assign_'.$id, $token)) {
            $this->addFlash('danger', 'Sicherheitsprüfung fehlgeschlagen. Bitte erneut versuchen.');
            return $this->redirectToRoute('training_manager_portal_courses');
        }

        $instructorId = filter_var($request->request->get('instructor'), FILTER_VALIDATE_INT) ?: null;
        $applyToUpcoming = (bool) $request->request->get('applyToUpcoming');
        $replaceUpcoming = (bool) $request->request->get('replaceUpcoming');

        if ($instructorId === null) {
            $course->setLeadInstructor(null);
            $em->flush();
            $this->addFlash('success', 'Kursleitung wurde entfernt.');
            return $this->redirectToRoute('training_manager_portal_courses');
        }

        $instructor = $em->getRepository(Member::class)->find($instructorId);
        if (!$instructor instanceof Member || $instructor->getClub()?->getId() !== $club->getId()) {
            $this->addFlash('danger', 'Ausbilder wurde nicht gefunden.');
            return $this->redirectToRoute('training_manager_portal_courses');
        }

        $allowedInstructors = $members->findInstructors($club);
        $allowedIds = array_map(static fn (Member $member): ?int => $member->getId(), $allowedInstructors);
        if (!in_array($instructor->getId(), $allowedIds, true)) {
            $this->addFlash('danger', 'Dieses Mitglied ist nicht als Ausbilder freigeschaltet.');
            return $this->redirectToRoute('training_manager_portal_courses');
        }

        $course->setLeadInstructor($instructor);

        if ($applyToUpcoming) {
            $today = new \DateTimeImmutable('today');
            foreach ($course->getSchedule() as $appointment) {
                $date = $appointment->getStartDate();
                if ($date === null || $date->format('Y-m-d') < $today->format('Y-m-d')) {
                    continue;
                }
                if ($appointment->getInstructor() === null || $replaceUpcoming) {
                    $appointment->setInstructor($instructor);
                }
            }
        }

        $em->flush();
        $this->addFlash('success', 'Ausbilder-Zuweisung gespeichert.');

        return $this->redirectToRoute('training_manager_portal_courses');
    }

    #[Route('/training-manager-portal/kpis', name: 'training_manager_portal_kpis', methods: ['GET'])]
    public function kpis(EntityManagerInterface $em, Request $request): Response
    {
        $club = $this->getClub();
        $kpisByYear = $this->calculateYearlyKpis($em, $club);
        $years = array_keys($kpisByYear);
        rsort($years);

        $selected = filter_var($request->query->get('year'), FILTER_VALIDATE_INT) ?: ((int) ($years[0] ?? (int) (new \DateTimeImmutable())->format('Y')));
        $selected = isset($kpisByYear[$selected]) ? $selected : (int) ($years[0] ?? $selected);

        return $this->render('training_manager_portal/kpis.html.twig', [
            'kpisByYear' => $kpisByYear,
            'years' => $years,
            'selectedYear' => $selected,
            'selected' => $kpisByYear[$selected] ?? null,
        ]);
    }

    private function getClub(): \App\Entity\Club
    {
        $user = $this->getUser();
        $member = $user instanceof User ? $user->getMember() : null;
        $club = $member?->getClub();
        if ($club === null) {
            throw $this->createAccessDeniedException('Keine Vereinszuordnung.');
        }
        return $club;
    }

    /** @return list<Courses> */
    private function loadManageableCourses(EntityManagerInterface $em, \App\Entity\Club $club): array
    {
        $courses = $em->getRepository(Courses::class)
            ->createQueryBuilder('c')
            ->leftJoin('c.schedule', 's')->addSelect('s')
            ->leftJoin('c.participants', 'p')->addSelect('p')
            ->where('c.club = :club')
            ->setParameter('club', $club)
            ->orderBy('c.id', 'DESC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(
            $courses,
            fn (Courses $course): bool => $this->isGranted(\App\Security\Voter\CourseManagementVoter::MANAGE, $course)
        ));
    }

    /** @return list<array{name:string, appointments:int, hours:float, upcoming:int}> */
    private function calculateInstructorLoad(EntityManagerInterface $em, \App\Entity\Club $club, int $days = 90): array
    {
        $today = new \DateTimeImmutable('today');
        $until = $today->modify('+' . $days . ' days');

        $items = [];
        $intervalsByInstructor = [];
        $qb = $em->getRepository(Schedule::class)->createQueryBuilder('s')
            ->leftJoin('s.courses', 'c')->addSelect('c')
            ->leftJoin('s.instructor', 'i')->addSelect('i')
            ->andWhere('c.club = :club')
            ->andWhere('s.startDate >= :since AND s.startDate <= :until')
            ->setParameter('club', $club)
            ->setParameter('since', $today->format('Y-m-d'))
            ->setParameter('until', $until->format('Y-m-d'));

        foreach ($qb->getQuery()->getResult() as $schedule) {
            if (!$schedule instanceof Schedule) {
                continue;
            }
            $instructor = $schedule->getInstructor();
            if ($instructor?->getId() === null) {
                continue;
            }
            $id = $instructor->getId();
            if (!isset($items[$id])) {
                $items[$id] = [
                    'id' => $id,
                    'name' => (string) $instructor,
                    'appointments' => 0,
                    'hours' => 0.0,
                    'upcoming' => 0,
                    'courses' => [],
                    'parallelDays' => 0,
                    'maxParallel' => 1,
                ];
            }
            ++$items[$id]['appointments'];
            ++$items[$id]['upcoming'];
            $items[$id]['hours'] += $schedule->getDurationHours() ?? 0.0;

            $courseId = $schedule->getCourses()?->getId();
            if ($courseId !== null) {
                $items[$id]['courses'][$courseId] = true;
            }

            $date = $schedule->getStartDate();
            if ($date !== null) {
                $dateKey = $date->format('Y-m-d');
                $start = $schedule->getStartTime();
                $durationMinutes = $schedule->getDuration();
                if ($start !== null && $durationMinutes !== null && $durationMinutes > 0) {
                    $startMinutes = ((int) $start->format('H')) * 60 + (int) $start->format('i');
                    $endMinutes = $startMinutes + $durationMinutes;
                    $intervalsByInstructor[$id][$dateKey][] = [$startMinutes, $endMinutes];
                } else {
                    $intervalsByInstructor[$id][$dateKey][] = [0, 24 * 60];
                }
            }
        }

        foreach ($items as $instructorId => &$row) {
            $row['courseCount'] = count($row['courses']);
            unset($row['courses']);

            $parallelDays = 0;
            $maxParallel = 1;
            foreach (($intervalsByInstructor[$instructorId] ?? []) as $intervals) {
                if (count($intervals) > 1) {
                    ++$parallelDays;
                }
                $maxParallel = max($maxParallel, $this->maxOverlap($intervals));
            }
            $row['parallelDays'] = $parallelDays;
            $row['maxParallel'] = $maxParallel;
        }
        unset($row);

        $items = array_values($items);
        usort($items, static fn (array $a, array $b): int =>
            ($b['hours'] <=> $a['hours'])
            ?: ($b['courseCount'] <=> $a['courseCount'])
            ?: ($b['appointments'] <=> $a['appointments']));

        return $items;
    }

    /** @param list<array{0:int,1:int}> $intervals */
    private function maxOverlap(array $intervals): int
    {
        if (count($intervals) <= 1) {
            return count($intervals) === 1 ? 1 : 0;
        }

        $events = [];
        foreach ($intervals as [$start, $end]) {
            $events[] = [$start, 1];
            $events[] = [$end, -1];
        }
        usort($events, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));

        $active = 0;
        $max = 0;
        foreach ($events as [, $delta]) {
            $active += $delta;
            $max = max($max, $active);
        }

        return max(0, $max);
    }

    /** @return array<int, array{courses:int, appointments:int, hours:float, maxParallel:int, parallelDays:int}> */
    private function calculateInstructorYearStats(EntityManagerInterface $em, \App\Entity\Club $club): array
    {
        $today = new \DateTimeImmutable('today');
        $start = new \DateTimeImmutable($today->format('Y') . '-01-01');
        $until = new \DateTimeImmutable($today->format('Y') . '-12-31');

        $stats = [];
        $intervalsByInstructor = [];
        $courseIdsByInstructor = [];
        $qb = $em->getRepository(Schedule::class)->createQueryBuilder('s')
            ->leftJoin('s.courses', 'c')->addSelect('c')
            ->leftJoin('s.instructor', 'i')->addSelect('i')
            ->andWhere('c.club = :club')
            ->andWhere('s.startDate >= :since AND s.startDate <= :until')
            ->setParameter('club', $club)
            ->setParameter('since', $start->format('Y-m-d'))
            ->setParameter('until', $until->format('Y-m-d'));

        foreach ($qb->getQuery()->getResult() as $schedule) {
            if (!$schedule instanceof Schedule) {
                continue;
            }
            $instructor = $schedule->getInstructor();
            $id = $instructor?->getId();
            if ($id === null) {
                continue;
            }
            if (!isset($stats[$id])) {
                $stats[$id] = ['courses' => 0, 'appointments' => 0, 'hours' => 0.0, 'maxParallel' => 1, 'parallelDays' => 0];
            }
            ++$stats[$id]['appointments'];
            $stats[$id]['hours'] += $schedule->getDurationHours() ?? 0.0;

            $courseId = $schedule->getCourses()?->getId();
            if ($courseId !== null) {
                $courseIdsByInstructor[$id][$courseId] = true;
            }
            $date = $schedule->getStartDate();
            if ($date !== null) {
                $dateKey = $date->format('Y-m-d');
                $startTime = $schedule->getStartTime();
                $durationMinutes = $schedule->getDuration();
                if ($startTime !== null && $durationMinutes !== null && $durationMinutes > 0) {
                    $startMinutes = ((int) $startTime->format('H')) * 60 + (int) $startTime->format('i');
                    $endMinutes = $startMinutes + $durationMinutes;
                    $intervalsByInstructor[$id][$dateKey][] = [$startMinutes, $endMinutes];
                } else {
                    $intervalsByInstructor[$id][$dateKey][] = [0, 24 * 60];
                }
            }
        }

        foreach ($stats as $id => &$row) {
            $row['courses'] = count($courseIdsByInstructor[$id] ?? []);
            $parallelDays = 0;
            $maxParallel = 1;
            foreach (($intervalsByInstructor[$id] ?? []) as $intervals) {
                if (count($intervals) > 1) {
                    ++$parallelDays;
                }
                $maxParallel = max($maxParallel, $this->maxOverlap($intervals));
            }
            $row['parallelDays'] = $parallelDays;
            $row['maxParallel'] = $maxParallel;
        }
        unset($row);

        return $stats;
    }

    /** @param list<array{id:int,name:string,appointments:int,hours:float,upcoming:int,courseCount:int,parallelDays:int,maxParallel:int}> $instructorLoad */
    private function calculateInstructorBalance(array $instructorLoad): array
    {
        if ($instructorLoad === []) {
            return ['avgHours' => 0.0, 'avgCourses' => 0.0, 'min' => null, 'max' => null, 'flags' => []];
        }

        $sumHours = 0.0;
        $sumCourses = 0;
        foreach ($instructorLoad as $row) {
            $sumHours += (float) $row['hours'];
            $sumCourses += (int) $row['courseCount'];
        }
        $avgHours = $sumHours / count($instructorLoad);
        $avgCourses = $sumCourses / count($instructorLoad);

        $min = $instructorLoad[array_key_last($instructorLoad)];
        $max = $instructorLoad[0];
        foreach ($instructorLoad as $row) {
            if ($row['hours'] < $min['hours']) {
                $min = $row;
            }
            if ($row['hours'] > $max['hours']) {
                $max = $row;
            }
        }

        $flags = [];
        foreach ($instructorLoad as $row) {
            $ratio = $avgHours > 0.0 ? ((float) $row['hours'] / $avgHours) : 1.0;
            if ($ratio >= 1.35) {
                $flags[$row['id']] = 'over';
            } elseif ($ratio <= 0.65) {
                $flags[$row['id']] = 'under';
            } else {
                $flags[$row['id']] = 'ok';
            }
        }

        return ['avgHours' => $avgHours, 'avgCourses' => $avgCourses, 'min' => $min, 'max' => $max, 'flags' => $flags];
    }

    /** @return array<int, array<string, mixed>> */
    private function calculateYearlyKpis(EntityManagerInterface $em, \App\Entity\Club $club): array
    {
        $now = new \DateTimeImmutable('today');
        $currentYear = (int) $now->format('Y');

        $years = range($currentYear - 4, $currentYear);
        $stats = [];
        foreach ($years as $year) {
            $stats[$year] = [
                'year' => $year,
                'courses' => 0,
                'appointments' => 0,
                'hours' => 0.0,
                'participants' => 0,
                'passed' => 0,
                'failed' => 0,
                'cancelled' => 0,
            ];
        }

        $start = (new \DateTimeImmutable(($currentYear - 4) . '-01-01'))->format('Y-m-d');
        $end = (new \DateTimeImmutable($currentYear . '-12-31'))->format('Y-m-d');

        $courseSeen = [];
        $qb = $em->getRepository(Schedule::class)->createQueryBuilder('s')
            ->leftJoin('s.courses', 'c')->addSelect('c')
            ->leftJoin('c.participants', 'p')->addSelect('p')
            ->andWhere('c.club = :club')
            ->andWhere('s.startDate >= :start AND s.startDate <= :end')
            ->setParameter('club', $club)
            ->setParameter('start', $start)
            ->setParameter('end', $end);

        foreach ($qb->getQuery()->getResult() as $schedule) {
            if (!$schedule instanceof Schedule) {
                continue;
            }
            $date = $schedule->getStartDate();
            if ($date === null) {
                continue;
            }
            $year = (int) $date->format('Y');
            if (!isset($stats[$year])) {
                continue;
            }

            ++$stats[$year]['appointments'];
            $stats[$year]['hours'] += $schedule->getDurationHours() ?? 0.0;

            $course = $schedule->getCourses();
            if ($course?->getId() !== null) {
                $courseKey = $year . ':' . $course->getId();
                if (!isset($courseSeen[$courseKey])) {
                    $courseSeen[$courseKey] = true;
                    ++$stats[$year]['courses'];
                }
            }
        }

        $participantQb = $em->getRepository(\App\Entity\CourseParticipant::class)->createQueryBuilder('cp')
            ->leftJoin('cp.course', 'c')
            ->addSelect('c')
            ->andWhere('c.club = :club')
            ->andWhere('cp.registeredAt >= :start')
            ->setParameter('club', $club);
        $participantQb->setParameter('start', $start);

        foreach ($participantQb->getQuery()->getResult() as $participant) {
            if (!$participant instanceof \App\Entity\CourseParticipant) {
                continue;
            }
            $course = $participant->getCourse();
            if ($course->getClub()?->getId() !== $club->getId()) {
                continue;
            }
            $reference = $participant->getCompletedAt() ?? $participant->getStartedAt() ?? $participant->getRegisteredAt();
            $year = (int) $reference->format('Y');
            if (!isset($stats[$year])) {
                continue;
            }
            ++$stats[$year]['participants'];
            match ($participant->getStatus()) {
                CourseParticipantStatus::PASSED => $stats[$year]['passed']++,
                CourseParticipantStatus::FAILED => $stats[$year]['failed']++,
                CourseParticipantStatus::CANCELLED => $stats[$year]['cancelled']++,
                default => null,
            };
        }

        krsort($stats);

        return $stats;
    }
}

