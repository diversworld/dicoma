<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Entity\FrontendPublication;
use App\Enum\PermissionAction;
use App\Security\WebsiteConfigurationAccess;
use App\Service\AdminClubContext;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class FrontendPublicationCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly AdminClubContext $clubContext,
        private readonly WebsiteConfigurationAccess $access,
    ) {}

    public static function getEntityFqcn(): string { return FrontendPublication::class; }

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
        $this->assertPublication($context->getEntity()->getInstance(), PermissionAction::EDIT);
        if ($context->getRequest()->isXmlHttpRequest()) {
            throw $this->createAccessDeniedException('Freigaben können nur über das Formular bearbeitet werden.');
        }
        return parent::edit($context);
    }

    public function detail(AdminContext $context)
    {
        $this->assertPublication($context->getEntity()->getInstance(), PermissionAction::READ);
        return parent::detail($context);
    }

    public function createEntity(string $entityFqcn): FrontendPublication
    {
        return new FrontendPublication($this->club(PermissionAction::CREATE));
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->andWhere('entity.club = :club')->setParameter('club', $this->club(PermissionAction::READ));
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->assertPublication($entityInstance, PermissionAction::CREATE);
        parent::persistEntity($entityManager, $entityInstance);
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->assertPublication($entityInstance, PermissionAction::EDIT);
        parent::updateEntity($entityManager, $entityInstance);
    }

    public function configureActions(Actions $actions): Actions
    {
        $disabled = [Action::DELETE, Action::BATCH_DELETE];
        if (!$this->access->canManagePortal(PermissionAction::CREATE)) { $disabled[] = Action::NEW; }
        if (!$this->access->canManagePortal(PermissionAction::EDIT)) { $disabled[] = Action::EDIT; }
        return $actions->disable(...$disabled);
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Frontend-Freigabe')
            ->setEntityLabelInPlural('Frontend-Freigaben')
            ->setHelp(Crud::PAGE_INDEX, 'Derzeit kann hier nur die interne Nachrichtenfunktion freigegeben werden. Bestehende Fachberechtigungen gelten zusätzlich.');
    }

    public function configureFields(string $pageName): iterable
    {
        yield ChoiceField::new('featureKey', 'Frontend-Funktion')
            ->setChoices(['Interne Nachrichten' => FrontendPublication::MESSAGES])
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT);
        yield BooleanField::new('portalEnabled', 'Im angemeldeten Portal sichtbar')
            ->renderAsSwitch(false);
    }

    private function club(PermissionAction $action): Club
    {
        $allowed = $this->access->canManagePortal($action)
            || ($action === PermissionAction::READ
                && ($this->access->canManagePortal(PermissionAction::CREATE) || $this->access->canManagePortal(PermissionAction::EDIT)));
        $club = $this->clubContext->getClub();
        if (!$allowed || $club === null) {
            throw $this->createAccessDeniedException('Keine Berechtigung für Frontend-Freigaben.');
        }
        return $club;
    }

    private function assertPublication(mixed $publication, PermissionAction $action): void
    {
        $club = $this->club($action);
        if (!$publication instanceof FrontendPublication || $publication->getClub()->getId() !== $club->getId()) {
            throw $this->createAccessDeniedException('Diese Freigabe gehört nicht zum Website-Verein.');
        }
    }
}
