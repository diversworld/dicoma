<?php

declare(strict_types=1);
namespace App\Form;

use App\Entity\ClubEvent;
use App\Entity\Club;
use App\Entity\Member;
use App\Entity\Courses;
use App\Entity\Tournament;
use App\Entity\Sport;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\{CheckboxType, ChoiceType, DateTimeType, DateType, IntegerType, MoneyType, TextareaType, TextType};
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class ClubEventType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, [
            'label' => 'Titel'])
            ->add('eventType', ChoiceType::class, [
                'label' => 'Kategorie',
                'choices' => [
                    'Vereinsveranstaltung' => 'event',
                    'Kurs' => 'course',
                    'Turnier' => 'tournament',
                    'Tauchgang' => 'dive',
                    'Ausfahrt' => 'trip',
                    'Sonstige Veranstaltung' => 'other',
                ],
            ])
            ->add('division', EntityType::class, [
                'class' => Sport::class, 'label' => 'Sparte', 'required' => false,
                'query_builder' => static fn (EntityRepository $repository) => self::divisionQuery($repository, $builder->getData()->getClub()),
            ])
            ->add('responsible', EntityType::class, [
                'class' => Member::class, 'label' => 'Verantwortliche Person', 'required' => false,
                'choice_label' => 'fullName',
                'query_builder' => static fn (EntityRepository $repository) => self::responsibleQuery($repository, $builder->getData()->getClub()),
            ])
            ->add('course', EntityType::class, [
                'class' => Courses::class, 'label' => 'Kurs dieses Ereignisses', 'required' => false,
                'placeholder' => 'Kein Kurs',
                'query_builder' => static fn (EntityRepository $repository) => self::courseQuery($repository, $builder->getData()->getClub()),
            ])
            ->add('tournament', EntityType::class, [
                'class' => Tournament::class, 'label' => 'Turnier dieses Ereignisses', 'required' => false,
                'placeholder' => 'Kein Turnier',
                'query_builder' => static fn (EntityRepository $repository) => self::tournamentQuery($repository, $builder->getData()->getClub()),
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Beschreibung'])
            ->add('pricing', ChoiceType::class, [
                'label' => 'Veranstaltungsart', 
                'choices' => [
                    'Kostenfrei, nur aktive Mitglieder' => 'members_free',
                    'Kostenpflichtig, Mitglieder und Gäste' => 'paid',
                    ]
                ]
            )
            ->add('memberFeeCents', MoneyType::class, [
                'label' => 'Mitgliederpreis', 
                'attr' => ['class' => 'form-control'],
                'divisor' => 100, 
                'currency' => 'EUR'
                ]
            )
            ->add('guestFeeCents', MoneyType::class, [
                'label' => 'Gästepreis', 
                'attr' => ['class' => 'form-control'],
                'divisor' => 100, 
                'currency' => 'EUR'
                ]
            )
            ->add('startsAt', DateTimeType::class, [
                'label' => 'Beginn', 
                'attr' => ['class' => 'form-control'],
                'widget' => 'single_text', 
                'input' => 'datetime_immutable'
                ]
            )
            ->add('endsAt', DateTimeType::class, [
                'label' => 'Ende', 
                'attr' => ['class' => 'form-control'],
                'widget' => 'single_text', 
                'input' => 'datetime_immutable'
                ]
            )
            ->add('deadline', DateTimeType::class, [
                'label' => 'Anmeldefrist', 
                'attr' => ['class' => 'form-control'],
                'widget' => 'single_text', 
                'input' => 'datetime_immutable', 
                'required' => false
                ]
            )
            ->add('location', TextType::class, [
                'label' => 'Ort',
                'attr' => ['class' => 'form-control'],
                ]
            )
            ->add('capacity', IntegerType::class, [
                'label' => 'Teilnehmerplätze (leer = unbegrenzt)', 
                'required' => false,
                'attr' => ['class' => 'form-control'],
                ]
            )
            ->add('recurrence', ChoiceType::class, [
                'label' => 'Wiederholung',
                'required' => false,
                'choices' => ['Keine' => null, 'Wöchentlich' => 'weekly', 'Monatlich' => 'monthly'],
                'placeholder' => false,
            ])
            ->add('recurrenceUntil', DateType::class, [
                'label' => 'Wiederholen bis einschließlich',
                'widget' => 'single_text', 'input' => 'datetime_immutable', 'required' => false,
            ])
            ->add('published', CheckboxType::class, [
                'label' => 'Veröffentlichen', 
                'label_attr' => ['class' => 'checkbox-switch'],
                'required' => false
                ]
            )
            ->add('registrationEnabled', CheckboxType::class, [
                'label' => 'Anmeldungen für diese Veranstaltung aktivieren',
                'required' => false,
            ]);
        if (!$options['image_locked']) {
            $builder->add('image', MediaImageType::class, ['club' => $builder->getData()->getClub()]);
        }
        $builder
            ->add('imageWidth', ChoiceType::class, [
                'label' => 'Bildbreite',
                'choices' => ['Klein – 25 %' => 'small', 'Mittel – 40 %' => 'medium', 'Groß – 65 %' => 'large', 'Volle Breite' => 'full'],
                'help' => 'Auf kleinen Bildschirmen wird das Bild automatisch auf volle Breite angepasst.',
            ])
            ->add('imagePosition', ChoiceType::class, [
                'label' => 'Bildposition in der Detailansicht',
                'choices' => ['Über dem Text' => 'top', 'Links neben dem Text' => 'left', 'Rechts neben dem Text' => 'right', 'Unter dem Text' => 'bottom'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void { 
        $resolver->setDefaults(['data_class' => ClubEvent::class, 'image_locked' => false]);
        $resolver->setAllowedTypes('image_locked', 'bool');
    }

    public static function divisionQuery(EntityRepository $repository, Club $club): QueryBuilder
    {
        return $repository->createQueryBuilder('s')->where('s.club = :club AND s.active = true')
            ->setParameter('club', $club)->orderBy('s.name', 'ASC');
    }

    public static function responsibleQuery(EntityRepository $repository, Club $club): QueryBuilder
    {
        return $repository->createQueryBuilder('m')->where('m.club = :club AND m.membershipStatus = :active AND m.archivedAt IS NULL')
            ->setParameter('club', $club)->setParameter('active', 'active');
    }

    public static function courseQuery(EntityRepository $repository, Club $club): QueryBuilder
    {
        return $repository->createQueryBuilder('course')->where('course.club = :club AND course.status NOT IN (:hidden)')
            ->setParameter('club', $club)->setParameter('hidden', ['draft', 'cancelled']);
    }

    public static function tournamentQuery(EntityRepository $repository, Club $club): QueryBuilder
    {
        return $repository->createQueryBuilder('tournament')->where('tournament.club = :club')->setParameter('club', $club);
    }
}
