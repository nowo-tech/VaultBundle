<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App;

/**
 * The scope mounts kernel with the default `security.deny_status` (403): a refused mount mapping and a non-member must
 * look the same (ZKK-L1).
 */
final class ScopeMountsDeny403Kernel extends ScopeMountsKernel
{
    protected function denyStatus(): int
    {
        return 403;
    }
}
