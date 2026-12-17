<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Club;
use App\Entity\ClubFunctionAssignment;
use App\Entity\Member;
use App\Entity\MembershipApplication;
use App\Entity\MembershipApplicationApproval;
use App\Entity\MembershipEvent;
use App\Entity\MembershipMessage;
use App\Entity\MembershipPolicy;
use App\Entity\Person;
use App\Entity\User;
use App\Enum\MembershipStatus;
use App\Enum\PermissionAction;
use App\Enum\PermissionModule;
use App\Security\ModuleAccess;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class MembershipService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly MembershipRoleContinuity $continuity,
        private readonly FunctionSuccession $functionSuccession,
        private readonly ModuleAccess $moduleAccess,
        #[Autowire('%env(bool:CLUB_FUNCTION_MEMBERSHIP_ENABLED)%')] private readonly bool $functionModelEnabled,
    ) {}

    public function policy(Club $club): ?MembershipPolicy
    {
        return $this->em->getRepository(MembershipPolicy::class)->findOneBy(['club' => $club]);
    }

    public function submit(MembershipApplication $application): void
    {
        $policy = $this->policy($application->getClub());
        if ($policy === null || !$policy->isApplicationsEnabled()) {
            throw new \DomainException('Dieser Verein nimmt derzeit keine Online-Anträge entgegen.');
        }
        $policy->validateRules();
        $this->em->wrapInTransaction(function () use ($application, $policy): void {
            $this->em->persist($application);
            $this->em->flush();
            $this->queue('application:' . $application->getId(), $application->getEmail(), 'Mitgliedsantrag eingegangen', 'Ihr Antrag ist eingegangen. Die Verwaltung prüft Ihre Identität und entscheidet über die Aufnahme. Es besteht noch keine Mitgliedschaft.');
            $this->queue('application-admin:' . $application->getId(), (string) $policy->getContactEmail(), 'Neuer Mitgliedsantrag', 'Ein neuer Antrag wartet in der Mitgliederverwaltung auf manuelle Identitätsprüfung und Entscheidung.');
        });
    }

    public function approve(MembershipApplication $application, ?Person $existing, string $actor, string $note, bool $separateIdentityConfirmed = false): Member
    {
        if ($application->getStatus() !== 'ready') {
            throw new \DomainException('Dieser Antrag wurde bereits entschieden oder ist nicht freigegeben.');
        }
        if ($application->getBirthday() === null) {
            throw new \DomainException('Ein vollständiger Antrag mit Geburtsdatum ist erforderlich.');
        }
        if (trim($note) === '' || mb_strlen($note) > 1000) {
            throw new \DomainException('Bitte die manuelle Identitätsprüfung dokumentieren (maximal 1.000 Zeichen).');
        }
        if ($existing === null && !$separateIdentityConfirmed && $this->em->getRepository(Person::class)->findOneBy(['email' => $application->getEmail()]) !== null) {
            throw new \DomainException('Zu dieser Kontaktadresse existiert eine zentrale Person. Ein Superadmin muss diese nach Identitätsprüfung zuordnen oder ausdrücklich eine andere Person mit gemeinsamer Kontaktadresse bestätigen. Es wurde keine zweite Identität angelegt.');
        }
        $person = $existing ?? (new Person())
            ->setFirstname($application->getFirstname())->setLastname($application->getLastname())
            ->setBirthday(\DateTime::createFromImmutable($application->getBirthday()))
            ->setEmail($application->getEmail())->setStreet($application->getStreet())
            ->setPostalCode($application->getPostalCode())->setCity($application->getCity());
        if ($existing !== null && $this->em->getRepository(Member::class)->findOneBy(['person' => $person, 'club' => $application->getClub()]) !== null) {
            throw new \DomainException('Die geprüfte Person hat bereits eine Mitgliedschaft in diesem Verein.');
        }
        return $this->em->wrapInTransaction(function () use ($application, $person, $actor, $note): Member {
            $this->continuity->lockClub($application->getClub());
            $this->continuity->refresh($application);
            if ($application->getStatus() !== 'ready') {
                throw new \DomainException('Dieser Antrag ist nicht zur Aufnahme freigegeben.');
            }
            $policy = $this->policy($application->getClub());
            if ($policy === null) {
                throw new \DomainException('Für diesen Verein ist noch kein Aufnahmeverfahren konfiguriert.');
            }
            $this->continuity->refresh($policy);
            $policy->validateRules();
            if (count($this->lockedApprovalReviewerIds($application)) < $policy->getRequiredApprovalCount()) {
                throw new \DomainException('Die erforderliche Anzahl an Bestätigungen ist noch nicht erreicht.');
            }
            $member = (new Member())->setPerson($person)->setClub($application->getClub())
                ->setMemberNumber('M-' . strtoupper(bin2hex(random_bytes(6))))
                ->setJoinedAt(new \DateTime())->setMembershipStatus(MembershipStatus::ACTIVE);
            $account = $person->getId() !== null ? $this->em->getRepository(User::class)->findOneBy(['person' => $person]) : null;
            if ($account !== null && $account->getMember() === null) {
                $member->setUser($account);
            }
            $this->em->persist($member);
            $application->onboard($member, $actor);
            $this->record($member, 'approved', $actor, 'Aufnahme nach dokumentierter Identitätsprüfung und Freigabe.');
            $this->queue('application-approved:' . $application->getId(), $application->getEmail(), 'Mitgliedsantrag genehmigt', 'Ihr Mitgliedsantrag wurde genehmigt. Bitte wenden Sie sich für die Kontozuordnung an die Vereinsverwaltung.');
            return $member;
        });
    }

    public function canReview(MembershipPolicy $policy, User $reviewer): bool
    {
        $roles = $reviewer->getRoles();
        $member = $reviewer->getMember();
        if ($member === null || !$member->isActiveMember() || $member->getArchivedAt() !== null
            || $member->getClub()?->getId() !== $policy->getClub()->getId()) {
            return false;
        }
        if (!$this->moduleAccess->can($reviewer, $policy->getClub(), PermissionModule::MEMBERSHIP, PermissionAction::EDIT)) {
            return false;
        }
        if ($policy->getApprovalRole() === MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS) {
            return $this->functionModelEnabled
                && $this->moduleAccess->can($reviewer, $policy->getClub(), PermissionModule::MEMBERSHIP_APPROVAL, PermissionAction::EDIT);
        }
        if (in_array(User::ROLE_SUPER_ADMIN, $roles, true)) {
            return true;
        }
        return in_array($policy->getApprovalRole(), $roles, true)
            || ($policy->getApprovalRole() === User::ROLE_ADMIN && in_array(User::ROLE_BOARD, $roles, true));
    }

    public function review(MembershipApplication $application, User $reviewer, string $note): bool
    {
        if (trim($note) === '' || mb_strlen($note) > 1000) {
            throw new \DomainException('Jede Freigabe benötigt eine nachvollziehbare Prüfnotiz (maximal 1.000 Zeichen).');
        }
        return $this->em->wrapInTransaction(function () use ($application, $reviewer, $note): bool {
            $this->continuity->lockClub($application->getClub());
            $this->continuity->refresh($application);
            if ($application->getStatus() !== 'pending') {
                throw new \DomainException('Für diesen Antrag können keine weiteren Bestätigungen erfasst werden.');
            }
            $policy = $this->policy($application->getClub());
            if ($policy === null) {
                throw new \DomainException('Für diesen Verein ist noch kein Aufnahmeverfahren konfiguriert.');
            }
            $this->continuity->refresh($policy);
            $policy->validateRules();
            $reviewer = $this->lockedReviewer($reviewer);
            if (!$this->canReview($policy, $reviewer)) {
                throw new \DomainException('Ihr Konto gehört nicht zur konfigurierten Freigabegruppe für dieses Aufnahmeverfahren.');
            }
            $reviewerIds = $this->lockedApprovalReviewerIds($application);
            if (in_array($reviewer->getId(), $reviewerIds, true)) {
                throw new \DomainException('Sie haben diesen Antrag bereits bestätigt. Eine Person zählt nur einmal.');
            }
            $this->em->persist(new MembershipApplicationApproval($application, $reviewer, $note));
            $this->em->flush();
            $count = count($reviewerIds) + 1;
            if ($count < $policy->getRequiredApprovalCount()) {
                return false;
            }
            $application->markReady(
                $reviewer->getUserIdentifier(),
                mb_substr(sprintf(
                    'Quorum erreicht: %d von %d erforderlichen Bestätigungen. Letzte Prüfnotiz: %s',
                    $count,
                    $policy->getRequiredApprovalCount(),
                    trim($note),
                ), 0, 1000),
            );
            return true;
        });
    }

    /** @return list<MembershipApplication> */
    public function pendingApplicationsWithQuorum(MembershipPolicy $policy): array
    {
        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Die Quorumprüfung benötigt eine Transaktion.');
        }
        $this->continuity->lockClub($policy->getClub());
        $sql = "SELECT id FROM membership_application WHERE club_id = ? AND status = 'pending' ORDER BY id";
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $sql .= ' FOR UPDATE';
        }
        $eligible = [];
        foreach ($connection->fetchFirstColumn($sql, [$policy->getClub()->getId()]) as $id) {
            $application = $this->em->getReference(MembershipApplication::class, (int) $id);
            if (!$application instanceof MembershipApplication) {
                throw new \LogicException('Der Aufnahmeantrag konnte nicht geladen werden.');
            }
            $this->continuity->refresh($application);
            if (count($this->lockedApprovalReviewerIds($application)) >= $policy->getRequiredApprovalCount()) {
                $eligible[] = $application;
            }
        }
        return $eligible;
    }

    /** @return list<int> */
    private function lockedApprovalReviewerIds(MembershipApplication $application): array
    {
        $connection = $this->em->getConnection();
        $sql = 'SELECT reviewer_id FROM membership_application_approval WHERE application_id = ?';
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $sql .= ' FOR UPDATE';
        }
        return array_map('intval', $connection->fetchFirstColumn($sql, [$application->getId()]));
    }

    private function lockedReviewer(User $reviewer): User
    {
        $id = $reviewer->getId();
        $reviewer = $id === null ? null : $this->em->find(User::class, $id);
        if ($reviewer === null) {
            throw new \DomainException('Das prüfende Konto ist nicht mehr vorhanden.');
        }
        $this->continuity->refresh($reviewer);
        if ($reviewer->getMember() !== null) {
            $this->continuity->refresh($reviewer->getMember());
        }
        $connection = $this->em->getConnection();
        $sql = 'SELECT id FROM club_function_assignment WHERE user_id = ?';
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $sql .= ' FOR UPDATE';
        }
        foreach ($connection->fetchFirstColumn($sql, [$id]) as $assignmentId) {
            $assignment = $this->em->getReference(ClubFunctionAssignment::class, (int) $assignmentId);
            if (!$assignment instanceof ClubFunctionAssignment) {
                throw new \LogicException('Die Funktionszuordnung konnte nicht geladen werden.');
            }
            $this->continuity->refresh($assignment);
            $this->continuity->refresh($assignment->getClubFunction());
        }
        return $reviewer;
    }

    public function reject(MembershipApplication $application, User $reviewer, string $note): void
    {
        $this->em->wrapInTransaction(function () use ($application, $reviewer, $note): void {
            $this->continuity->lockClub($application->getClub());
            $this->continuity->refresh($application);
            $policy = $this->policy($application->getClub());
            if ($policy === null) {
                throw new \DomainException('Für diesen Verein ist noch kein Aufnahmeverfahren konfiguriert.');
            }
            $this->continuity->refresh($policy);
            $reviewer = $this->lockedReviewer($reviewer);
            if (!$this->canReview($policy, $reviewer)) {
                throw new \DomainException('Ihr Konto gehört nicht zur konfigurierten Freigabegruppe für dieses Aufnahmeverfahren.');
            }
            $application->decide(null, $reviewer->getUserIdentifier(), $note);
            $this->queue('application-rejected:' . $application->getId(), $application->getEmail(), 'Entscheidung zum Mitgliedsantrag', 'Ihr Mitgliedsantrag wurde nicht genehmigt. Für Rückfragen wenden Sie sich bitte an die Vereinsverwaltung.');
        });
    }

    public function requestTermination(Member $member, string $actor, \DateTimeImmutable $received): void
    {
        $this->em->getConnection()->transactional(function () use ($member, $received, $actor): void {
            $this->continuity->lockClub($member->getClub());
            $this->continuity->refresh($member);
            if ($member->getClub() === null || $member->getArchivedAt() !== null || $member->getLeftAt() !== null
                || $member->getMembershipStatus() === MembershipStatus::FORMER || $member->getTerminationDate() !== null) {
                throw new \DomainException('Für diese Mitgliedschaft kann keine weitere Kündigung erfasst werden.');
            }
            $policy = $this->policy($member->getClub());
            if ($policy === null) {
                throw new \DomainException('Der Verein hat noch keine Kündigungsregel hinterlegt.');
            }
            $date = $policy->cancellationDate($received);
            $user = $member->getUser();
            if ($user !== null) { $this->continuity->refresh($user); }
            $roles = $this->continuity->functions($user);
            $functions = $this->functionSuccession->functions($user);
            $all = [...$roles, ...$functions];
            $missing = [...$this->continuity->missingSuccessors($member, $roles), ...$this->functionSuccession->missingLabels($user)];
            $boardNotified = $this->continuity->notifyBoard($member, $all, $missing, 'Kündigung zum '.$date->format('d.m.Y').'.', 'requested:'.$member->getId().':'.$date->format('Y-m-d'), $this);
            if ($all !== []) {
                $this->em->persist(new MembershipEvent($member, 'role_continuity', $actor, 'Kündigung zum '.$date->format('d.m.Y').'; Funktionsrollen: '.MembershipRoleContinuity::summarize($all).'. '.($missing === [] ? 'Nachfolge bei Erfassung vorhanden.' : 'Nachfolge bei Erfassung offen: '.MembershipRoleContinuity::summarize($missing).'.').($boardNotified ? ' Vorstandsmeldung zum Versand vorbereitet.' : ' ACHTUNG: Kein zustellbarer aktiver Vorstand; Vorstand anderweitig informieren.')));
                $this->continuity->recordOverflow($member, 'role_continuity', $actor, 'Funktionsrolle bei Kündigung: ', $all);
                $this->continuity->recordOverflow($member, 'role_continuity', $actor, 'Nachfolge bei Erfassung offen: ', $missing);
            }
            $member->setTerminationDate($date);
            $this->record($member, 'termination_requested', $actor, 'Kündigung zum ' . $date->format('d.m.Y') . '; Mitgliedsrechte bleiben bis zum wirksamen Austritt erhalten.');
            $this->em->flush();
        });
    }

    public function changeStatus(Member $member, MembershipStatus $status, string $actor): void
    {
        $this->em->getConnection()->transactional(function () use ($member, $status, $actor): void {
            $this->continuity->lockClub($member->getClub());
            $this->continuity->refresh($member);
            if ($member->getArchivedAt() !== null || $member->getMembershipStatus() === MembershipStatus::FORMER || $status === MembershipStatus::FORMER) {
                throw new \DomainException('Archivierte/beendete Mitgliedschaften nicht umstellen. Austritte über den Kündigungsprozess erfassen.');
            }
            if ($member->isActiveMember() && $status !== MembershipStatus::ACTIVE) {
                $user = $member->getUser();
                if ($user !== null) { $this->continuity->refresh($user); }
                $roles = $this->continuity->functions($user);
                $missing = [...$this->continuity->missingSuccessors($member, $roles), ...$this->functionSuccession->missingLabels($user)];
                if ($missing !== []) {
                    throw new \DomainException('Statuswechsel nicht möglich. Zuerst eine aktive Nachfolge im selben Verein zuweisen: '.implode(', ', $missing).'.');
                }
                $this->continuity->revoke($member, $roles, $actor);
                $this->functionSuccession->revoke($member, $actor);
            }
            $old = $member->getMembershipStatus()->label();
            $member->setMembershipStatus($status);
            $this->record($member, 'status_changed', $actor, $old . ' → ' . $status->label());
            $this->em->flush();
        });
    }

    public function archive(Member $member, string $actor): void
    {
        if ($member->getMembershipStatus() !== MembershipStatus::FORMER || $member->getArchivedAt() !== null) {
            throw new \DomainException('Nur ausgetretene, noch nicht archivierte Mitgliedschaften können archiviert werden.');
        }
        $this->em->wrapInTransaction(function () use ($member, $actor): void {
            $member->setArchivedAt(new \DateTimeImmutable());
            $this->record($member, 'archived', $actor, 'Mitgliedschaft archiviert; Identität, Dokumente und Forderungen bleiben erhalten.');
        });
    }

    public function record(Member $member, string $kind, string $actor, string $description): void
    {
        $this->em->persist(new MembershipEvent($member, $kind, $actor, $description));
        $recipient = $member->getPerson()->getEmail() ?: $member->getUser()?->getEmail();
        if ($recipient !== null && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $this->queue('event:' . bin2hex(random_bytes(16)), $recipient, 'Änderung Ihrer Vereinsmitgliedschaft', $description);
        } else {
            $this->logger->warning('Mitgliedschaftsvorgang ohne zustellbare Kontaktadresse.', ['member_id' => $member->getId(), 'kind' => $kind]);
        }
    }

    public function queue(string $key, string $recipient, string $subject, string $body): void
    {
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Keine gültige Empfängeradresse für die Benachrichtigung.');
        }
        if ($this->em->getRepository(MembershipMessage::class)->findOneBy(['messageKey' => $key]) === null) {
            $this->em->persist(new MembershipMessage($key, $recipient, $subject, $body));
        }
    }
}
