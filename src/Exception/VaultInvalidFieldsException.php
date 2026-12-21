<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Exception;

use InvalidArgumentException;
use Nowo\VaultBundle\Support\VaultPasswordRules;

/**
 * Fields of a client call were refused (2.9.0): names and codes only, never a value. The message is fixed and does not
 * quote the names either (a caller may have put a value where a name belongs). Nothing was saved.
 */
final class VaultInvalidFieldsException extends InvalidArgumentException
{
    /** The item type has no such field (attachment names included). */
    public const UNKNOWN = 'unknown';

    /** An empty string: null clears a field. */
    public const EMPTY = 'empty';

    /** The wrong type, not UTF-8, blank or too long. */
    public const INVALID = 'invalid';

    /** Password policy of the owner. */
    public const MIN_LENGTH  = VaultPasswordRules::MIN_LENGTH;
    public const MIN_CLASSES = VaultPasswordRules::MIN_CLASSES;

    /**
     * @param array<array-key, list<string>> $fields field name => codes
     */
    public function __construct(private readonly array $fields)
    {
        parent::__construct('Invalid vault fields.');
    }

    /**
     * Field name => codes (the constants of this class). A name that is a decimal number is an integer key (PHP).
     *
     * @return array<array-key, list<string>>
     */
    public function getFields(): array
    {
        return $this->fields;
    }
}
