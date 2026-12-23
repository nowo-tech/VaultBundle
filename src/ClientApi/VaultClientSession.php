<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use ArrayObject;
use LogicException;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Nowo\VaultBundle\ValueObject\VaultUserRef;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * One checked request of the client API (2.10.0): built by {@see VaultClientApiGuard} per request, never kept.
 *
 * @internal
 */
final readonly class VaultClientSession
{
    /** @var ArrayObject<string, bool> the application's answers about colleagues, for this request only */
    public ArrayObject $colleagues;

    /**
     * @param string $route short name of the API route
     * @param VaultClientVaults|null $vaults the vaults of the context; null when the request named none (`/me`, `/logout`)
     */
    public function __construct(
        public VaultClientPrincipal $principal,
        public string $route,
        public string $requestId,
        public ?UserInterface $user = null,
        public ?string $contextKey = null,
        public ?VaultClientVaults $vaults = null,
    ) {
        $this->colleagues = new ArrayObject();
    }

    /**
     * Null until the context is known: without one there is no origin.
     */
    public function origin(): ?VaultClientOrigin
    {
        return $this->contextKey === null
            ? null
            : new VaultClientOrigin($this->principal->channel, $this->principal->tokenId, $this->contextKey, $this->requestId, $this->principal->family);
    }

    public function call(): VaultClientCall
    {
        return new VaultClientCall(VaultUserRef::ofId($this->principal->userId), $this->origin() ?? throw new LogicException('A vault client call needs a context.'));
    }

    public function user(): UserInterface
    {
        return $this->user ?? throw new LogicException('A vault client call needs a person.');
    }

    public function vaults(): VaultClientVaults
    {
        return $this->vaults ?? new VaultClientVaults();
    }
}
