<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Model;

/**
 * What a resolver may need to know about the request (2.10.0): the route, the address for its own limits, and the context
 * header as it was sent (null when it was not). Nothing secret.
 */
final readonly class VaultClientRequest
{
    /**
     * @param string $path the path as the router reads it: percent-decoded once
     */
    public function __construct(
        public string $method,
        public string $path,
        public ?string $clientIp,
        public ?string $contextHeader,
        public string $requestId,
    ) {
    }
}
