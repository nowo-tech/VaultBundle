<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\TimeTrack\Documented;

/**
 * The service of the application that the documented example uses: a public id for a user id.
 */
final class PublicIds
{
    public function of(string $userId): string
    {
        return 'public-' . $userId;
    }
}
