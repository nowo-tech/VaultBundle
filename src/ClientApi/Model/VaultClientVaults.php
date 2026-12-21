<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Model;

use InvalidArgumentException;
use Nowo\VaultBundle\ValueObject\VaultOwner;

use function array_key_exists;
use function in_array;

/**
 * The vaults and features of one context (2.10.0). Everything not named here is closed.
 */
final readonly class VaultClientVaults
{
    /** Key of the person's own vault. */
    public const PERSONAL = 'personal';

    /** Key of the list of items other people shared from their own vaults. */
    public const SHARED = 'shared';

    /** Feature: showing and copying values. */
    public const FEATURE_REVEAL = 'reveal';

    /**
     * @param bool $personal the person's own vault belongs to this context
     * @param bool $shared items from other people's own vaults belong to this context
     * @param array<array-key, string> $scopes scope key => label; the vault checks the membership again
     * @param list<string> $features allowed features of this context, e.g. {@see self::FEATURE_REVEAL}
     * @param string $personalLabel the label of the person's own vault, in the person's language
     * @param string $sharedLabel the label of the shared items, in the person's language
     *
     * @throws InvalidArgumentException when a scope key is not valid, or is one of the two reserved keys
     */
    public function __construct(
        public bool $personal = false,
        public bool $shared = false,
        public array $scopes = [],
        public array $features = [],
        public string $personalLabel = 'Personal',
        public string $sharedLabel = 'Shared with me',
    ) {
        foreach ($scopes as $key => $label) {
            if (!VaultOwner::isValidScope((string) $key) || in_array((string) $key, [self::PERSONAL, self::SHARED], true)) {
                throw new InvalidArgumentException('Invalid scope key in the vaults of a client context.');
            }
        }
    }

    public function hasScope(string $scope): bool
    {
        return array_key_exists($scope, $this->scopes);
    }

    public function allows(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }
}
