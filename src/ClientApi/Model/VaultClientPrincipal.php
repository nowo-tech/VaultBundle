<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Model;

use InvalidArgumentException;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;

use function in_array;

/**
 * The person and the session behind a client token (2.10.0). Ids only: never put the token in it.
 */
final readonly class VaultClientPrincipal
{
    /** @var list<string> */
    public array $scopes;

    /**
     * @param string $userId the person's id in the vault; the vault looks the person up again
     * @param string $publicId an id the client may see, `user.id` of `/me`
     * @param string $tokenId id of the session: not secret, and another one after a new sign-in
     * @param string $channel short name of the kind of client, e.g. `desktop` (not `web` or `extension`)
     * @param list<string> $scopes `vault:read`, `vault:reveal`, `vault:write`; others are ignored
     * @param string|null $deviceKeyId null; for a later release
     * @param string|null $family 2.11.0: the token family of the session in your token service (e.g. `vault`), for the
     *                            events of the call; null when your resolver does not know it. The characters of a channel
     *
     * @throws InvalidArgumentException for an invalid value; the message names the member and never quotes the value
     */
    public function __construct(
        public string $userId,
        public string $publicId,
        public string $tokenId,
        public string $channel,
        array $scopes,
        public ?string $deviceKeyId = null,
        public ?string $family = null,
    ) {
        // The same rules as the origin that every event of the call carries.
        new VaultClientOrigin($channel, $tokenId, $userId, $publicId, $family);
        $this->scopes = $scopes;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
