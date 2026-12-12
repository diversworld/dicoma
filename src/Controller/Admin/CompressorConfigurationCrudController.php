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
    public function __construct(private readonly AdminClubContext ) {}

    public static function getEntityFqcn(): string
    {
        return CompressorConfiguration::class;
    }

    public function configureCrud(Crud ): Crud
    {
        return 
            ->setEntityLabelInSingular('Kompressor')
            ->setEntityLabelInPlural('Kompressoren')
            ->setDefaultSort(['name' => 'ASC'])
            ->setFormOptions(['csrf_token_id' => 'compressor_configuration_'.->club()->getId()]);
    }

    public function createEntity(string ): CompressorConfiguration
    {
         = new CompressorConfiguration();
        ->setClub(->club());
        return ;
    }

    public function createIndexQueryBuilder(SearchDto , EntityDto , FieldCollection , FilterCollection ): QueryBuilder
    {
        return parent::createIndexQueryBuilder(, , , )
            ->andWhere('entity.club = :club')
            ->setParameter('club', ->club());
    }

    public function persistEntity(EntityManagerInterface , ): void
    {
        ->assertClub();
        parent::persistEntity(, );
    }

    public function updateEntity(EntityManagerInterface , ): void
    {
        ->assertClub();
        parent::updateEntity(, );
    }

    public function configureFields(string ): iterable
    {
        yield AssociationField::new('club', 'Verein')
            ->setFormTypeOption('choices', [->club()])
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
        return ->clubContext->getClub()
            ?? throw ->createAccessDeniedException('Bitte zuerst einen Verein auswählen.');
    }

    private function assertClub(mixed ): void
    {
        if (! instanceof CompressorConfiguration) {
            throw new \InvalidArgumentException('Ungültige Kompressor-Konfiguration.');
        }

        if (->getClub()->getId() !== ->club()->getId()) {
            throw ->createAccessDeniedException('Kompressor-Konfiguration gehört nicht zum ausgewählten Verein.');
        }
    }
}

