<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\TimeTrack;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientFamilyTokenAuthenticator;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientRecentCheckInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientTokenRevokerInterface;
use Nowo\VaultBundle\ClientApi\Model\VaultClientContext;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRecentCheck;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRequest;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\ClientApi\VaultClientCheckSecret;
use SensitiveParameter;

use function array_map;
use function in_array;

/**
 * The vault's side of an application that uses both bundles: it says what belongs to an organization, and leaves the
 * question whether the module is open to TimeTrackBundle ({@see TimeTrackModules}).
 */
final class TimeTrackHost implements VaultClientContextPolicyInterface, VaultClientRecentCheckInterface, VaultClientTokenRevokerInterface
{
    private const ORGANIZATIONS = TimeTrackModules::ORGANIZATIONS;

    /** @var array<string, VaultClientRecentCheck> hash => proof */
    private array $proofs = [];

    public function __construct(private readonly ClientFamilyTokenAuthenticator $tokens)
    {
    }

    public function contextsFor(VaultClientPrincipal $principal): array
    {
        return array_map(static fn (string $key): VaultClientContext => new VaultClientContext($key, $key), self::ORGANIZATIONS);
    }

    public function vaultsIn(VaultClientPrincipal $principal, string $contextKey): ?VaultClientVaults
    {
        return in_array($contextKey, self::ORGANIZATIONS, true) ? new VaultClientVaults(true, true, [], [VaultClientVaults::FEATURE_REVEAL]) : null;
    }

    public function mayOpenSharedFrom(VaultClientPrincipal $principal, string $ownerUserId): bool
    {
        return true;
    }

    public function verify(VaultClientPrincipal $principal, #[SensitiveParameter] string $checkSecret): ?VaultClientRecentCheck
    {
        return $this->proofs[VaultClientCheckSecret::hashOf($checkSecret)] ?? null;
    }

    public function revoke(?VaultClientPrincipal $principal, #[SensitiveParameter] string $bearerToken, VaultClientRequest $request): void
    {
        $this->tokens->revoke('vault', 'Bearer ' . $bearerToken, $request->clientIp);
    }

    public function prove(string $userId, string $tokenId): string
    {
        $secret                        = VaultClientCheckSecret::generate();
        $this->proofs[$secret->hash()] = new VaultClientRecentCheck($userId, $tokenId, new DateTimeImmutable(), 'password');

        return $secret->value();
    }
}
