<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function explode;
use function get_object_vars;
use function is_string;
use function json_decode;
use function preg_match;
use function stream_get_contents;
use function strlen;
use function strtolower;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Reads what a client sent (2.10.0): one small JSON object, or the query string, with known member names only. A refusal
 * names members and never quotes a value. Stateless.
 *
 * @internal
 */
final class VaultClientBody
{
    /** Bytes of a body: the routes of this release need two short words. */
    private const MAX_BYTES = 4096;

    /** A member name that may be quoted in the answer. */
    private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,31}$/D';

    /**
     * The members of the JSON body; an empty body is an object without members.
     *
     * @param list<string> $allowed
     *
     * @throws VaultClientApiException
     *
     * @return array<string, mixed>
     */
    public static function read(Request $request, array $allowed): array
    {
        $raw = (string) stream_get_contents($request->getContent(true), self::MAX_BYTES + 1);
        if (strlen($raw) > self::MAX_BYTES) {
            throw new VaultClientApiException(413, 'payload_too_large');
        }
        if ($raw === '') {
            return [];
        }
        if (strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0])) !== 'application/json') {
            throw new VaultClientApiException(415, 'unsupported_media_type');
        }

        try {
            $body = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // Without the previous exception: the body is in its trace.
            throw new VaultClientApiException(400, 'invalid_json');
        }
        if (!$body instanceof stdClass) {
            throw new VaultClientApiException(400, 'invalid_json');
        }

        return self::known(get_object_vars($body), $allowed);
    }

    /**
     * The query parameters: strings only.
     *
     * @param list<string> $allowed
     *
     * @throws VaultClientApiException
     *
     * @return array<string, string>
     */
    public static function query(Request $request, array $allowed): array
    {
        $values = [];
        foreach (self::known($request->query->all(), $allowed) as $name => $value) {
            if (!is_string($value)) {
                throw VaultClientApiException::invalid('validation_failed', [$name]);
            }
            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * @param array<array-key, mixed> $members
     * @param list<string> $allowed
     *
     * @return array<string, mixed>
     */
    private static function known(array $members, array $allowed): array
    {
        $unknown = array_diff(array_map(strval(...), array_keys($members)), $allowed);
        if ($unknown !== []) {
            throw VaultClientApiException::invalid('unknown_field', array_values(array_filter($unknown, static fn (string $name): bool => preg_match(self::NAME_PATTERN, $name) === 1)));
        }

        /* @var array<string, mixed> $members */
        return $members;
    }
}
