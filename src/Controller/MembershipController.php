<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Admin\DashboardController;
use App\Entity\Club;
use App\Entity\ContributionClass;
use App\Entity\Member;
use App\Entity\MemberDocument;
use App\Entity\MembershipApplication;
use App\Entity\MembershipApplicationApproval;
use App\Entity\MembershipCharge;
use App\Entity\MembershipEvent;
use App\Entity\MembershipPayment;
use App\Entity\MembershipPolicy;
use App\Entity\BarDutyPolicy;
use App\Entity\WebsiteDisplaySettings;
use App\Entity\Person;
use App\Entity\SepaMandate;
use App\Entity\User;
use App\Enum\MembershipStatus;
use App\Enum\PermissionAction;
use App\Form\BarDutyPolicyType;
use App\Form\ConfigurationYearSelectionType;
use App\Form\ContributionClassType;
use App\Form\MemberContactType;
use App\Form\MembershipPolicyType;
use App\Form\WebsiteDisplaySettingsType;
use App\Security\Voter\MemberManagementVoter;
use App\Security\EditorialAccess;
use App\Security\WebsiteConfigurationAccess;
use App\Security\ModuleAccess;
use App\Enum\PermissionModule;
use App\Service\MembershipFinanceService;
use App\Service\PrivateMemberDocumentStorage;
use App\Service\MembershipService;
use App\Service\MembershipRoleContinuity;
use App\Service\MembershipHistoryRecorder;
use App\Entity\MembershipHistory;
use App\Service\BarDutyAccess;
use App\Service\BarDutyWorkflow;
use App\Service\PublicWebsite;
use App\Service\AdminClubContext;
use App\Service\SingleClubMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type as F;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;
use \Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use \Doctrine\ORM\OptimisticLockException;

final class MembershipController extends AbstractController
{
    private const ADMIN_ROUTE_DEFAULTS = [
        EA::ROUTE_CREATED_BY_EASYADMIN => true,
        EA::DASHBOARD_CONTROLLER_FQCN => DashboardController::class,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MembershipService $memberships,
        private readonly MembershipFinanceService $finance,
        private readonly FormFactoryInterface $forms,
        private readonly AdminClubContext $clubContext,
        private readonly EditorialAccess $editorialAccess,
        private readonly WebsiteConfigurationAccess $websiteConfigurationAccess,
        private readonly MembershipRoleContinuity $continuity,
        private readonly ModuleAccess $moduleAccess,
        private readonly MembershipHistoryRecorder $history,
        private readonly PrivateMemberDocumentStorage $documents,
    ) {}

    #[Route('/membership/apply', name: 'membership_application_clubs', methods: ['GET'])]
    public function applicationClubs(SingleClubMode $singleClub): Response
    {
        $criteria = ['applicationsEnabled' => true];
        $club = $singleClub->club();
        if ($this->memberships->policy($club)?->isApplicationsEnabled()) {
            return $this->redirectToRoute('membership_apply', ['id' => $club->getId()]);
        }
        $criteria['club'] = $club;
        return $this->render('membership/clubs.html.twig', ['policies' => $this->em->getRepository(MembershipPolicy::class)->findBy($criteria)]);
    }

