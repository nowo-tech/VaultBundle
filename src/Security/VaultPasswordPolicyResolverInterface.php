<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Security;

use Nowo\VaultBundle\Dto\VaultPasswordPolicy;
use Nowo\VaultBundle\ValueObject\VaultOwner;

/**
 * Password policy per owner (1.16.0, `health.policy_resolver`): e.g. per organization. Null has two meanings, see
 * {@see forOwner()}.
 */
interface VaultPasswordPolicyResolverInterface
{
    /**
     * The policy of the owner, or null. For null the health report uses the default `health.policy`, but a save (the item
     * form and, since 2.9.0, the client services) applies **no** rule: to enforce the default on save, return it.
     */
    public function forOwner(VaultOwner $owner): ?VaultPasswordPolicy;
}
