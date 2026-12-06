<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Entity\ClubEvent;
use App\Entity\ClubEventRegistration;
use App\Entity\FileAction;
use App\Entity\User;
use App\Entity\WebsitePublication;
use App\Enum\PermissionAction;
use App\Form\MediaImageType;
use App\Form\ClubEventType;
use App\Security\EditorialAccess;
use App\Security\FolderPermissions;
use App\Service\AdminClubContext;
use App\Service\ClubEventConflictService;
use App\Service\ClubEventSeries;
use App\Service\MembershipRoleContinuity;
use App\Service\RecycleBin;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[AdminRoute(path: '/event-management', name: 'event_management')]
final class ClubEventCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly AdminClubContext $clubs,
        private readonly EditorialAccess $access,
        private readonly FolderPermissions $folders,
        private readonly MembershipRoleContinuity $continuity,
        private readonly EntityManagerInterface $em,
        private readonly ClubEventSeries $series,
        private readonly ClubEventConflictService $conflicts,
        private readonly ClubEventAdminController $operations,
        private readonly RecycleBin $recycleBin,
        private readonly LoggerInterface $logger,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    public static function getEntityFqcn(): string { return ClubEvent::class; }

    public function index(AdminContext $context)
    {
        $this->club(PermissionAction::READ);
        return parent::index($context);
    }

    public function new(AdminContext $context)
    {
        return $this->withWriteLock($context, function () use ($context) {
            $this->club(PermissionAction::CREATE);
            return parent::new($context);
        });
    }

    public function edit(AdminContext $context)
    {
        if ($context->getRequest()->isXmlHttpRequest()) {
            throw $this->createAccessDeniedException('Veranstaltungen können nur über das Formular bearbeitet werden.');
        }
        return $this->withWriteLock($context, function () use ($context) {
            $event = $this->event($context, PermissionAction::EDIT);
            if ($event->isCancelled() || $this->hasRegistrations($event, $context->getRequest()->isMethod('POST'))) {
                throw new ConflictHttpException('Eine abgesagte Veranstaltung oder Veranstaltung mit Anmeldungen kann nicht geändert werden.');
            }
            return parent::edit($context);
        });
    }

    public function detail(AdminContext $context)
    {
        $this->event($context, PermissionAction::READ);
        return parent::detail($context);
    }

    public function delete(AdminContext $context)
    {
        $event = $this->event($context, PermissionAction::DELETE);
        $request = $context->getRequest();
        if (!$request->isMethod('POST')) { throw new MethodNotAllowedHttpException(['POST']); }
        if (!$this->isCsrfTokenValid('ea-delete', $request->request->getString('token'))) {
            throw $this->createAccessDeniedException('Ungültiger CSRF-Token.');
        }
        $request->request->set('_token', $this->csrf->getToken('event_admin_delete_'.$event->getId())->getValue());
        return $this->operations->delete($event->getId(), $request, $this->em, $this->recycleBin, $this->logger);
    }

    public function createEntity(string $entityFqcn): ClubEvent
    {
        return new ClubEvent($this->club(PermissionAction::CREATE));
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->andWhere('entity.club = :club')->setParameter('club', $this->club(PermissionAction::READ));
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $entityManager->persist($entityInstance);
        $this->series->materialize($entityInstance);
        $entityManager->flush();
    }

    public function createNewFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        return $this->addConflictValidation(parent::createNewFormBuilder($entityDto, $formOptions, $context));
    }

    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        return $this->addConflictValidation(parent::createEditFormBuilder($entityDto, $formOptions, $context));
    }

    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        if (!$this->can(PermissionAction::READ) && (($context->getRequest()->request->all('ea')['newForm']['btn'] ?? null) === Action::SAVE_AND_RETURN)) {
            return $this->redirectToRoute('app_portal', ['_locale' => $context->getRequest()->getLocale()], Response::HTTP_SEE_OTHER);
        }
        return parent::getRedirectResponseAfterSave($context, $action);
    }

    public function configureActions(Actions $actions): Actions
    {
        $disabled = [Action::BATCH_DELETE];
        if (!$this->can(PermissionAction::CREATE)) { $disabled[] = Action::NEW; }
        if (!$this->can(PermissionAction::EDIT)) { $disabled[] = Action::EDIT; $disabled[] = Action::SAVE_AND_CONTINUE; }
        if (!$this->can(PermissionAction::DELETE)) { $disabled[] = Action::DELETE; }
        $booking = Action::new('bookings', 'Buchungen', 'fa fa-users')
            ->linkToRoute('admin_club_event', static fn (ClubEvent $event): array => ['id' => $event->getId()]);
        if ($this->can(PermissionAction::READ) && ($club = $this->clubs->getClub()) !== null
            && $this->em->getRepository(WebsitePublication::class)->count(['club' => $club, 'kind' => 'event']) > 0) {
            $actions->add(Crud::PAGE_INDEX, Action::new('legacyEvents', 'Redaktionelle Altveranstaltungen')
                ->linkToRoute('admin_club_events')->createAsGlobalAction());
        }
        $editable = fn (ClubEvent $event): bool => !$event->isCancelled() && !$this->hasRegistrations($event);
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL)->add(Crud::PAGE_INDEX, $booking)->add(Crud::PAGE_DETAIL, $booking)
            ->update(Crud::PAGE_INDEX, Action::EDIT, fn (Action $action) => $action->displayIf($editable))
            ->update(Crud::PAGE_DETAIL, Action::EDIT, fn (Action $action) => $action->displayIf($editable))
            ->disable(...$disabled);
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Veranstaltung')
            ->setEntityLabelInPlural('Veranstaltungen & Buchungen')
            ->setDefaultSort(['startsAt' => 'DESC']);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('title', 'Titel');
        yield DateTimeField::new('startsAt', 'Beginn')->setFormTypeOption('input', 'datetime_immutable');
        yield DateTimeField::new('endsAt', 'Ende')->setFormTypeOption('input', 'datetime_immutable');
        yield TextField::new('location', 'Ort');
        yield BooleanField::new('published', 'Veröffentlicht')->renderAsSwitch(false);
        yield BooleanField::new('cancelled', 'Abgesagt')->renderAsSwitch(false)->hideOnForm();
        if ($pageName === Crud::PAGE_INDEX) { return; }
        $event = $this->getContext()?->getEntity()->getInstance();
        if (!$event instanceof ClubEvent) { throw new \LogicException('Veranstaltung fehlt.'); }
        $club = $event->getClub();
        yield TextareaField::new('description', 'Beschreibung');
        yield ChoiceField::new('eventType', 'Kategorie')->setChoices([
            'Vereinsveranstaltung' => 'event', 'Kurs' => 'course', 'Turnier' => 'tournament',
            'Tauchgang' => 'dive', 'Ausfahrt' => 'trip', 'Sonstige Veranstaltung' => 'other',
        ]);
        yield AssociationField::new('division', 'Sparte')->renderAsNativeWidget()->setRequired(false)
            ->setFormTypeOption('query_builder', static fn (EntityRepository $r) => ClubEventType::divisionQuery($r, $club));
        yield AssociationField::new('responsible', 'Verantwortliche Person')->renderAsNativeWidget()->setRequired(false)
            ->setFormTypeOption('choice_label', 'fullName')
            ->setFormTypeOption('query_builder', static fn (EntityRepository $r) => ClubEventType::responsibleQuery($r, $club));
        yield AssociationField::new('course', 'Kurs dieses Ereignisses')->renderAsNativeWidget()->setRequired(false)
            ->setFormTypeOption('query_builder', static fn (EntityRepository $r) => ClubEventType::courseQuery($r, $club));
        yield AssociationField::new('tournament', 'Turnier dieses Ereignisses')->renderAsNativeWidget()->setRequired(false)
            ->setFormTypeOption('query_builder', static fn (EntityRepository $r) => ClubEventType::tournamentQuery($r, $club));
        yield ChoiceField::new('pricing', 'Veranstaltungsart')->setChoices(['Kostenfrei, nur aktive Mitglieder' => 'members_free', 'Kostenpflichtig, Mitglieder und Gäste' => 'paid']);
        yield MoneyField::new('memberFeeCents', 'Mitgliederpreis')->setCurrency('EUR');
        yield MoneyField::new('guestFeeCents', 'Gästepreis')->setCurrency('EUR');
        yield DateTimeField::new('deadline', 'Anmeldefrist')->setFormTypeOption('input', 'datetime_immutable')->setRequired(false);
        yield IntegerField::new('capacity', 'Teilnehmerplätze (leer = unbegrenzt)')->setRequired(false);
        yield ChoiceField::new('recurrence', 'Wiederholung')->setChoices(['Wöchentlich' => 'weekly', 'Monatlich' => 'monthly'])->setRequired(false);
        yield DateField::new('recurrenceUntil', 'Wiederholen bis einschließlich')->setFormTypeOption('input', 'datetime_immutable')->setRequired(false);
        yield BooleanField::new('registrationEnabled', 'Anmeldungen aktivieren')->renderAsSwitch(false);
        $image = $event->getImage();
        $user = $this->getUser();
        $locked = $this->access->functionModelEnabled() && $image !== null
            && (!$user instanceof User || $image->getClub()->getId() !== $club->getId()
                || !$this->folders->can($user, $club, $image->getFolder(), FileAction::READ));
        yield AssociationField::new('image', 'Bild aus der Dateiverwaltung')->setFormType(MediaImageType::class)
            ->setFormTypeOption('club', $club)->setFormTypeOption('disabled', $locked)->setRequired(false)->onlyOnForms();
        yield ChoiceField::new('imageWidth', 'Bildbreite')->setChoices(['Klein – 25 %' => 'small', 'Mittel – 40 %' => 'medium', 'Groß – 65 %' => 'large', 'Volle Breite' => 'full']);
        yield ChoiceField::new('imagePosition', 'Bildposition')->setChoices(['Über dem Text' => 'top', 'Links neben dem Text' => 'left', 'Rechts neben dem Text' => 'right', 'Unter dem Text' => 'bottom']);
    }

    private function addConflictValidation(FormBuilderInterface $builder): FormBuilderInterface
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            if ($event->getForm()->isValid() && ($message = $this->conflicts->firstFor($event->getData())) !== null) {
                $event->getForm()->addError(new FormError($message));
            }
        }, -2048);
        return $builder;
    }

    private function can(PermissionAction $action): bool
    {
        return $this->access->functionModelEnabled()
            ? $this->access->can($action)
            : ($this->isGranted(User::ROLE_ADMIN) || $this->access->can($action));
    }

    private function club(PermissionAction $action): Club
    {
        if (!$this->can($action)) { throw $this->createAccessDeniedException('Keine Berechtigung für diese Veranstaltungsaktion.'); }
        return $this->clubs->getClub() ?? throw $this->createAccessDeniedException('Vereinszuordnung erforderlich.');
    }

    private function event(AdminContext $context, PermissionAction $action): ClubEvent
    {
        $club = $this->club($action);
        $event = $context->getEntity()->getInstance();
        if (!$event instanceof ClubEvent || $event->getClub()->getId() !== $club->getId()) {
            throw $this->createNotFoundException();
        }
        return $event;
    }

    private function hasRegistrations(ClubEvent $event, bool $lock = false): bool
    {
        if (!$lock) {
            return $this->em->getRepository(ClubEventRegistration::class)->count(['event' => $event]) > 0;
        }
        return $this->em->getRepository(ClubEventRegistration::class)->createQueryBuilder('registration')
            ->where('registration.event = :event')->setParameter('event', $event)
            ->setMaxResults(1)->getQuery()->setLockMode(LockMode::PESSIMISTIC_READ)->getResult() !== [];
    }

    private function withWriteLock(AdminContext $context, callable $operation): mixed
    {
        if (!$context->getRequest()->isMethod('POST')) { return $operation(); }
        $club = $this->clubs->getClub() ?? throw $this->createAccessDeniedException('Vereinszuordnung erforderlich.');
        $id = $context->getEntity()->getInstance()?->getId();
        return $this->em->getConnection()->transactional(function () use ($club, $id, $context, $operation) {
            $this->continuity->lockClub($club);
            $this->em->clear();
            if ($id !== null) {
                $event = $this->em->find(ClubEvent::class, $id, LockMode::PESSIMISTIC_WRITE) ?? throw $this->createNotFoundException();
                $this->em->refresh($event, LockMode::PESSIMISTIC_WRITE);
                $context->getEntity()->setInstance($event);
            }
            return $operation();
        });
    }
}