    #[Route('/membership/apply/{id}', name: 'membership_apply', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function apply(Club $club, Request $request, SingleClubMode $singleClub): Response
    {
        if ($club->getId() !== $singleClub->club()->getId()
            || !$club->isActive() || !$this->memberships->policy($club)?->isApplicationsEnabled()) {
            throw $this->createNotFoundException(); 
        }
        
        $application = new MembershipApplication($club);

        $builder = $this->forms->createNamedBuilder('membership_application', F\FormType::class, $application, ['data_class' => MembershipApplication::class]);
        
        foreach (
            [
                'firstname' => 'Vorname', 
                'lastname' => 'Nachname', 
                'street' => 'Straße / Hausnummer', 
                'postalCode' => 'Postleitzahl', 
                'city' => 'Ort'
            ] 
            as $name => $label) {
            $builder->add($name, F\TextType::class, ['label' => $label]);
        }

        $builder
            ->add(
                'email', 
                F\EmailType::class, [
                    'label' => 'Kontakt-E-Mail'
                ]
            )
            ->add(
                'birthday', 
                F\DateType::class, [
                    'label' => 'Geburtsdatum', 
                    'widget' => 'single_text', 
                    'input' => 'datetime_immutable'
                ]
            )
            ->add(
                'privacy', 
                F\CheckboxType::class, [
                    'label' => 'Ich habe den Hinweis zur Verarbeitung meines Antrags gelesen und beantrage die Aufnahme.', 
                    'mapped' => false, 
                    'constraints' => [new Assert\IsTrue()]
                ]
            );
        $form = $builder->getForm()->handleRequest($request);

        if ($response = $this->process($form, fn () => $this->memberships->submit($application), 'membership_application_clubs', [], 'Antrag eingereicht. Die Verwaltung prüft Ihre Identität; eine Mitgliedschaft entsteht erst durch Genehmigung.')) {
            return $response;
        }

        return $this->privatePage('membership/form.html.twig', ['title' => 'Mitgliedsantrag – ' . $club->getName(), 'form' => $form->createView(), 'explanation' => 'Ihre Angaben werden ausschließlich für die manuelle Identitätsprüfung und Entscheidung durch den Verein verarbeitet. Der Antrag erstellt weder automatisch ein Konto noch Mitgliedsrechte. Für Auskunft, Berichtigung oder Rücknahme wenden Sie sich an die Vereinsverwaltung.']);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership', name: 'membership_admin', defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET'])]
    public function administration(): Response
    {
        $this->assertClubPermission(PermissionModule::MEMBERSHIP, PermissionAction::READ);
        $club = $this->clubContext->getClub()
            ?? throw $this->createAccessDeniedException('Bitte zuerst einen Verein auswählen.');
        return $this->club($club);
    }

    #[Route('/admin/configuration', name: 'admin_configuration', defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET'])]
    public function legacyConfiguration(): Response
    {
        return $this->redirectToRoute('admin_settings', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/admin/settings', name: 'admin_settings', defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET'])]
    public function settings(PublicWebsite $website, BarDutyAccess $barAccess): Response
    {
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_BOARD') && !$this->isGranted('ROLE_TREASURER') && !$this->isGranted('ROLE_PRESS_OFFICER') && !$barAccess->isManager()) {
            throw $this->createAccessDeniedException();
        }
        if ($this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_BOARD')) {
            return $this->redirectToRoute('admin_settings_membership', [], Response::HTTP_SEE_OTHER);
        }
        if ($this->isGranted('ROLE_TREASURER')) {
            return $this->redirectToRoute('admin_settings_contributions', [], Response::HTTP_SEE_OTHER);
        }
        if ($website->canManageEditorial()) {
            return $this->redirectToRoute('admin_settings_website', [], Response::HTTP_SEE_OTHER);
        }
        if ($barAccess->isManager() && $barAccess->selectedClubIsMembershipClub()) {
            return $this->redirectToRoute('admin_settings_bar_services', [], Response::HTTP_SEE_OTHER);
        }
        throw $this->createAccessDeniedException();
    }

    #[Route('/admin/settings/website', name: 'admin_settings_website', defaults: self::ADMIN_ROUTE_DEFAULTS + ['configuration_section' => 'website'], methods: ['GET', 'POST'])]
    #[Route('/admin/settings/membership', name: 'admin_settings_membership', defaults: self::ADMIN_ROUTE_DEFAULTS + ['configuration_section' => 'membership'], methods: ['GET', 'POST'])]
    #[Route('/admin/settings/contributions', name: 'admin_settings_contributions', defaults: self::ADMIN_ROUTE_DEFAULTS + ['configuration_section' => 'contributions'], methods: ['GET', 'POST'])]
    #[Route('/admin/settings/bar-services', name: 'admin_settings_bar_services', defaults: self::ADMIN_ROUTE_DEFAULTS + ['configuration_section' => 'bar'], methods: ['GET', 'POST'])]
    public function configuration(Request $request, PublicWebsite $website, BarDutyAccess $barAccess, BarDutyWorkflow $barWorkflow): Response
    {
        $section = $request->attributes->getString('configuration_section');

        if ($section === '') {
            $section = match ($request->query->getString('routeName')) {
                'admin_settings_website' => 'website',
                'admin_settings_membership' => 'membership',
                'admin_settings_contributions' => 'contributions',
                'admin_settings_bar_services' => 'bar',
                default => throw $this->createNotFoundException('Unbekannter Konfigurationsbereich.'),
            };
        }

        if ($section === 'website') {
            if ($request->isMethod('POST')) {
                $club = $this->clubContext->getClub() ?? throw $this->createAccessDeniedException('Keine Vereinszuordnung vorhanden.');
                return $this->em->getConnection()->transactional(function () use ($club, $request, $website): Response {
                    $this->continuity->lockClub($club);
                    $this->em->clear();
                    return $this->functionWebsiteSettings($request, $website);
                });
            }
            return $this->functionWebsiteSettings($request, $website);
        }

        if ($section !== 'membership' && !$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_PRESS_OFFICER') && !$this->isGranted('ROLE_BAR_MANAGER')) {
            if (!$this->isGranted('ROLE_BOARD') && !$this->isGranted('ROLE_TREASURER')) {
                throw $this->createAccessDeniedException();
            }
        }

        $barOnly = $section === 'bar';
        
        if ($section === 'membership') { $this->assertClubPermission(PermissionModule::MEMBERSHIP, PermissionAction::EDIT); }
        if ($section === 'contributions') { $this->assertClubPermission(PermissionModule::FINANCE, PermissionAction::EDIT); }
        
        if ($barOnly && !$barAccess->isManager()) {
            throw $this->createAccessDeniedException('Nur die Thekenleitung darf diese Einstellungen verwalten.');
        }
        
        $user = $this->account();
        $ownClub = $user->getMember()?->getClub();
        
        if ($barOnly) {
            $ownClub = $this->clubContext->getClub();
        }
        
        if ($barOnly && $request->query->has('club')) {
            throw $this->createNotFoundException('Für die Thekendiensteinstellungen gilt der eigene Verein.');
        }
        
        $club = null;

        if ($section === 'membership' || $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_BOARD') || $this->isGranted('ROLE_TREASURER')) {
            $clubId = $request->query->getInt('club', $this->clubContext->getClub()?->getId() ?? 0);
            if ($clubId > 0) {
                $club = $this->em->find(Club::class, $clubId) ?? throw $this->createNotFoundException();
                $this->assertClub($club);
            }
        }

        if (in_array($section, ['membership', 'contributions'], true) && $club === null) {
            throw $this->createAccessDeniedException('Bitte zuerst einen Verein auswählen.');
        }
        
        $websiteForm = $policyForm = $classForm = null;
        $classForms = [];
        $classEditSubmitted = false;

        if ($section === 'membership' && $club !== null) {
            $quorumOnly = !$this->isGranted('ROLE_BOARD')
                && !$this->moduleAccess->can($this->account(), $club, PermissionModule::FINANCE, PermissionAction::EDIT);
            $policy = $this->memberships->policy($club);
            if ($policy === null && $quorumOnly) {
                throw $this->createAccessDeniedException('Für diesen Verein ist noch kein Aufnahmeverfahren konfiguriert.');
            }
            $policy ??= new MembershipPolicy($club);
            $policyForm = $this->policyForm($policy, $quorumOnly)->handleRequest($request);

            if ($response = $this->process($policyForm, function () use ($policy): void {
                $this->em->getConnection()->transactional(function () use ($policy): void {
                    $this->continuity->lockClub($policy->getClub());
                    $policy->validateRules();
                    $previousCount = null;
                    if ($policy->getId() !== null) {
                        $sql = 'SELECT required_approval_count FROM membership_policy WHERE id = ?';
                        if ($this->em->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                            $sql .= ' FOR UPDATE';
                        }
                        $previousCount = $this->em->getConnection()->fetchOne($sql, [$policy->getId()]);
                        if ($previousCount === false) {
                            throw new \DomainException('Die Aufnahmerichtlinie wurde zwischenzeitlich entfernt.');
                        }
                    }
                    $this->em->persist($policy);
                    $this->em->flush();
                    if ($previousCount !== null && (int) $previousCount > $policy->getRequiredApprovalCount()) {
                        $actor = $this->account()->getUserIdentifier();
                        foreach ($this->memberships->pendingApplicationsWithQuorum($policy) as $application) {
                            try {
                                $note = 'Quorum durch Änderung der erforderlichen Bestätigungen erreicht.';
                                $application->markReady($actor, $note);
                                $this->em->flush();
                                $this->completeApplication($application, null, $actor, $note);
                            } catch (\DomainException $exception) {
                                throw new \DomainException(sprintf(
                                    'Die Änderung wurde nicht gespeichert: Antrag %d kann nicht automatisch aufgenommen werden. %s',
                                    $application->getId(),
                                    $exception->getMessage(),
                                ), previous: $exception);
                            }
                        }
                        $this->em->flush();
                    }
                });
            }, 
            'admin_settings_membership')) {
                return $response; 
            }
        }

        if ($section === 'contributions' && $club !== null) {
            $class = new ContributionClass($club);
            $classForm = $this->contributionForm($class)->handleRequest($request);
        
            if ($response = $this->process($classForm, fn () => $this->saveContribution($class), 'admin_settings_contributions')) {
                return $response; 
            }
        
            foreach ($this->em->getRepository(ContributionClass::class)->findBy(['club' => $club], ['name' => 'ASC']) as $existing) {

                $form = $this->contributionForm($existing, 'contribution_class_'.$existing->getId())->handleRequest($request);

                if ($response = $this->process($form, fn () => $this->saveContribution($existing), 'admin_settings_contributions')) {
                    return $response; 
                }
                
                $classEditSubmitted = $classEditSubmitted || $form->isSubmitted();
                $classForms[] = ['class' => $existing, 'form' => $form->createView()];
            }
        }
        
        $yearRaw = $request->query->getString('year', date('Y'));
        
        if (!preg_match('/^\d{4}$/D', $yearRaw) || (int) $yearRaw < 2000 || (int) $yearRaw > 2100) { 
            throw $this->createNotFoundException('Ungültiges Jahr.'); 
        }
        
        $year = (int) $yearRaw;
        $barPolicy = $barForm = $yearForm = null;
        $canBar = $barOnly && $barAccess->isManager() && $ownClub !== null;
        
        if ($barOnly && !$canBar) {
            throw $this->createAccessDeniedException('Vereinszuordnung erforderlich.');
        }

        if ($canBar) {
            $barAccess->configurationActor($ownClub);
            $barPolicy = $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $ownClub, 'year' => $year]);

            $yearForm = $this->forms->createNamed('', ConfigurationYearSelectionType::class, 
                [
                    'club' => !$barOnly && $club ? (string) $club->getId() : null,
                    'year' => $year,
                ], 
                [
                    'include_club' => !$barOnly && $club !== null
                ]
            );

            $barForm = $this->createForm(BarDutyPolicyType::class, 
                [
                    'minutes' => $barPolicy?->getRequiredMinutes(),
                    'cash' => $barPolicy?->isCashEnabled() ?? false,
                    'reason' => '',
                ], 
                [
                    'csrf_token_id' => 'bar_duty_policy_'.$ownClub->getId().'_'.$year
                ])
                ->handleRequest($request);

            if ($barForm->isSubmitted()) {
                $submittedBarData = $request->request->all()['bar_duty_policy'] ?? null;
                $token = is_array($submittedBarData) && is_string($submittedBarData['_token'] ?? null) ? $submittedBarData['_token'] : '';
                
                if (!$this->isCsrfTokenValid('bar_duty_policy_'.$ownClub->getId().'_'.$year, $token)) {
                    throw $this->createAccessDeniedException('Ungültiger CSRF-Token.');
                }
            }

            if ($response = $this->process($barForm, function () use ($barForm, $barWorkflow, $year, $ownClub): void {
                $data = $barForm->getData();
                $barWorkflow->configureForClub($ownClub, $year, $data['minutes'], $data['cash'], $data['reason']);
            }, 
            'admin_settings_bar_services', ['year' => $year], 'Jahresregel gespeichert.')) {
                return $response;
            }
        }
        
        if ($request->isMethod('POST') && !($websiteForm?->isSubmitted() || $policyForm?->isSubmitted() || $classForm?->isSubmitted()
            || $classEditSubmitted || $barForm?->isSubmitted())) {
            throw $this->createAccessDeniedException('Unbekannter oder nicht erlaubter Konfigurationsbereich.');
        }
        
        $response = $this->adminPage('admin/configuration.html.twig', [
            'club' => $club, 
            'ownClub' => $ownClub, 
            'websiteForm' => $websiteForm?->createView(), 
            'policyForm' => $policyForm?->createView(),
            'classForm' => $classForm?->createView(), 
            'classForms' => $classForms,
            'canBar' => $canBar, 
            'barPolicy' => $barPolicy, 
            'barForm' => $barForm?->createView(),
            'yearForm' => $yearForm?->createView(),
            'year' => $year,
            'barOnly' => $barOnly,
            'section' => $section,
        ]);

        if ($request->isMethod('POST')) { $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY); }
        
        return $response;
    }

    private function functionWebsiteSettings(Request $request, PublicWebsite $website): Response
    {
        $canEdit = $this->websiteConfigurationAccess->can(PermissionAction::EDIT);
        if (($request->isMethod('POST') && !$canEdit)
            || (!$request->isMethod('POST') && !$this->websiteConfigurationAccess->canView())) {
            throw $this->createAccessDeniedException('Keine Berechtigung für Website-Einstellungen.');
        }
        $club = $website->club() ?? throw $this->createAccessDeniedException('Kein Website-Verein konfiguriert.');
        $display = $this->em->find(WebsiteDisplaySettings::class, $club->getId()) ?? new WebsiteDisplaySettings($club);
        $form = $this->createForm(WebsiteDisplaySettingsType::class, $display, [
            'csrf_token_id' => 'website_display_'.$club->getId(),
            'disabled' => !$canEdit,
        ])->handleRequest($request);
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            throw $this->createAccessDeniedException('Unbekannter oder nicht erlaubter Konfigurationsbereich.');
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->persist($display);
            $this->em->flush();
            $this->addFlash('success', 'Änderung gespeichert.');
            return $this->redirectToRoute('admin_settings_website', [], Response::HTTP_SEE_OTHER);
        }
        $response = $this->adminPage('admin/configuration.html.twig', [
            'section' => 'website',
            'ownClub' => $club,
            'club' => null,
            'websiteForm' => $form->createView(),
            'canEditWebsite' => $canEdit,
            'policyForm' => null,
            'classForm' => null,
            'canBar' => false,
        ]);
        if ($request->isMethod('POST')) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        return $response;
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership/club/{id}', name: 'membership_club', requirements: ['id' => '\d+'], defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET'])]
    public function club(Club $club): Response
    {
        $this->assertClubPermission(PermissionModule::MEMBERSHIP, PermissionAction::READ);
        $this->assertClub($club);
        
        return $this->adminPage('membership/club.html.twig', [
            'club' => $club, 
            'applications' => $this->em->getRepository(MembershipApplication::class)
                ->findBy(['club' => $club], ['id' => 'DESC']),
            'roleEvents' => $this->em->getRepository(MembershipEvent::class)
                ->createQueryBuilder('event')
                ->join('event.member', 'membership')
                ->where('membership.club = :club')
                ->andWhere('event.kind IN (:kinds)')
                ->setParameter('club', $club)
                ->setParameter('kinds', ['role_continuity', 'role_vacancy'])
                ->orderBy('event.id', 'DESC')
                ->getQuery()
                ->getResult(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership/contribution/{id}', name: 'membership_contribution_edit', requirements: ['id' => '\d+'], defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET', 'POST'])]
    public function editContribution(ContributionClass $class, Request $request): Response
    {
        $this->assertClubPermission(PermissionModule::FINANCE, PermissionAction::EDIT);
        $this->assertClub($class->getClub());

        if ($request->isMethod('GET')) {
            return $this->redirectToRoute('admin_settings_contributions');
        }

        $form = $this->contributionForm($class)->handleRequest($request);
        
        if ($response = $this->process($form, function () use ($class): void {
            $this->saveContribution($class);
        }, 
        'membership_club', ['id' => $class->getClub()->getId()])) { 
            return $response; 
        }
        
        return $this->adminPage(
            'membership/form.html.twig', [
                'title' => 'Beitragsklasse bearbeiten', 
                'form' => $form->createView(), 
                'explanation' => 'Änderungen gelten nur für zukünftige Forderungen. Bereits erhobene Beiträge und Zahlungen bleiben unverändert. Deaktivierte Klassen dürfen nicht für neue Jahresforderungen verwendet werden.'
            ]
        );
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership/application/{id}', name: 'membership_application_decide', requirements: ['id' => '\d+'], defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET', 'POST'])]
    public function decide(MembershipApplication $application, Request $request): Response
    {
        $this->assertClubPermission(PermissionModule::MEMBERSHIP, $request->isMethod('POST') ? PermissionAction::EDIT : PermissionAction::READ);
        $this->assertClub($application->getClub());
        $policy = $this->memberships->policy($application->getClub());
        $canReview = $policy !== null
            && $this->moduleAccess->can($this->account(), $application->getClub(), PermissionModule::MEMBERSHIP, PermissionAction::EDIT)
            && $this->memberships->canReview($policy, $this->account());
        if ($request->isMethod('POST') && !$canReview) {
            throw $this->createAccessDeniedException('Keine Berechtigung zur Entscheidung über diesen Aufnahmeantrag.');
        }
        
        $builder = $this->forms->createNamedBuilder('membership_decision')
            ->add('decision', F\ChoiceType::class, [
                'label' => 'Prüfergebnis',
                'choices' => ['Prüfung bestätigen' => 'approve', 'Antrag ablehnen' => 'reject']
                ]
            )
            ->add('note', F\TextareaType::class, [
                'label' => 'Ergebnis der manuellen Identitätsprüfung / Entscheidungsbegründung', 
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 1000)]
                ]
            )
            ->add('confirmed', F\CheckboxType::class, [
                'label' => 'Ich habe Identität und Entscheidung geprüft.', 
                'constraints' => [new Assert\IsTrue()]
                ]
            );
        
            if ($this->isGranted('ROLE_SUPER_ADMIN')) {
                $builder
                    ->add('person', EntityType::class, [
                        'label' => 'Geprüfte vorhandene Person wiederverwenden (sonst neue Identität)', 
                        'class' => Person::class, 'required' => false
                        ]
                    )
                    ->add('separateIdentity', F\CheckboxType::class, [
                        'label' => 'Eine andere Person mit gemeinsam genutzter Kontaktadresse wurde ausdrücklich geprüft.', 
                        'required' => false
                        ]
                    );
            }
        
        $form = $builder->getForm()->handleRequest($request);
        
        if ($response = $this->process($form, function () use ($application, $form): void {
            $data = $form->getData();
        
            if ($data['decision'] === 'approve') {
                $this->em->wrapInTransaction(function () use ($application, $data): void {
                    $actor = $this->account();
                    if (!$this->memberships->review($application, $actor, $data['note'])) {
                        return;
                    }
                    $this->completeApplication(
                        $application,
                        $data['person'] ?? null,
                        $actor->getUserIdentifier(),
                        $data['note'],
                        $data['separateIdentity'] ?? false
                    );
                });
            } else {
                $this->memberships->reject(
                    $application, 
                    $this->account(), 
                    $data['note']
                );
            }

        }, 'membership_club', ['id' => $application->getClub()->getId()])) { 
                return $response; 
            }
        
        return $this->adminPage('membership/application.html.twig', [
            'application' => $application, 
            'form' => $form->createView(),
            'approvals' => $this->em->getRepository(MembershipApplicationApproval::class)
                ->findBy(['application' => $application], ['approvedAt' => 'ASC']),
            'requiredApprovals' => $this->memberships->policy($application->getClub())?->getRequiredApprovalCount() ?? 1,
            'requiredDocuments' => array_intersect_key(
                array_flip(MemberDocument::kinds()),
                array_flip($this->memberships->policy($application->getClub())?->getRequiredDocuments() ?? []),
            ),
            'canReviewApplication' => $canReview,
            ]
        );
    }

    #[IsGranted('ROLE_MEMBER')]
    #[Route('/profile/contact', name: 'membership_contact', methods: ['GET', 'POST'])]
    public function contact(Request $request): Response
    {
        $member = $this->ownMember();
        $before = [
            'email' => $member->getPerson()->getEmail(),
            'mobile' => $member->getPerson()->getMobile(),
            'phone' => $member->getPerson()->getPhone(),
            'street' => $member->getPerson()->getStreet(),
            'postalCode' => $member->getPerson()->getPostalCode(),
            'city' => $member->getPerson()->getCity(),
            'gender' => $member->getPerson()->getGender(),
            'emergencyContactName' => $member->getEmergencyContactName(),
            'emergencyContactPhone' => $member->getEmergencyContactPhone(),
            'emergencyContactRelation' => $member->getEmergencyContactRelation(),
        ];
        $form = $this->createForm(MemberContactType::class, $member)->handleRequest($request);
        
        if ($response = $this->process($form, function () use ($member, $before): void {
            $this->em->wrapInTransaction(function () use ($member, $before): void {
                $this->memberships->record(
                    $member, 
                    'contact_updated', 
                    $this->account()->getUserIdentifier(), 
                    'Eigene Kontakt- und Notfalldaten geändert. Konto-E-Mail und Verwaltungsdaten bleiben unverändert.'
                );
                $after = [
                    'email' => $member->getPerson()->getEmail(),
                    'mobile' => $member->getPerson()->getMobile(),
                    'phone' => $member->getPerson()->getPhone(),
                    'street' => $member->getPerson()->getStreet(),
                    'postalCode' => $member->getPerson()->getPostalCode(),
                    'city' => $member->getPerson()->getCity(),
                    'gender' => $member->getPerson()->getGender(),
                    'emergencyContactName' => $member->getEmergencyContactName(),
                    'emergencyContactPhone' => $member->getEmergencyContactPhone(),
                    'emergencyContactRelation' => $member->getEmergencyContactRelation(),
                ];
                $this->history->record($member, $this->account()->getUserIdentifier(), 'contact_updated', array_combine(
                    array_keys($before),
                    array_map(static fn (string $key): array => ['from' => $before[$key], 'to' => $after[$key]], array_keys($before)),
                ));
            });
        }, 'membership_self')) { return $response; }
        
        return $this->privatePage('membership/form.html.twig', [
            'title' => 'Kontakt- und Notfalldaten bearbeiten', 
            'form' => $form->createView(), 
            'explanation' => 'Name, Geburtstag, Mitgliedsnummer, Status, Vereinsfunktionen, Beitragszuordnung und Konto-E-Mail werden ausschließlich durch die zuständige Verwaltung geändert. Änderungen der Kontaktadresse betreffen Ihre zentrale Person auch bei weiteren Vereinsmitgliedschaften.'
        ]);
    }

    #[IsGranted('ROLE_MEMBER')]
    #[Route('/profile/membership', name: 'membership_self', methods: ['GET', 'POST'])]
    public function selfService(Request $request): Response
    {
        return $this->memberPage($this->ownMember(), $request, false);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership/member/{id}', name: 'membership_member', requirements: ['id' => '\d+'], defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET', 'POST'])]
    public function member(Member $member, Request $request): Response
    {
        $this->assertClubPermission(PermissionModule::MEMBERSHIP, PermissionAction::READ);
        $this->denyAccessUnlessGranted(MemberManagementVoter::MANAGE, $member);
        $this->assertClub($member->getClub() ?? throw $this->createAccessDeniedException('Vereinszuordnung erforderlich.'));
        return $this->memberPage($member, $request, true);
    }

    private function memberPage(Member $member, Request $request, bool $admin): Response
    {
        $route = $admin ? 'membership_member' : 'membership_self';
        $parameters = $admin ? ['id' => $member->getId()] : [];
        $actor = $this->account()->getUserIdentifier();
        $forms = [];
        $canFinance = $admin && $member->getClub() !== null
            && $this->moduleAccess->can($this->account(), $member->getClub(), PermissionModule::FINANCE, PermissionAction::EDIT);
        $forms['termination'] = $this->forms->createNamedBuilder('membership_termination')
            ->getForm()
            ->handleRequest($request);

        if ($response = $this->process($forms['termination'], fn () => $this->memberships->requestTermination($member, $actor, new \DateTimeImmutable('today')), $route, $parameters)) { 
            return $response; 
        }

        if ($admin) {
            $club = $member->getClub();
            
            if ($club === null) { 
                throw $this->createAccessDeniedException('Keine Vereinszuordnung.'); 
            }

            $forms['status'] = $this->forms->createNamedBuilder('membership_status', F\FormType::class, ['status' => $member->getMembershipStatus()])
                ->add(
                    'status', 
                    F\ChoiceType::class, [
                    'label' => 'Mitgliedschaftswechsel', 
                    'choices' => array_filter(MembershipStatus::choices(), static fn ($status) => $status !== MembershipStatus::FORMER)]
                )
                ->getForm()
                ->handleRequest($request);

            if ($response = $this->process($forms['status'], fn () => $this->memberships->changeStatus($member, $forms['status']->getData()['status'], $actor), $route, $parameters)) { 
                return $response; 
            }

            $forms['archive'] = $this->forms->createNamedBuilder('membership_archive')->getForm()->handleRequest($request);

            if ($response = $this->process($forms['archive'], fn () => $this->memberships->archive($member, $actor), $route, $parameters)) { 
                return $response; 
            }

            $forms['assignment'] = $this->forms->createNamedBuilder('billing_assignment', F\FormType::class, [
                'class' => $member->getContributionClass(), 'payer' => $member->getFamilyPayer(),
                'discount' => $member->getContributionDiscountCents(), 'reason' => $member->getContributionDiscountReason(),
            ])
                ->add(
                    'class', 
                    EntityType::class, [
                        'label' => 'Beitragsklasse (beim Familienmitglied leer)', 
                        'class' => ContributionClass::class, 
                        'choices' => $this->em->getRepository(ContributionClass::class)->findBy(
                            [
                                'club' => $club, 
                                'active' => true
                            ]
                        ), 
                        'required' => false
                    ]
                )
                ->add(
                    'payer', 
                    EntityType::class, [
                        'label' => 'Familienzahler (sonst leer)', 
                        'class' => Member::class, 
                        'choices' => $this->em->getRepository(Member::class)
                            ->findBy([
                                'club' => $club, 
                                'archivedAt' => null
                            ]), 
                        'required' => false
                    ]
                )
                ->add(
                    'discount', 
                    F\MoneyType::class, 
                    $this->money('Jährliche Ermäßigung EUR')
                )
                ->add(
                    'reason', 
                    F\TextareaType::class, [
                        'label' => 'Ermäßigungsgrund', 
                        'required' => false, 
                        'constraints' => [new Assert\Length(max: 500)]
                    ]
                )
                ->getForm()
                ->handleRequest($request);

            if ($canFinance && ($response = $this->process($forms['assignment'], function () use ($forms, $member, $actor): void {
                $d = $forms['assignment']->getData();
                $this->finance->assign(
                    $member, 
                    $d['class'], 
                    $d['payer'], 
                    $d['discount'], 
                    $d['reason'], 
                    $actor
                );
            }, $route, $parameters))) {
                return $response; 
            }

            $forms['annual'] = $this->forms->createNamedBuilder('annual_charge', F\FormType::class, ['year' => (int) date('Y'), 'due' => new \DateTimeImmutable('today')])
                ->add('year', F\IntegerType::class, [
                    'label' => 'Beitragsjahr', 
                    'constraints' => [new Assert\Range(min: 2000, max: 2200)]
                ])
                ->add('due', F\DateType::class, [
                    'label' => 'Fälligkeit', 
                    'widget' => 'single_text', 
                    'input' => 'datetime_immutable'
                ])
                    ->getForm()
                    ->handleRequest($request);
            
                if ($canFinance && ($response = $this->process($forms['annual'], function () use ($forms, $member, $actor): void {
                    $d = $forms['annual']->getData();
                    
                    $this->finance->annual(
                        $member, 
                        $d['year'], 
                        $d['due'], 
                        $actor
                    );
                }, $route, $parameters))) {
                    return $response; 
                }
            
            $forms['special'] = $this->forms->createNamedBuilder('special_charge')
                ->add('description', F\TextType::class, [
                    'label' => 'Sonderbeitrag / Begründung', 
                    'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 180)]
                    ]
                )
                ->add('amount', F\MoneyType::class, 
                    $this->money('Sonderbeitrag EUR')
                )
                ->add('due', F\DateType::class, [
                    'label' => 'Fälligkeit', 
                    'widget' => 'single_text', 
                    'input' => 'datetime_immutable']
                )
                ->getForm()->handleRequest($request);
            
                if ($canFinance && ($response = $this->process($forms['special'], function () use ($forms, $member, $actor): void {
                
                    $d = $forms['special']->getData();
                    $this->finance->special($member, $d['description'], $d['amount'], $d['due'], $actor);
                }, $route, $parameters))) { return $response; }
            $forms['mandate'] = $this->forms->createNamedBuilder('sepa_mandate')
                ->add('reference', F\TextType::class, [
                    'label' => 'Mandatsreferenz', 
                    'constraints' => [new Assert\Length(max: 35)]
                    ]
                )
                ->add('holder', F\TextType::class, [
                    'label' => 'Kontoinhaber', 
                    'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 180)]
                    ]
                )
                ->add('iban', F\TextType::class, [
                    'label' => 'IBAN (verschlüsselt gespeichert)', 
                    'attr' => ['autocomplete' => 'off'], 
                    'constraints' => [new Assert\Length(max: 50)]
                    ]
                )
                ->add('bic', F\TextType::class, [
                    'label' => 'BIC (verschlüsselt gespeichert, sofern erforderlich)',
                    'required' => false,
                    'constraints' => [new Assert\Length(max: 11)],
                ])
                ->add('signed', F\DateType::class, [
                    'label' => 'Unterschriftsdatum', 
                    'widget' => 'single_text', 
                    'input' => 'datetime_immutable'
                    ]
                )
                ->add('proof', EntityType::class, [
                    'label' => 'Vorhandenen Nachweis auswählen',
                    'class' => MemberDocument::class, 
                    'choices' => $this->em->getRepository(MemberDocument::class)->findBy(['member' => $member]),
                    'choice_label' => 'originalName',
                    'required' => false,
                    'placeholder' => 'Kein vorhandener Nachweis',
                ])
                ->add('proofUpload', F\FileType::class, [
                    'label' => 'Unterzeichnetes SEPA-Mandat hochladen (PDF, JPG oder PNG, maximal 5 MB)',
                    'mapped' => false,
                    'required' => false,
                    'attr' => ['accept' => '.pdf,.jpg,.jpeg,.png'],
                    'constraints' => [
                        new Assert\File(
                            maxSize: '5M',
                            mimeTypes: ['application/pdf', 'image/jpeg', 'image/png'],
                            mimeTypesMessage: 'Bitte eine PDF-, JPG- oder PNG-Datei verwenden.',
                        ),
                    ],
                ])
                ->getForm()->handleRequest($request);

            if ($canFinance && ($response = $this->process($forms['mandate'], function () use ($forms, $member, $actor): void {
                $d = $forms['mandate']->getData();
                $upload = $forms['mandate']->get('proofUpload')->getData();
                $proof = $d['proof'] ?? null;
                $storedName = null;
                $uploadedDocument = null;
                try {
                    if ($upload instanceof UploadedFile) {
                        [$storedName, $mime, $size] = $this->documents->store($upload);
                        $original = mb_substr(basename(str_replace('\\', '/', $upload->getClientOriginalName())), 0, 255);
                        $uploadedDocument = new MemberDocument($member, $storedName, $original, $mime, $size);
                        $uploadedDocument->setKind('consent');
                        $this->em->persist($uploadedDocument);
                        $proof = $uploadedDocument;
                    }
                    if (!$proof instanceof MemberDocument) {
                        throw new \DomainException('Bitte einen vorhandenen Nachweis auswählen oder das unterschriebene Mandat hochladen.');
                    }
                    $this->finance->createMandate(
                        $member,
                        $d['reference'],
                        $d['holder'],
                        $d['iban'],
                        $d['signed'],
                        $proof,
                        $actor,
                        (string) ($d['bic'] ?? ''),
                    );
                } catch (\Throwable $exception) {
                    if ($uploadedDocument !== null && $this->em->contains($uploadedDocument)) {
                        $this->em->remove($uploadedDocument);
                    }
                    if ($storedName !== null) {
                        @unlink($this->documents->path($storedName));
                    }
                    if ($exception instanceof \DomainException) {
                        throw $exception;
                    }
                    if ($exception instanceof \InvalidArgumentException) {
                        throw new \DomainException($exception->getMessage());
                    }
                    throw $exception;
                }
            }, $route, $parameters))) {
                return $response; 
            }
        }
        
        return $this->privatePage('membership/member.html.twig', [
            'member' => $member, 'admin' => $admin,
            'membership_layout' => $admin ? 'admin/membership/layout.html.twig' : 'membership/layout.html.twig',
            'forms' => array_map(static fn (FormInterface $form) => $form->createView(), $forms),
            'events' => $this->em->getRepository(MembershipEvent::class)
                ->findBy(['member' => $member], ['id' => 'DESC']),
            'charges' => $this->em->getRepository(MembershipCharge::class)
                ->findBy(['member' => $member], ['id' => 'DESC']),
            'mandates' => $this->em->getRepository(SepaMandate::class)
                ->findBy(['member' => $member], ['id' => 'DESC']),
            'history' => $this->em->getRepository(MembershipHistory::class)->findBy(['member' => $member], ['id' => 'DESC'], 50),
            'canFinance' => $canFinance,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership/charge/{id}/payment', name: 'membership_payment', requirements: ['id' => '\d+'], defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['GET', 'POST'])]
    public function payment(MembershipCharge $charge, Request $request): Response
    {
        $this->assertClubPermission(PermissionModule::FINANCE, PermissionAction::EDIT);
        $this->denyAccessUnlessGranted(MemberManagementVoter::MANAGE, $charge->getMember());
        $this->assertClub($charge->getMember()->getClub() ?? throw $this->createAccessDeniedException('Vereinszuordnung erforderlich.'));
        
        $form = $this->forms->createNamedBuilder('membership_payment')
            ->add('amount', F\MoneyType::class, $this->money('Zahlung EUR'))
            ->add(
                'reference', 
                F\TextType::class, [
                    'label' => 'Zahlungsreferenz / Beleg', 
                    'constraints' => [
                        new Assert\NotBlank(), 
                        new Assert\Length(max: 180)
                    ]
                ])
            ->getForm()
            ->handleRequest($request);

        if ($response = $this->process($form, function () use ($charge, $form): void {
            $d = $form->getData();
            $this->finance->pay($charge, $d['amount'], $d['reference'], $this->account()->getUserIdentifier());
        }, 'membership_member', ['id' => $charge->getMember()->getId()])) { return $response; }

        return $this->adminPage('membership/form.html.twig', [
            'title' => 'Zahlung erfassen: ' . $charge->getDescription(), 
            'form' => $form->createView(),
            'explanation' => 'Offen: ' . number_format($charge->getOutstandingCents() / 100, 2, ',', '.') . ' EUR. Jede Zahlung wird mit Referenz und Bearbeiter unveränderlich protokolliert.',
            'payments' => $this->em->getRepository(MembershipPayment::class)->findBy(['charge' => $charge]),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/admin/membership/mandate/{id}/revoke', name: 'membership_mandate_revoke', requirements: ['id' => '\d+'], defaults: self::ADMIN_ROUTE_DEFAULTS, methods: ['POST'])]
    public function revoke(SepaMandate $mandate, Request $request): Response
    {
        $this->assertClubPermission(PermissionModule::FINANCE, PermissionAction::EDIT);
        $this->denyAccessUnlessGranted(MemberManagementVoter::MANAGE, $mandate->getMember());
        
        $this->assertClub($mandate->getMember()->getClub() ?? throw $this->createAccessDeniedException('Vereinszuordnung erforderlich.'));

        if (!$this->isCsrfTokenValid('mandate_revoke_' . $mandate->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        try {
            $this->em->wrapInTransaction(function () use ($mandate): void {
                $mandate->revoke(new \DateTimeImmutable('today'));
                $this->memberships->record(
                    $mandate->getMember(), 
                    'sepa_revoked', 
                    $this->account()->getUserIdentifier(), 
                    'SEPA-Mandat widerrufen.'
                );
            });
            $this->addFlash('success', 'Mandat widerrufen.');
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }
        return $this->redirectToRoute('membership_member', ['id' => $mandate->getMember()->getId()]);
    }

    private function process(FormInterface $form, callable $action, string $route, array $parameters = [], string $success = 'Änderung gespeichert.'): ?Response
    {
        if (!$form->isSubmitted() || !$form->isValid()) { return null; }

        try {
            $action();
            $this->addFlash('success', $success);
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        } catch (UniqueConstraintViolationException|OptimisticLockException) {
            $this->addFlash('danger', 'Der Vorgang wurde zwischenzeitlich geändert oder der eindeutige Datensatz ist bereits vorhanden. Bitte den aktuellen Stand prüfen; keine doppelte Buchung wurde gespeichert.');
        }

        return $this->redirectToRoute($route, $parameters, Response::HTTP_SEE_OTHER);
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) { throw $this->createAccessDeniedException(); }
        return $user;
    }

    private function ownMember(): Member
    {
        $member = $this->account()->getMember();
        if ($member === null) { throw $this->createAccessDeniedException(); }
        return $member;
    }

    private function assertClub(Club $club): void
    {
        if ($this->clubContext->getClub()?->getId() !== $club->getId()) {
            throw $this->createAccessDeniedException('Verein nicht im Verwaltungsbereich.');
        }
    }

    private function assertClubPermission(PermissionModule $module, PermissionAction $action): void
    {
        $club = $this->clubContext->getClub() ?? throw $this->createAccessDeniedException('Kein Verein ausgewählt.');
        if (!$this->moduleAccess->can($this->account(), $club, $module, $action)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function money(string $label): array
    {
        return [
            'label' => $label, 
            'currency' => 'EUR', 
            'divisor' => 100, 
            'input' => 'integer', 
            'constraints' => [new Assert\Range(min: 0, max: 100000000)]
        ];
    }

    private function policyForm(MembershipPolicy $policy, bool $quorumOnly = false): FormInterface
    {
        return $this->forms->createNamed('membership_policy', MembershipPolicyType::class, $policy, [
            'csrf_token_id' => 'membership_policy_'.$policy->getClub()->getId(),
            'club' => $policy->getClub(),
            'quorum_only' => $quorumOnly,
        ]);
    }

    private function completeApplication(MembershipApplication $application, ?Person $person, string $actor, string $note, bool $separateIdentity = false): void
    {
        $member = $this->memberships->approve($application, $person, $actor, $note, $separateIdentity);
        $policy = $this->memberships->policy($application->getClub());
        if ($policy?->getOnboardingContributionClass() !== null) {
            $this->finance->assign($member, $policy->getOnboardingContributionClass(), null, 0, null, $actor);
        }
        if ($policy?->isOnboardingIssueAnnualCharge()) {
            $year = (int) date('Y');
            $due = new \DateTimeImmutable($year.'-'.($policy->getOnboardingChargeDue() ?? '12-31'));
            if ($policy->getOnboardingContributionClass()?->getBillingPeriod() === 'monthly') {
                $this->finance->monthly($member, date('Y-m'), $due, $actor);
            } else {
                $this->finance->annual($member, $year, $due, $actor);
            }
        }
        $this->memberships->queue(
            'application-onboarded:'.$application->getId(),
            $application->getEmail(),
            'Mitgliedschaft eingerichtet',
            'Ihre Mitgliedschaft wurde nach den bestätigten Vereinsregeln eingerichtet. Beitragsinformationen finden Sie in Ihrem Mitgliederbereich oder wenden Sie sich an die Verwaltung.',
        );
    }

    private function saveContribution(ContributionClass $class): void
    {
        $class->validateBilling();
        $duplicate = $this->em->getRepository(ContributionClass::class)
            ->findOneBy(['club' => $class->getClub(), 'name' => $class->getName()]);
        
        if ($duplicate !== null && $duplicate->getId() !== $class->getId()) { 
            throw new \DomainException('Diese Beitragsklasse existiert bereits.'); 
        }

        if ($class->getId() !== null) {
            if (!$class->isFamily()) {
                $dependants = $this->em->getRepository(Member::class)
                    ->createQueryBuilder('m')
                    ->select('COUNT(m.id)')
                    ->join('m.familyPayer', 'p')
                    ->where('p.contributionClass = :class')
                    ->setParameter('class', $class)
                    ->getQuery()
                    ->getSingleScalarResult();
                
                if ((int) $dependants > 0) { 
                    throw new \DomainException('Familienbeitragsklasse mit abhängigen Mitgliedern nicht in einen Einzelbeitrag umwandeln.'); 
                }
            }
            $excessDiscounts = $this->em->getRepository(Member::class)
                ->createQueryBuilder('m')
                ->select('COUNT(m.id)')
                ->where('m.contributionClass = :class')
                ->andWhere('m.contributionDiscountCents > :amount')
                ->setParameter('class', $class)
                ->setParameter('amount', $class->getAnnualCents())
                ->getQuery()
                ->getSingleScalarResult();

            if ((int) $excessDiscounts > 0) { 
                throw new \DomainException('Zuerst Ermäßigungen anpassen, die den neuen Jahresbeitrag übersteigen.'); 
            }
        }
        $this->em->persist($class); $this->em->flush();
    }

    private function contributionForm(ContributionClass $class, string $name = 'contribution_class'): FormInterface
    {
        return $this->forms->createNamed($name, ContributionClassType::class, $class, [
            'csrf_token_id' => $name.'_'.$class->getClub()->getId(),
        ]);
    }

    private function adminPage(string $template, array $parameters): Response
    {
        return $this->privatePage($template, ['membership_layout' => 'admin/membership/layout.html.twig'] + $parameters);
    }

    private function privatePage(string $template, array $parameters): Response
    {
        $response = $this->render($template, $parameters);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
