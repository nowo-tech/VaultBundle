<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\ClientApi;

use LogicException;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientSharedContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;

use function in_array;

/**
 * 2.11.0: the ports of {@see ClientApiHost}, with a context policy that gets the context of the request and keeps none of
 * its own. The answer without a context must never be asked.
 */
final class ContextClientApiHost extends ClientApiHost implements VaultClientSharedContextPolicyInterface
{
    /** @var list<array{0: string, 1: string}> [owner user id, context key] of every question */
    public array $sharedQuestions = [];

    public function mayOpenSharedFromInContext(VaultClientPrincipal $principal, string $ownerUserId, string $contextKey): bool
    {
        ++$this->colleagueQuestions;
        $this->sharedQuestions[] = [$ownerUserId, $contextKey];

        return in_array($ownerUserId, $this->colleagues[$contextKey] ?? [], true);
    }

    public function mayOpenSharedFrom(VaultClientPrincipal $principal, string $ownerUserId): bool
    {
        throw new LogicException('A policy that knows the context is never asked without it.');
    }
}
