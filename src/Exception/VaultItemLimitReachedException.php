<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Exception;

use RuntimeException;

/**
 * A person opened too many different items through API clients (2.10.0, `client_api.item_limits`). Nothing was opened.
 */
final class VaultItemLimitReachedException extends RuntimeException
{
    /**
     * @param string $kind what was counted: `read`
     * @param string $window the full window: `hour` or `day`
     * @param int $retryAfter seconds until one more item can be opened
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $window,
        public readonly int $retryAfter,
    ) {
        parent::__construct('Too many vault items: ' . $kind . ', ' . $window . '.');
    }
}
