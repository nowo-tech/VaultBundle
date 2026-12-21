<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Validator;

use Nowo\VaultBundle\Support\VaultPasswordRules;
use SensitiveParameter;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

use function implode;
use function is_string;

/**
 * Validates {@see VaultPasswordPolicyConstraint} with the rules of {@see VaultPasswordRules}.
 */
final class VaultPasswordPolicyConstraintValidator extends ConstraintValidator
{
    /**
     * Adds one violation listing the missing rule codes (`min_length`, `min_classes`).
     */
    public function validate(#[SensitiveParameter] mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof VaultPasswordPolicyConstraint) {
            throw new UnexpectedTypeException($constraint, VaultPasswordPolicyConstraint::class);
        }

        if (!is_string($value) || $value === '') {
            return;
        }

        $missing = VaultPasswordRules::missing($value, $constraint->policy);
        if ($missing !== []) {
            $this->context->buildViolation($constraint->message)
                ->setTranslationDomain('NowoVaultBundle')
                ->setParameter('%rules%', implode(', ', $missing))
                ->setParameter('%min_length%', (string) $constraint->policy->minLength)
                ->setParameter('%min_classes%', (string) $constraint->policy->minClasses)
                ->setInvalidValue('')
                ->addViolation();
        }
    }
}
