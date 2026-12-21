<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\ClientApi;

use DateTimeImmutable;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientPrincipalResolverInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientRecentCheckInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientTokenRevokerInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultModuleForbiddenException;
use Nowo\VaultBundle\ClientApi\Model\VaultClientContext;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRecentCheck;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRequest;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\ClientApi\VaultClientCheckSecret;
use RuntimeException;
use SensitiveParameter;

use function array_keys;
use function array_map;
use function in_array;

/**
 * The four client API ports of a test application, in memory.
 */
final class ClientApiHost implements VaultClientContextPolicyInterface, VaultClientPrincipalResolverInterface, VaultClientRecentCheckInterface, VaultClientTokenRevokerInterface
{
    /** @var array<string, VaultClientPrincipal> bearer token => session */
    public array $sessions = [];

    /** @var list<string> bearer tokens of people the vault is closed for */
    public array $closed = [];

    /** @var array<string, VaultClientVaults> context key => its vaults (the same for everybody) */
    public array $contexts = [];

    /** @var array<string, list<string>> context key => user ids whose personal items may be opened there */
    public array $colleagues = [];

    /** @var array<string, VaultClientRecentCheck> hash of the check secret => proof */
    public array $proofs = [];

    /** @var list<VaultClientRequest> */
    public array $asked = [];

    /** @var list<string> */
    public array $revoked = [];

    public int $colleagueQuestions = 0;

    public bool $closedWithPrincipal = true;

    public bool $checksFail = false;

    private string $context = '';

    public function resolve(#[SensitiveParameter] string $bearerToken, VaultClientRequest $request): ?VaultClientPrincipal
    {
        $this->asked[] = $request;
        $session       = $this->sessions[$bearerToken] ?? null;
        if (in_array($bearerToken, $this->closed, true)) {
            throw new VaultModuleForbiddenException($this->closedWithPrincipal ? $session : null);
        }

        return $session;
    }

    public function contextsFor(VaultClientPrincipal $principal): array
    {
        return array_map(static fn (string $key): VaultClientContext => new VaultClientContext($key, 'Label of ' . $key), array_keys($this->contexts));
    }

    public function vaultsIn(VaultClientPrincipal $principal, string $contextKey): ?VaultClientVaults
    {
        $this->context = $contextKey;

        return $this->contexts[$contextKey] ?? null;
    }

    public function mayOpenSharedFrom(VaultClientPrincipal $principal, string $ownerUserId): bool
    {
        ++$this->colleagueQuestions;

        return in_array($ownerUserId, $this->colleagues[$this->context] ?? [], true);
    }

    public function verify(VaultClientPrincipal $principal, #[SensitiveParameter] string $checkSecret): ?VaultClientRecentCheck
    {
        if ($this->checksFail) {
            throw new RuntimeException('Store down for ' . $checkSecret);
        }

        return $this->proofs[VaultClientCheckSecret::hashOf($checkSecret)] ?? null;
    }

    public function revoke(?VaultClientPrincipal $principal, #[SensitiveParameter] string $bearerToken, VaultClientRequest $request): void
    {
        // The session is found by the token, as a real application does.
        $this->revoked[] = $principal instanceof VaultClientPrincipal ? $principal->tokenId : 'nobody known: ' . ($this->sessions[$bearerToken]->tokenId ?? 'no session');
        unset($this->sessions[$bearerToken]);
    }

    /**
     * Stores a proof and returns the secret the client gets.
     */
    public function prove(string $userId, string $tokenId, DateTimeImmutable $at): string
    {
        $secret                        = VaultClientCheckSecret::generate();
        $this->proofs[$secret->hash()] = new VaultClientRecentCheck($userId, $tokenId, $at, 'password');

        return $secret->value();
    }
}
