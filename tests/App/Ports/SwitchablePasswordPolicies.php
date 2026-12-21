<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\Ports;

use Nowo\VaultBundle\Dto\VaultPasswordPolicy;
use Nowo\VaultBundle\Security\VaultPasswordPolicyResolverInterface;
use Nowo\VaultBundle\ValueObject\VaultOwner;

/**
 * Password policy a test sets itself (2.9.0, `_policy` variants); null until then, and the owners it was asked for.
 */
final class SwitchablePasswordPolicies implements VaultPasswordPolicyResolverInterface
{
    public ?VaultPasswordPolicy $policy = null;

    /** @var list<string> */
    public array $askedFor = [];

    public function forOwner(VaultOwner $owner): ?VaultPasswordPolicy
    {
        $this->askedFor[] = $owner->key();

        return $this->policy;
    }
}
