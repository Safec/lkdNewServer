<?php

/** @noinspection PhpUnused */

namespace App\Form\Designer;

use App\Entity\Requisites;
use App\Validator;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

use function Symfony\Component\Translation\t;

class IndividualType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @noinspection DuplicatedCode */
        $builder
            ->add('fullName', options: [
                'required' => true,
                'attr' => [
                    'placeholder' => t('form.full_name.placeholder'),
                ],
            ])
            ->add('phone', options: [
                'required' => true,
                'attr' => [
                    'placeholder' => t('form.phone.placeholder'),
                    'data-mask' => '+{7} (000) 000-00-00',
                    'maxlength' => '',
                ],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Validator\Phone(),
                ],
            ])
            ->add('email', options: [
                'required' => true,
                'attr' => [
                    'placeholder' => t('form.email.placeholder'),
                ],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Email(),
                ],
            ])
            ->add('legalAddress', options: [
                'required' => true,
                'label' => t('form.legal_address.label'),
                'attr' => [
                    'placeholder' => t('form.legal_address.placeholder'),
                ],
            ])
            ->add('save', SubmitType::class, [
                'label' => $options['save_label'] ?? t('Continue'),
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Requisites::class,
            'save_label' => t('Continue'),
        ]);
    }
}