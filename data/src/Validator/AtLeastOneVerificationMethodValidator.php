<?php

namespace App\Validator;

use App\Entity\Document;
use App\Entity\User;
use App\Repository\DocumentRepository;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class AtLeastOneVerificationMethodValidator extends ConstraintValidator
{
    public function __construct(
        private readonly DocumentRepository $documentRepository,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AtLeastOneVerificationMethod) {
            throw new UnexpectedTypeException($constraint, AtLeastOneVerificationMethod::class);
        }

        if (!$value instanceof User) {
            return;
        }

        $profile = $value->getProfile();
        if ($profile === null) {
            return;
        }

        // Мягкая валидация: не блокируем первое сохранение профиля
        // (когда ФИО ещё не заполнено — дизайнер только начинает)
        if ($profile->getFullName() === null) {
            return;
        }

        // 1. Сайты
        if (count($profile->getSites()) > 0) {
            return;
        }

        // 2. Соцсети
        if (count($profile->getSocialMedias()) > 0) {
            return;
        }

        // 3. Диплом
        $diploma = $this->documentRepository->findOneByUserAndName($value, Document::NAME_DIPLOMA);
        if ($diploma !== null && count($diploma->getFiles()) > 0) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->atPath('diploma') // привязываем ошибку к полю diploma в форме
            ->addViolation();
    }
}