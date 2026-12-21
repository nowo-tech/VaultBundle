<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Event;

use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * CLIENT_LIMIT_REACHED (2.10.0): a person asked for one item too many through API clients (`client_api.item_limits`). Sent
 * for every refused request, so tell the person once per window. A listener that throws is logged and changes nothing.
 */
final class VaultClientLimitReachedEvent extends Event
{
    public function __construct(
        private readonly string $userId,
        private readonly string $kind,
        private readonly string $window,
        private readonly int $limit,
        private readonly int $retryAfter,
        private readonly ?VaultClientOrigin $clientOrigin = null,
    ) {
    }

    /**
     * Whose limit it is.
     */
    public function getUserId(): string
    {
        return $this->userId;
    }

    /**
     * What was counted: `read`.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * The full window: `hour` or `day`.
     */
    public function getWindow(): string
    {
        return $this->window;
    }

    /**
     * The configured number of different items in that window.
     */
    public function getLimit(): int
    {
        return $this->limit;
    }

    /**
     * Seconds until one more item can be opened.
     */
    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    /**
     * Where the call comes from.
     */
    public function getClientOrigin(): ?VaultClientOrigin
    {
        return $this->clientOrigin;
    }
}
