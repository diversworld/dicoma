<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Entity\WebsiteLegalPage;
use App\Enum\PermissionAction;
use App\Security\WebsiteConfigurationAccess;
use App\Service\AdminClubContext;
use App\Service\PublicWebsite;
use Doctrine\ORM\EntityManagerInterface;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class WebsiteLegalPageCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly PublicWebsite $website,
        private readonly AdminClubContext $clubContext,
        private readonly WebsiteConfigurationAccess $websiteConfigurationAccess,
    ) {}

    public static function getEntityFqcn(): string { return WebsiteLegalPage::class; }

    public function index(AdminContext $context)
    {
        $this->club(PermissionAction::READ);
        return parent::index($context);
    }

    public function new(AdminContext $context)
    {
        $this->club(PermissionAction::CREATE);
        return parent::new($context);
    }

    public function edit(AdminContext $context)
    {
        $this->assertPage($context->getEntity()->getInstance(), PermissionAction::EDIT);
        if ($context->getRequest()->isXmlHttpRequest()) {
            throw $this->createAccessDeniedException('Rechtsseiten können nur über das Formular bearbeitet werden.');
        }
        return parent::edit($context);
    }

    public function detail(AdminContext $context)
    {
        $this->assertPage($context->getEntity()->getInstance(), PermissionAction::READ);
        return parent::detail($context);
    }

    public function createEntity(string $entityFqcn): WebsiteLegalPage
    {
        return new WebsiteLegalPage($this->club(PermissionAction::CREATE));
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->andWhere('entity.club = :club')->setParameter('club', $this->club(PermissionAction::READ));
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->assertPage($entityInstance, PermissionAction::CREATE);
        parent::persistEntity($entityManager, $entityInstance);
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->assertPage($entityInstance, PermissionAction::EDIT);
        parent::updateEntity($entityManager, $entityInstance);
    }

    public function configureActions(Actions $actions): Actions
    {
        $disabled = [Action::DELETE, Action::BATCH_DELETE];
        if (!$this->can(PermissionAction::CREATE)) { $disabled[] = Action::NEW; }
        if (!$this->can(PermissionAction::EDIT)) { $disabled[] = Action::EDIT; }
        return $actions->disable(...$disabled);
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Rechtsseite')
            ->setEntityLabelInPlural('Rechtsseiten')
            ->setHelp(Crud::PAGE_INDEX, 'Diese Seiten sind dauerhaft öffentlich. Die Inhalte müssen durch den Verein eingetragen und rechtlich geprüft werden.');
    }

    public function configureFields(string $pageName): iterable
    {
        yield ChoiceField::new('pageType', 'Rechtsseite')
            ->setChoices(['Impressum' => WebsiteLegalPage::IMPRINT, 'Datenschutzerklärung' => WebsiteLegalPage::PRIVACY])
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT);
        yield TextareaField::new('body', 'Inhalt')
            ->setRequired(false)
            ->setFormTypeOption('attr', ['data-plain-text' => 'true', 'rows' => 20])
            ->setHelp('Der Text ist unmittelbar öffentlich sichtbar. Eine rechtliche Prüfung erfolgt nicht automatisch.');
    }

    private function club(PermissionAction $action): Club
    {
        $club = $this->website->club();
        if ($club === null || !$this->can($action)) {
            throw $this->createAccessDeniedException('Keine Berechtigung für die Rechtsseiten des Website-Vereins.');
        }
        return $club;
    }

    private function can(PermissionAction $action): bool
    {
        $club = $this->website->club();
        if ($club === null || $club->getId() !== $this->clubContext->getClub()?->getId()) {
            return false;
        }
        if ($this->websiteConfigurationAccess->can($action)) {
            return true;
        }
        return $action === PermissionAction::READ
            && ($this->websiteConfigurationAccess->can(PermissionAction::EDIT) || $this->websiteConfigurationAccess->can(PermissionAction::CREATE));
    }

    private function assertPage(mixed $page, PermissionAction $action): void
    {
        $club = $this->club($action);
        if (!$page instanceof WebsiteLegalPage || $page->getClub()->getId() !== $club->getId()) {
            throw $this->createAccessDeniedException('Diese Rechtsseite gehört nicht zum Website-Verein.');
        }
    }
}
