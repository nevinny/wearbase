<?php

declare(strict_types=1);

namespace App\Form\Auth;

use App\Entity\User;
use PixelOpen\CloudflareTurnstileBundle\Type\TurnstileType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

class BrandRegistrationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('brandTitle', TextType::class, [
                'mapped'      => false,
                'label'       => 'Название бренда',
                'attr'        => ['placeholder' => 'BRAND NAME'],
                'constraints' => [
                    new NotBlank(['message' => 'Введите название бренда']),
                    new Length([
                        'min'        => 2,
                        'max'        => 100,
                        'minMessage' => 'Минимум {{ limit }} символа',
                        'maxMessage' => 'Максимум {{ limit }} символов',
                    ]),
                ],
            ])
            ->add('sourceUrl', \Symfony\Component\Form\Extension\Core\Type\UrlType::class, [
                'mapped' => false,
                'required' => false,
                'default_protocol' => 'https',
                'label' => 'Сайт или социальная сеть',
                'constraints' => [
                    new Length(max: 255),
                    new \Symfony\Component\Validator\Constraints\Url(protocols: ['https', 'http'], requireTld: true),
                    new \Symfony\Component\Validator\Constraints\Regex(pattern: '~^https?://[^/@\s]+(?:/|$)~i', message: 'Укажите адрес сайта или профиля без логина и пароля.'),
                ],
            ])
            ->add('firstName', TextType::class, [
                'label'       => 'Ваше имя',
                'attr'        => ['placeholder' => 'Иван'],
                'constraints' => [
                    new NotBlank(['message' => 'Введите имя']),
                    new Length(['max' => 100]),
                ],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Рабочий email',
                'attr'  => ['placeholder' => 'brand@example.com'],
            ])
            ->add('plainPassword', RepeatedType::class, [
                'type'           => PasswordType::class,
                'mapped'         => false,
                'first_options'  => [
                    'label' => 'Пароль',
                    'attr'  => ['autocomplete' => 'new-password'],
                ],
                'second_options' => ['label' => 'Повторите пароль'],
                'constraints'    => [
                    new NotBlank(['message' => 'Введите пароль']),
                    new Length([
                        'min'        => 8,
                        'minMessage' => 'Пароль должен быть не менее {{ limit }} символов',
                    ]),
                ],
            ])
            ->add('agreeTerms', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label'       => false,
                'mapped'      => false,
                'constraints' => [
                    new \Symfony\Component\Validator\Constraints\IsTrue(['message' => 'Необходимо согласие на обработку персональных данных']),
                ],
            ])
            ->add('marketing', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'mapped' => false,
                'required' => false,
                'false_values' => [null, '0', 'false', ''],
            ])
            ->add('turnstile', TurnstileType::class, [
                'label' => false,
            ]);

        // Появляется только когда гард нашёл бренд с таким именем (RegisterController).
        if ($options['confirm_different']) {
            $builder->add('notDuplicate', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label'    => false,
                'mapped'   => false,
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'confirm_different' => false]);
    }
}
