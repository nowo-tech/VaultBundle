<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Exception\VaultInvalidFieldsException;
use SensitiveParameter;

use function in_array;
use function is_array;
use function is_string;
use function mb_check_encoding;
use function mb_strlen;
use function str_contains;
use function trim;

/**
 * Checks what an API client sent before the vault uses it (2.9.0). A refusal names the fields and codes, never a value;
 * text that a database would refuse (not UTF-8, a NUL byte) stops here, because a driver error may quote it. Stateless.
 *
 * @internal
 */
final class VaultClientInput
{
    /** The payload field that holds a list of strings; every other one is a string. */
    private const LIST_FIELD = 'websites';

    /**
     * The payload fields of a new item: an empty value means "not filled" and is left out.
     *
     * @param array<array-key, mixed> $fields
     *
     * @throws VaultInvalidFieldsException
     *
     * @return array<string, list<string>|string>
     */
    public static function newFields(VaultItemType $type, #[SensitiveParameter] array $fields): array
    {
        $sent = [];
        foreach ($fields as $name => $value) {
            if (!in_array($value, [null, '', []], true) || !self::isField($type, (string) $name)) {
                $sent[$name] = $value;
            }
        }

        return self::changes($type, $sent);
    }

    /**
     * The payload fields of a partial change: null clears a field, an empty value is refused.
     *
     * @param array<array-key, mixed> $fields
     *
     * @throws VaultInvalidFieldsException
     *
     * @return array<string, list<string>|string>
     */
    public static function changes(VaultItemType $type, #[SensitiveParameter] array $fields): array
    {
        $changes = [];
        $refused = [];
        foreach ($fields as $key => $value) {
            $name = (string) $key;
            if (!self::isField($type, $name)) {
                $refused[$name] = [VaultInvalidFieldsException::UNKNOWN];

                continue;
            }
            if ($value === null) {
                $changes[$name] = $name === self::LIST_FIELD ? [] : '';

                continue;
            }

            $code = $name === self::LIST_FIELD ? self::listError($value) : self::stringError($value);
            if ($code !== null) {
                $refused[$name] = [$code];

                continue;
            }
            /* @var list<string>|string $value */
            $changes[$name] = $value;
        }
        if ($refused !== []) {
            throw new VaultInvalidFieldsException($refused);
        }

        return $changes;
    }

    /**
     * @throws VaultInvalidFieldsException when the text is blank, too long or not valid text
     */
    public static function text(string $field, #[SensitiveParameter] string $value, int $max): string
    {
        if (self::stringError($value) !== null || trim($value) === '' || mb_strlen($value, 'UTF-8') > $max) {
            throw new VaultInvalidFieldsException([$field => [VaultInvalidFieldsException::INVALID]]);
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $names
     *
     * @throws VaultInvalidFieldsException when a name is not valid text
     *
     * @return list<string>
     */
    public static function tags(#[SensitiveParameter] array $names): array
    {
        $tags = [];
        foreach ($names as $name) {
            if (!is_string($name) || !self::isText($name)) {
                throw new VaultInvalidFieldsException(['tags' => [VaultInvalidFieldsException::INVALID]]);
            }
            $tags[] = $name;
        }

        return $tags;
    }

    private static function isField(VaultItemType $type, string $name): bool
    {
        return in_array($name, VaultItemFormData::payloadFields($type), true);
    }

    private static function listError(#[SensitiveParameter] mixed $value): ?string
    {
        if (!is_array($value)) {
            return $value === '' ? VaultInvalidFieldsException::EMPTY : VaultInvalidFieldsException::INVALID;
        }
        if ($value === []) {
            return VaultInvalidFieldsException::EMPTY;
        }

        $position = 0;
        foreach ($value as $key => $entry) {
            // A map is not a list.
            $error = $key === $position++ ? self::stringError($entry) : VaultInvalidFieldsException::INVALID;
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function stringError(#[SensitiveParameter] mixed $value): ?string
    {
        if ($value === '') {
            return VaultInvalidFieldsException::EMPTY;
        }

        return is_string($value) && self::isText($value) ? null : VaultInvalidFieldsException::INVALID;
    }

    private static function isText(#[SensitiveParameter] string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0");
    }
}
