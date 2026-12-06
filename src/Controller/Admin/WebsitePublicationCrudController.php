<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Entity\WebsitePublication;
use App\Enum\PermissionAction;
use App\Security\EditorialAccess;
use App\Service\PublicWebsite;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

abstract class WebsitePublicationCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly DashboardController $editorial,
        private readonly EditorialAccess $access,
        private readonly PublicWebsite $website,
        private readonly AdminUrlGenerator $urls,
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
        $this->club(PermissionAction::CREATE);
        $request = $context->getRequest();
        if ($request->isMethod('POST') && ($request->request->all('website_publication')['kind'] ?? null) !== $this->kind()) {
            throw new BadRequestHttpException('Der Inhaltstyp passt nicht zu diesem Redaktionsbereich.');
        }
        $request->query->set('kind', $this->kind());
        $this->setReturnUrl($context);
        return $this->editorial->newWebsitePublication($request, $this->website);
    }

    public function edit(AdminContext $context)
    {
        $club = $this->club(PermissionAction::EDIT);
        $publication = $context->getEntity()->getInstance();
        if (!$publication instanceof WebsitePublication || $publication->getClub()->getId() !== $club->getId() || $publication->getKind() !== $this->kind()) {
            throw $this->createNotFoundException();
        }
        if ($context->getRequest()->isXmlHttpRequest()) {
            throw $this->createAccessDeniedException('Beiträge können nur über das Redaktionsformular bearbeitet werden.');
        }
        $this->setReturnUrl($context);
        return $this->editorial->editWebsitePublication($context->getRequest(), $this->website, $publication->getId());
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
        $disabled = [Action::DELETE, Action::BATCH_DELETE, Action::DETAIL];
        if (!$this->access->can(PermissionAction::CREATE)) { $disabled[] = Action::NEW; }
        if (!$this->access->can(PermissionAction::EDIT)) { $disabled[] = Action::EDIT; }
        if (!$this->access->can(PermissionAction::DELETE)) { $disabled[] = Action::DELETE; }
        return $actions->disable(...$disabled);
    }

    public function configureCrud(Crud $crud): Crud
    {
        $page = $this->kind() === 'page';
        return $crud->setEntityLabelInSingular($page ? 'Website-Seite' : 'Artikel')
            ->setEntityLabelInPlural($page ? 'Website-Seiten' : 'Artikel & Neuigkeiten')
            ->setDefaultSort(['id' => 'DESC'])
            ->setHelp(Crud::PAGE_INDEX, 'Veranstaltungen mit Buchungen werden unter „Veranstaltungen & Buchungen“ verwaltet.');
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('title', 'Titel');
        yield BooleanField::new('published', 'Freigabe')->renderAsSwitch(false);
        yield DateTimeField::new('publishAt', 'Öffentlich ab');
        yield IntegerField::new('id', 'Veröffentlichung')
            ->onlyOnIndex()
            ->setSortable(false)
            ->setCustomOption('canEdit', $this->access->can(PermissionAction::EDIT))
            ->setCustomOption('canDelete', $this->access->can(PermissionAction::DELETE))
            ->setTemplatePath('admin/editorial/crud_actions.html.twig');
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
