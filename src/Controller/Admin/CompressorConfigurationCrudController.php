<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Entity\CompressorConfiguration;
use App\Service\AdminClubContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_SUPER_ADMIN')]
final class CompressorConfigurationCrudController extends AbstractCrudController
{
    public function __construct(private readonly AdminClubContext $clubContext) {}

    public static function getEntityFqcn(): string
    {
        return CompressorConfiguration::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Kompressor')
            ->setEntityLabelInPlural('Kompressoren')
            ->setDefaultSort(['name' => 'ASC'])
            ->setFormOptions(['csrf_token_id' => 'compressor_configuration_'.$this->club()->getId()]);
    }

    public function createEntity(string $entityFqcn): CompressorConfiguration
    {
        $configuration = new CompressorConfiguration();
        $configuration->setClub($this->club());
        return $configuration;
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->andWhere('entity.club = :club')
            ->setParameter('club', $this->club());
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->assertClub($entityInstance);
        parent::persistEntity($entityManager, $entityInstance);
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->assertClub($entityInstance);
        parent::updateEntity($entityManager, $entityInstance);
    }

    public function configureFields(string $pageName): iterable
    {
        yield AssociationField::new('club', 'Verein')
            ->setFormTypeOption('choices', [$this->club()])
            ->setFormTypeOption('disabled', true)
            ->setRequired(true);

        yield TextField::new('name', 'Bezeichnung')
            ->setHelp('Beispiel: Bauer Verticus / Kompressor 1 (muss zur Eingabe im Logbuch passen).');

        yield IntegerField::new('fillingStations', 'Füllleiste (Anzahl Flaschen)')
            ->setHelp('Wie viele Flaschen können gleichzeitig angeschlossen und befüllt werden (z.B. 2 oder 4).')
            ->setFormTypeOption('attr', ['min' => 1, 'max' => 12]);
    }

    private function club(): Club
    {
        return $this->clubContext->getClub()
            ?? throw $this->createAccessDeniedException('Bitte zuerst einen Verein auswählen.');
    }

    private function assertClub(mixed $entityInstance): void
    {
        if (!$entityInstance instanceof CompressorConfiguration) {
            throw new \InvalidArgumentException('Ungültige Kompressor-Konfiguration.');
        }

        if ($entityInstance->getClub()->getId() !== $this->club()->getId()) {
            throw $this->createAccessDeniedException('Kompressor-Konfiguration gehört nicht zum ausgewählten Verein.');
        }
    }
}

