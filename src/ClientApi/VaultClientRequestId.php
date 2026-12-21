<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use Symfony\Component\HttpFoundation\Request;

use function bin2hex;
use function is_string;
use function preg_match;
use function random_bytes;

/**
 * The request id of a client API request (2.10.0): the `X-Request-Id` the client sent when it is 8 to 128 characters of
 * `[A-Za-z0-9._-]`, otherwise a random one. Kept in the request attributes only.
 *
 * @internal
 */
final class VaultClientRequestId
{
    public const HEADER = 'X-Request-Id';

    private const ATTRIBUTE = '_nowo_vault_client_request_id';

    private const PATTERN = '/^[A-Za-z0-9._-]{8,128}$/D';

    public static function of(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($id)) {
            return $id;
        }

        $sent = $request->headers->get(self::HEADER);
        $id   = is_string($sent) && preg_match(self::PATTERN, $sent) === 1 ? $sent : bin2hex(random_bytes(16));
        $request->attributes->set(self::ATTRIBUTE, $id);

        return $id;
    }
}
