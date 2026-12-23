<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ValueObject;

use InvalidArgumentException;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;

use function in_array;
use function mb_check_encoding;
use function mb_strlen;
use function preg_match;

/**
 * Where a call made for an API client comes from (2.9.0): carried by every event the call causes, so a host listener
 * decides with the context of the call and never with the one open in a web page. Null on an event means the web, the
 * browser extension, a command or host code.
 *
 * Ids only: `tokenId` is the id of the token, **never** the token itself.
 */
final readonly class VaultClientOrigin
{
    /** Longest token id, context key and request id. */
    public const MAX_LENGTH = 128;

    /** Pattern of a channel; `web` and `extension` are refused (the vault uses them itself). */
    public const CHANNEL_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/D';

    /**
     * @param string $channel short name of the kind of client, e.g. `desktop`
     * @param string $tokenId id of the token the client used, never the token
     * @param string $contextKey the host's key of the context the call is for
     * @param string $requestId id of the request, for the host's logs
     * @param string|null $family 2.11.0: the host's token family of the session (e.g. `vault`), from
     *                            {@see VaultClientPrincipal::$family}; null when unknown
     *
     * @throws InvalidArgumentException for an invalid value; the message names the member and never quotes the value
     */
    public function __construct(
        public string $channel,
        public string $tokenId,
        public string $contextKey,
        public string $requestId,
        public ?string $family = null,
    ) {
        if ($family !== null && preg_match(self::CHANNEL_PATTERN, $family) !== 1) {
            throw new InvalidArgumentException('Invalid vault client origin: family.');
        }

        if (preg_match(self::CHANNEL_PATTERN, $channel) !== 1 || in_array($channel, [VaultItemRevealedEvent::CHANNEL_WEB, VaultItemRevealedEvent::CHANNEL_EXTENSION], true)) {
            throw new InvalidArgumentException('Invalid vault client origin: channel.');
        }

        foreach (['tokenId' => $tokenId, 'contextKey' => $contextKey, 'requestId' => $requestId] as $name => $value) {
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/^\s*$/uD', $value) === 1 || mb_strlen($value, 'UTF-8') > self::MAX_LENGTH || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value) === 1) {
                throw new InvalidArgumentException('Invalid vault client origin: ' . $name . '.');
            }
        }
    }
}
