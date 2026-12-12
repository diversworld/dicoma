<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Entity\FileAction;
use App\Entity\Sport;
use App\Entity\User;
use App\Entity\WebsitePublication;
use App\Enum\PermissionAction;
use App\Form\MediaImageType;
use App\Form\WebsitePublicationType;
use App\Security\EditorialAccess;
use App\Security\FolderPermissions;
use App\Service\AdminClubContext;
use App\Service\MembershipRoleContinuity;
use App\Service\PortalNavigation;
use App\Service\PublicWebsite;
use App\Service\RecycleBin;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\ActionDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

abstract class WebsitePublicationCrudController extends AbstractCrudController
{
    private ?int $changedClubId = null;

    public function __construct(
        private readonly DashboardController $editorial,
        private readonly EditorialAccess $access,
        private readonly PublicWebsite $website,
        private readonly AdminUrlGenerator $urls,
        private readonly EntityManagerInterface $em,
        private readonly AdminClubContext $clubContext,
        private readonly MembershipRoleContinuity $continuity,
        private readonly FolderPermissions $folderPermissions,
        private readonly PortalNavigation $navigation,
        private readonly RecycleBin $recycleBin,
        private readonly LoggerInterface $logger,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    abstract protected function kind(): string;

    public static function getEntityFqcn(): string { return WebsitePublication::class; }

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
            throw $this->createAccessDeniedException('Beiträge können nur über das Formular bearbeitet werden.');
        }
        return $this->withWriteLock($context, function () use ($context) {
            $publication = $this->publication($context, PermissionAction::EDIT);
            if ($context->getRequest()->isMethod('POST')) {
                $data = $context->getRequest()->request->all($context->getEntity()->getName());
                $version = $data['version'] ?? null;
                if (!is_string($version) || !preg_match('/^[1-9][0-9]{0,9}$/D', $version)) {
                    throw new BadRequestHttpException('Ungültiger Versionswert.');
                }
                if ((int) $version !== $publication->getVersion()) {
                    throw new ConflictHttpException('Der Beitrag wurde zwischenzeitlich geändert. Bitte neu laden.');
                }
            }
            return parent::edit($context);
        });
    }

    public function detail(AdminContext $context)
    {
        $this->publication($context, PermissionAction::READ);
        return parent::detail($context);
    }

    public function delete(AdminContext $context)
    {
        $publication = $this->publication($context, PermissionAction::DELETE);
        $request = $context->getRequest();
        if (!$request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        if (!$this->isCsrfTokenValid('ea-delete', $request->request->getString('token'))) {
            throw $this->createAccessDeniedException('Ungültiger CSRF-Token.');
        }
        $request->request->set('_token', $this->csrf->getToken('website_publication_delete_'.$publication->getId())->getValue());
        $request->request->set('version', $request->query->getString('version'));
        $request->attributes->set('website_publication_crud_kind', $this->kind());
        $this->setReturnUrl($context);
        return $this->editorial->deleteWebsitePublication($publication->getId(), $request, $this->website, $this->navigation, $this->recycleBin, $this->logger);
    }

    public function createEntity(string $entityFqcn): WebsitePublication
    {
        $publication = new WebsitePublication($this->club(PermissionAction::CREATE));
        $publication->setKind($this->kind());
        return $publication;
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $entityInstance->record($this->getUser()->getUserIdentifier());
        parent::persistEntity($entityManager, $entityInstance);
        $this->changedClubId = $entityInstance->getClub()->getId();
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $entityInstance->record($this->getUser()->getUserIdentifier());
        parent::updateEntity($entityManager, $entityInstance);
        $this->changedClubId = $entityInstance->getClub()->getId();
    }

    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        $button = $context->getRequest()->request->all('ea')['newForm']['btn'] ?? null;
        if ($button === Action::SAVE_AND_RETURN && !$this->access->can(PermissionAction::READ)) {
            return $this->redirectToRoute('app_portal', ['_locale' => $context->getRequest()->getLocale()], Response::HTTP_SEE_OTHER);
        }
        return parent::getRedirectResponseAfterSave($context, $action);
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $entities = $responseParameters->get('entities');
        if ($entities !== null) {
            foreach ($entities as $entity) { $this->addDeleteVersion($entity); }
        } elseif (($entity = $responseParameters->get('entity')) instanceof EntityDto) {
            $this->addDeleteVersion($entity);
        }
        return parent::configureResponseParameters($responseParameters);
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->andWhere('entity.club = :club AND entity.kind = :kind')
            ->setParameter('club', $this->club(PermissionAction::READ))
            ->setParameter('kind', $this->kind());
    }

    public function configureActions(Actions $actions): Actions
    {
        $disabled = [Action::BATCH_DELETE];
        if (!$this->access->can(PermissionAction::CREATE)) { $disabled[] = Action::NEW; }
        if (!$this->access->can(PermissionAction::EDIT)) { $disabled[] = Action::EDIT; $disabled[] = Action::SAVE_AND_CONTINUE; }
        if (!$this->access->can(PermissionAction::DELETE)) { $disabled[] = Action::DELETE; }
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL)->disable(...$disabled);
    }

    public function configureCrud(Crud $crud): Crud
    {
        $page = $this->kind() === 'page';
        return $crud->setEntityLabelInSingular($page ? 'Website-Seite' : 'Artikel')
            ->setEntityLabelInPlural($page ? 'Website-Seiten' : 'Artikel & Neuigkeiten')
            ->setDefaultSort(['id' => 'DESC'])
            ->setHelp(Crud::PAGE_INDEX, 'Veranstaltungen mit Buchungen werden unter „Veranstaltungen & Buchungen“ verwaltet.');
    }

    public function configureAssets(Assets $assets): Assets
    {
        return $assets
            ->addCssFile('css/admin/website_publication_editor.css')
            ->addJsFile('js/admin/website_publication_editor.js');
    }

    public function configureFields(string $pageName): iterable
    {
        $locale = $this->getContext()?->getRequest()->getLocale();
        if (!is_string($locale) || $locale === '') {
            $locale = 'de';
        }

        yield TextField::new('title', 'Titel');
        yield BooleanField::new('published', 'Freigabe')->renderAsSwitch(false);
        yield DateTimeField::new('publishAt', 'Öffentlich ab')->setFormTypeOption('input', 'datetime_immutable');
        if ($pageName === Crud::PAGE_INDEX) {
            return;
        }
        yield TextareaField::new('summary', 'Kurzbeschreibung')
            ->setHelp('Kurz und treffend (max. 500 Zeichen). Wird in Listen und Vorschauen angezeigt.')
            ->setFormTypeOption('attr', ['data-plain-text' => 'true', 'maxlength' => 500, 'rows' => 3]);
        yield TextareaField::new('body', 'Öffentlicher Inhalt')
            ->setHelp('Rich-Text Editor: Abschnitte, Listen und Buttons über Format/Vorlagen. Die Vorschau zeigt die Website-Darstellung.')
            ->setFormTypeOption('attr', [
                'rows' => 18,
                'data-cms-editor' => 'website-publication-body',
                'data-preview-url' => '/admin/'.$locale.'/api/editorial/body-preview',
            ]);
        $publication = $this->getContext()?->getEntity()->getInstance();
        $club = $this->website->club();
        if (!$publication instanceof WebsitePublication || !$club instanceof Club) {
            throw new \LogicException('Website-Beitrag oder Verein fehlt.');
        }
        yield AssociationField::new('parent', 'Übergeordnete Seite')->renderAsNativeWidget()
            ->setFormTypeOption('choice_label', 'title')
            ->setFormTypeOption('query_builder', static fn (EntityRepository $repository) => WebsitePublicationType::parentQuery($repository, $club, $publication))
            ->setRequired(false);
        if ($this->kind() === 'page') {
            yield IntegerField::new('sortOrder', 'Reihenfolge im Menü')
                ->setHelp('Kleinere Zahl = weiter oben. Gleiche Werte werden nach ID sortiert.');
            yield BooleanField::new('menuVisible', 'Im Hauptmenü anzeigen')
                ->setHelp('Wenn deaktiviert: Seite bleibt erreichbar, wird aber im Menü nicht angezeigt.')
                ->renderAsSwitch(false);
        }
        yield AssociationField::new('division', 'Sparte')->renderAsNativeWidget()
            ->setFormTypeOption('choice_label', static fn (Sport $sport): string => $sport->getName().($sport->isActive() ? '' : ' (inaktiv)'))
            ->setFormTypeOption('query_builder', static fn (EntityRepository $repository) => WebsitePublicationType::divisionQuery($repository, $club, $publication))
            ->setRequired(false);
        $image = $publication->getImage();
        $user = $this->getUser();
        $locked = $this->access->functionModelEnabled() && $image !== null
            && (!$user instanceof User || $image->getClub()->getId() !== $club->getId()
                || !$this->folderPermissions->can($user, $club, $image->getFolder(), FileAction::READ));
        yield AssociationField::new('image', 'Bild aus der Dateiverwaltung')->setFormType(MediaImageType::class)
            ->setFormTypeOption('club', $club)->setFormTypeOption('disabled', $locked)->setRequired(false)->onlyOnForms();
        yield ChoiceField::new('imageWidth', 'Bildbreite')->setChoices(['Klein – 25 %' => 'small', 'Mittel – 40 %' => 'medium', 'Groß – 65 %' => 'large', 'Volle Breite' => 'full']);
        yield ChoiceField::new('imagePosition', 'Bildposition in der Detailansicht')->setChoices(['Über dem Text' => 'top', 'Links neben dem Text' => 'left', 'Rechts neben dem Text' => 'right', 'Unter dem Text' => 'bottom']);
        if ($pageName === Crud::PAGE_EDIT) {
            yield Field::new('version')->setFormType(HiddenType::class)
                ->setFormTypeOption('mapped', false)->setFormTypeOption('data', (string) $publication->getVersion())->onlyOnForms();
        }
    }

    private function publication(AdminContext $context, PermissionAction $action): WebsitePublication
    {
        $club = $this->club($action);
        $publication = $context->getEntity()->getInstance();
        if (!$publication instanceof WebsitePublication || $publication->getClub()->getId() !== $club->getId() || $publication->getKind() !== $this->kind()) {
            throw $this->createNotFoundException();
        }
        return $publication;
    }

    private function withWriteLock(AdminContext $context, callable $operation): mixed
    {
        $this->changedClubId = null;
        try {
            if (!$this->access->functionModelEnabled() || !$context->getRequest()->isMethod('POST')) {
                $response = $operation();
            } else {
                $club = $this->clubContext->getClub() ?? throw $this->createAccessDeniedException('Keine Vereinszuordnung vorhanden.');
                $id = $context->getEntity()->getInstance()?->getId();
                $response = $this->em->getConnection()->transactional(function () use ($club, $id, $context, $operation) {
                    $this->continuity->lockClub($club);
                    $this->em->clear();
                    if ($id !== null) {
                        $entity = $this->em->find(WebsitePublication::class, $id) ?? throw $this->createNotFoundException();
                        $context->getEntity()->setInstance($entity);
                    }
                    return $operation();
                });
            }
        } catch (OptimisticLockException $e) {
            throw new ConflictHttpException('Der Beitrag wurde zwischenzeitlich geändert. Bitte neu laden.', $e);
        }
        if ($this->changedClubId !== null && !$this->navigation->invalidatePublicPages($this->changedClubId)) {
            $this->logger->warning('Public navigation cache could not be invalidated.', ['club_id' => $this->changedClubId]);
        }
        return $response;
    }

    private function addDeleteVersion(EntityDto $entity): void
    {
        $action = $entity->getActions()->get(Action::DELETE);
        $publication = $entity->getInstance();
        if ($action instanceof ActionDto && $publication instanceof WebsitePublication) {
            $url = $action->getHtmlAttributes()['formaction'] ?? null;
            if (is_string($url)) {
                $action->setHtmlAttribute('formaction', $url.(str_contains($url, '?') ? '&' : '?').'version='.$publication->getVersion());
            }
        }
    }

    private function club(PermissionAction $action): Club
    {
        if (!$this->access->can($action)) {
            throw $this->createAccessDeniedException('Keine Berechtigung für diese Aktion der Website-Redaktion.');
        }
        return $this->website->club() ?? throw $this->createAccessDeniedException('Kein Website-Verein konfiguriert.');
    }

    private function setReturnUrl(AdminContext $context): void
    {
        $url = (clone $this->urls)->unsetAll()->setDashboard(DashboardController::class)
            ->setController(static::class)->setAction(Crud::PAGE_INDEX)
            ->set('_locale', $context->getRequest()->getLocale())->generateUrl();
        $context->getRequest()->attributes->set('website_publication_crud_return', $url);
    }
}
