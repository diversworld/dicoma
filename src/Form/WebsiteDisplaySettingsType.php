<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\WebsiteDisplaySettings;
use App\Entity\WebsitePublication;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class WebsiteDisplaySettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('articlesPerPage', IntegerType::class, [
                'label' => 'Artikel pro Seite', 
                'attr' => ['min' => 1, 'max' => 100, 'class' => 'form-control']
                ]
            )
            ->add('eventsPerPage', IntegerType::class, [
                'label' => 'Veranstaltungen pro Seite', 
                'attr' => ['min' => 1, 'max' => 100, 'class' => 'form-control'],
                ]
            )
            ->add('clubPage', EntityType::class, [
                'class' => WebsitePublication::class,
                'label' => 'Zusätzlicher Inhalt für Unser Verein',
                'help' => 'Nur veröffentlichte und fällige Seiten werden auf der Vereinsseite angezeigt.',
                'required' => false,
                'placeholder' => 'Keine zusätzliche Seite',
                'choice_label' => 'title',
                'query_builder' => fn (EntityRepository $repository) => $repository->createQueryBuilder('page')
                    ->where('page.club = :club AND page.kind = :kind')
                    ->setParameter('club', $options['data']->getClub())
                    ->setParameter('kind', 'page')
                    ->orderBy('page.title', 'ASC')->addOrderBy('page.id', 'ASC'),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => WebsiteDisplaySettings::class]);
    }
}

