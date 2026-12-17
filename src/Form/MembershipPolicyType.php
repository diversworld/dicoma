<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\MemberDocument;
use App\Entity\MembershipPolicy;
use App\Entity\ContributionClass;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use App\Entity\Club;
use App\Entity\User;

final class MembershipPolicyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $policy = $builder->getData();
        $functionApproval = $policy instanceof MembershipPolicy && $policy->getApprovalRole() === MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS;
        $builder->add('requiredApprovalCount', IntegerType::class, [
            'label' => 'Anzahl erforderlicher Bestätigungen',
            'attr' => ['min' => 1, 'max' => 10],
            'help' => ($functionApproval
                ? 'Aktive Mitglieder mit den Rechten „Mitglieder und Mitgliedschaft: Bearbeiten“ und „Aufnahmeanträge entscheiden: Bearbeiten“ können jeweils einmal bestätigen. '
                : 'Aktive Mitglieder der berechtigten Freigabegruppe können jeweils einmal bestätigen. ')
                .'Die letzte erforderliche Bestätigung startet die Aufnahme. Beim Absenken werden bereits ausreichend bestätigte Anträge sofort aufgenommen; bei einem Konflikt wird die Änderung nicht gespeichert.',
        ]);
        if ($options['quorum_only']) {
            return;
        }
        $approvalChoices = ['Funktionen mit Freigaberecht' => MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS];
        if (!$functionApproval) {
            $approvalChoices += [
                'Vorstand' => User::ROLE_BOARD,
                'Mitgliederverwaltung' => User::ROLE_ADMIN,
                'Superadministration' => User::ROLE_SUPER_ADMIN,
            ];
        }
        $builder
            ->add('applicationsEnabled', CheckboxType::class, [
                'label' => 'Öffentliche Anträge erlauben',
                'label_attr' => ['class' => 'checkbox-switch'],
                'required' => false,
            ])
            ->add('contactEmail', EmailType::class, [
                'label' => 'Kontaktadresse der Verwaltung',
                'attr' => ['class' => 'form-control'],
                'required' => false,
            ])
            ->add('approvalRole', ChoiceType::class, [
                'label' => 'Berechtigte Freigabegruppe',
                'choices' => $approvalChoices,
                'help' => $functionApproval
                    ? 'Aktive Mitglieder benötigen die Rechte „Aufnahmeanträge entscheiden: Bearbeiten“ und „Mitglieder und Mitgliedschaft: Bearbeiten“. Das Freigaberecht kann nur die Superadministration vergeben.'
                    : 'Bei Funktionen ist das Recht „Aufnahmeanträge entscheiden: Bearbeiten“ erforderlich. Bei der bisherigen Gruppe „Mitgliederverwaltung“ dürfen auch Vorstandsmitglieder bestätigen. Für alle Gruppen ist zusätzlich das Bearbeitungsrecht für Mitglieder und Mitgliedschaft erforderlich.',
            ])
            ->add('onboardingContributionClass', EntityType::class, [
                'label' => 'Beitragsart beim Onboarding',
                'class' => ContributionClass::class,
                'required' => false,
                'query_builder' => fn (EntityRepository $repository) => $repository
                    ->createQueryBuilder('contribution')
                    ->andWhere('contribution.active = true')
                    ->andWhere('contribution.club = :club')
                    ->setParameter('club', $options['club'])
                    ->orderBy('contribution.name', 'ASC'),
            ])
            ->add('onboardingIssueAnnualCharge', CheckboxType::class, [
                'label' => 'Jahresbeitrag beim Onboarding automatisch anlegen',
                'label_attr' => ['class' => 'checkbox-switch'],
                'required' => false,
            ])
            ->add('onboardingChargeDue', TextType::class, [
                'label' => 'Fälligkeit der ersten Jahresforderung (MM-TT)',
                'required' => false,
            ])
            ->add('cancellationCutoff', TextType::class, [
                'label' => 'Kündigungsstichtag (MM-TT, z. B. 09-30)',
                'attr' => ['class' => 'form-control'],
                'required' => false,
            ])
            ->add('membershipYearEnd', TextType::class, [
                'label' => 'Mitgliedschaftsjahresende (MM-TT, z. B. 12-31)',
                'attr' => ['class' => 'form-control'],
                'required' => false,
            ])
            ->add('requiredDocuments', ChoiceType::class, [
                'label' => 'Erforderliche Unterlagen',
                'attr' => ['class' => 'form-control'],
                'choices' => MemberDocument::kinds(),
                'multiple' => true,
                'required' => false,
                ]
            )
            ->add('creditorIdentifier', TextType::class, [
                'label' => 'SEPA-Gläubiger-ID',
                'attr' => ['class' => 'form-control'],
                'required' => false,
            ])
            ->add('sepaCreditorName', TextType::class, ['label' => 'SEPA-Gläubigername', 'required' => false])
            ->add('sepaCreditorIban', TextType::class, ['label' => 'SEPA-Gläubiger-IBAN', 'required' => false])
            ->add('sepaCreditorBic', TextType::class, ['label' => 'SEPA-Gläubiger-BIC', 'required' => false])
            ->add('dunningReminderDays', IntegerType::class, ['label' => 'Zahlungserinnerung nach Tagen'])
            ->add('dunningFirstDays', IntegerType::class, ['label' => 'Erste Mahnung nach Tagen'])
            ->add('dunningSecondDays', IntegerType::class, ['label' => 'Zweite Mahnung nach Tagen'])
            ->add('dunningFinalDays', IntegerType::class, ['label' => 'Letzte Mahnung nach Tagen'])
            ->add('dunningReminderTemplate', TextareaType::class, ['label' => 'Vorlage Zahlungserinnerung', 'attr' => ['rows' => 6], 'help' => 'Platzhalter: {{ description }}, {{ amount }}, {{ dueDate }}, {{ invoice }}, {{ stage }}'])
            ->add('dunningFirstTemplate', TextareaType::class, ['label' => 'Vorlage erste Mahnung', 'attr' => ['rows' => 6]])
            ->add('dunningSecondTemplate', TextareaType::class, ['label' => 'Vorlage zweite Mahnung', 'attr' => ['rows' => 6]])
            ->add('dunningFinalTemplate', TextareaType::class, ['label' => 'Vorlage letzte Mahnung', 'attr' => ['rows' => 6]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => MembershipPolicy::class, 'quorum_only' => false]);
        $resolver->setRequired('club');
        $resolver->setAllowedTypes('club', Club::class);
    }
}
