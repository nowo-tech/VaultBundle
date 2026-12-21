<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Support;

use Nowo\VaultBundle\Dto\VaultPasswordPolicy;
use SensitiveParameter;

use function mb_strlen;
use function preg_match;

/**
 * The rules of a {@see VaultPasswordPolicy} for a typed login password (2.9.0): one place for the item form and the
 * client calls. Stateless.
 *
 * @internal
 */
final class VaultPasswordRules
{
    public const MIN_LENGTH  = 'min_length';
    public const MIN_CLASSES = 'min_classes';

    /**
     * Codes of the rules the password does not meet: length and character classes (lowercase, uppercase, digit, symbol).
     *
     * @return list<string>
     */
    public static function missing(#[SensitiveParameter] string $password, VaultPasswordPolicy $policy): array
    {
        $missing = [];
        if (mb_strlen($password) < $policy->minLength) {
            $missing[] = self::MIN_LENGTH;
        }
        $classes = 0;
        foreach (['/\p{Ll}/u', '/\p{Lu}/u', '/\d/', '/[^\p{L}\d]/u'] as $pattern) {
            $classes += preg_match($pattern, $password) === 1 ? 1 : 0;
        }
        if ($classes < $policy->minClasses) {
            $missing[] = self::MIN_CLASSES;
        }

        return $missing;
    }
}
