<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use Nowo\VaultBundle\ClientApi\Contract\VaultClientContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Model\VaultClientContext;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultClientDeniedEvent;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Internal\HiddenInput;
use Nowo\VaultBundle\Service\VaultClientItems;
use Nowo\VaultBundle\Service\VaultItemCommandsInterface;
use Nowo\VaultBundle\Service\VaultTagService;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function in_array;
use function is_string;
use function mb_check_encoding;
use function mb_strlen;
use function preg_match;
use function trim;

use const JSON_UNESCAPED_SLASHES;

/**
 * The client API of the vault, version 1 (2.10.0): reading and revealing for native clients with a bearer token. No
 * session, no cookie, no CSRF token. {@see VaultClientApiGuard} checks every request first; refusals leave as
 * {@see VaultClientApiException} and {@see VaultClientApiListener} renders them.
 *
 * Outside the `Controller` namespace on purpose: the listeners of the web pages (user gate, denied status, HTML conflict
 * page) must not touch these routes. Stateless.
 */
final readonly class VaultClientApiController
{
    /** The field name that stands for every field that is not secret. */
    public const DETAILS = 'details';

    public const PAGE_SIZE     = 25;
    public const MAX_PAGE_SIZE = 100;

    /**
     * @param array{hour: int, day: int} $readLimit `client_api.item_limits.read`
     */
    public function __construct(
        private VaultClientApiGuard $guard,
        private VaultClientReader $reader,
        private VaultClientItems $items,
        private VaultClientContextPolicyInterface $contexts,
        private array $readLimit,
        private int $recentCheckMaxAge = 600,
        private int $maxAttachmentBytes = 512_000,
    ) {
    }

    public function me(Request $request): JsonResponse
    {
        $session   = $this->guard->forProfile($request);
        $principal = $session->principal;
        VaultClientBody::query($request, []);

        return self::ok([
            'apiVersion' => '1',
            'user'       => ['id' => $principal->publicId, 'name' => $session->user()->getUserIdentifier()],
            'scopes'     => array_values(array_intersect([VaultClientApiGuard::SCOPE_READ, VaultClientApiGuard::SCOPE_REVEAL, VaultClientApiGuard::SCOPE_WRITE], $principal->scopes)),
            'context'    => $session->contextKey,
            'contexts'   => array_map(static fn (VaultClientContext $context): array => ['key' => $context->key, 'label' => $context->label], $this->contexts->contextsFor($principal)),
            'features'   => ['reveal' => $this->guard->mayReveal($session), 'writes' => false, 'attachments' => false, 'sharing' => false],
            'check'      => ['maxAgeSeconds' => $this->recentCheckMaxAge],
            'limits'     => [
                'titleLength'      => VaultItemCommandsInterface::MAX_TITLE_LENGTH,
                'tagLength'        => VaultTagService::MAX_NAME_LENGTH,
                'attachmentBytes'  => $this->maxAttachmentBytes,
                'pageSize'         => self::MAX_PAGE_SIZE,
                'itemsReadPerHour' => $this->readLimit['hour'],
                'itemsReadPerDay'  => $this->readLimit['day'],
            ],
            'serverLogout' => $this->guard->canRevoke(),
        ]);
    }

    public function vaults(Request $request): JsonResponse
    {
        $session = $this->guard->forReading($request, 'vaults');
        VaultClientBody::query($request, []);

        return self::ok(['vaults' => $this->reader->vaults($session)]);
    }

    public function items(Request $request): JsonResponse
    {
        $session = $this->guard->forReading($request, 'items');
        $query   = VaultClientBody::query($request, ['vault', 'folder', 'tag', 'type', 'q', 'state', 'page', 'pageSize']);
        $type    = isset($query['type']) ? VaultItemType::tryFrom($query['type']) : null;
        $search  = isset($query['q']) ? self::searchText($query['q']) : null;
        $page    = self::number($query['page'] ?? '1', VaultClientReader::MAX_ROWS);
        $size    = self::number($query['pageSize'] ?? (string) self::PAGE_SIZE, self::MAX_PAGE_SIZE);
        if ($page !== null && $size !== null && $page * $size > VaultClientReader::MAX_ROWS) {
            // Said from the numbers alone, before anything is read.
            $page = null;
        }
        $invalid = array_values(array_filter([
            ($query['vault'] ?? '') === '' ? 'vault' : null,
            isset($query['type']) && !$type instanceof VaultItemType ? 'type' : null,
            isset($query['q']) && $search === null ? 'q' : null,
            ($query['state'] ?? 'active') !== 'active' ? 'state' : null,
            $page === null ? 'page' : null,
            $size === null ? 'pageSize' : null,
        ]));
        if ($invalid !== [] || $page === null || $size === null) {
            throw VaultClientApiException::invalid('validation_failed', $invalid);
        }

        try {
            $result = $this->reader->items($session, $query['vault'], $query['folder'] ?? null, $query['tag'] ?? null, $type, $search, $page, $size);
        } catch (VaultAccessDeniedException) {
            $this->guard->refuse($session, 404, 'not_found', null, self::idOrNull($query['folder'] ?? $query['tag'] ?? ''));
        }

        return self::ok(['items' => $result['items'], 'page' => $page, 'pageSize' => $size, 'hasMore' => $result['hasMore']]);
    }

    public function item(Request $request, string $id): JsonResponse
    {
        $session = $this->guard->forReading($request, 'item');
        VaultClientBody::query($request, []);
        try {
            return self::ok(['item' => $this->reader->item($session, $id, $this->guard->mayReveal($session))]);
        } catch (VaultAccessDeniedException) {
            $this->guard->refuse($session, 404, 'not_found', null, self::idOrNull($id));
        } catch (VaultDecryptionFailedException) {
            $this->guard->refuse($session, 503, 'unavailable', VaultClientDeniedEvent::DECRYPTION_FAILED, self::idOrNull($id));
        }
    }

    public function folders(Request $request): JsonResponse
    {
        $session = $this->guard->forReading($request, 'folders');
        $vault   = self::vaultOnly($request);
        try {
            return self::ok(['folders' => $this->reader->folders($session, $vault)]);
        } catch (VaultAccessDeniedException) {
            $this->guard->refuse($session, 404, 'not_found');
        }
    }

    public function tags(Request $request): JsonResponse
    {
        $session = $this->guard->forReading($request, 'tags');
        $vault   = self::vaultOnly($request);
        try {
            return self::ok(['tags' => $this->reader->tags($session, $vault)]);
        } catch (VaultAccessDeniedException) {
            $this->guard->refuse($session, 404, 'not_found');
        }
    }

    /**
     * One field, or every field that is not secret, of one item.
     */
    public function reveal(Request $request, string $id): JsonResponse
    {
        $session = $this->guard->forReveal($request);
        VaultClientBody::query($request, []);
        $body    = VaultClientBody::read($request, ['field', 'purpose']);
        $field   = $body['field'] ?? null;
        $purpose = $body['purpose'] ?? null;
        $invalid = array_values(array_filter([
            is_string($field) && $field !== '' ? null : 'field',
            in_array($purpose, ['show', 'copy'], true) ? null : 'purpose',
        ]));
        if ($invalid !== [] || !is_string($field)) {
            throw VaultClientApiException::invalid('validation_failed', $invalid);
        }
        // The vault says `reveal` for show.
        $kitPurpose = $purpose === 'copy' ? VaultItemRevealedEvent::PURPOSE_COPY : VaultItemRevealedEvent::PURPOSE_REVEAL;

        try {
            $ownerKey = $this->reader->ownerKeyOf($session, $id);
            $call     = $session->call();
            // Hidden until the answer is built: an exception in between shows no value in its trace.
            $answer = $field === self::DETAILS
                ? $this->items->revealDetails($call, $ownerKey, $id, $kitPurpose)
                : $this->items->reveal($call, $ownerKey, $id, $field, $kitPurpose);
        } catch (VaultAccessDeniedException) {
            $this->guard->refuse($session, 404, 'not_found', null, self::idOrNull($id));
        } catch (VaultRevealRefusedException $refused) {
            match ($refused->getReason()) {
                VaultRevealRefusedException::NOT_REVEALABLE => $this->guard->refuse($session, 404, 'not_found', VaultRevealRefusedException::NOT_REVEALABLE, self::idOrNull($id)),
                VaultRevealRefusedException::THROTTLED      => throw VaultClientApiException::rateLimited($refused->getRetryAfter()),
                default                                     => $this->guard->refuse($session, 503, 'unavailable', VaultClientDeniedEvent::AUDIT_FAILED, self::idOrNull($id)),
            };
        } catch (VaultItemLimitReachedException $limit) {
            throw VaultClientApiException::rateLimited($limit->retryAfter, 'item_limit', ['kind' => $limit->kind]);
        } catch (VaultDecryptionFailedException) {
            $this->guard->refuse($session, 503, 'unavailable', VaultClientDeniedEvent::DECRYPTION_FAILED, self::idOrNull($id));
        } catch (VaultItemLimitUnavailableException) {
            $this->guard->refuse($session, 503, 'unavailable', VaultClientDeniedEvent::LIMIT_UNAVAILABLE, self::idOrNull($id));
        }

        return self::ok(['field' => $field, 'purpose' => $purpose] + ($answer instanceof HiddenInput ? ['values' => (object) $answer->values()] : ['value' => $answer->get()]));
    }

    public function logout(Request $request): Response
    {
        $this->guard->logOut($request);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function ok(#[SensitiveParameter] array $body): JsonResponse
    {
        $response = new JsonResponse();
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_SLASHES);

        return $response->setData(['ok' => true] + $body);
    }

    /**
     * The `vault` parameter of a route that takes nothing else.
     */
    private static function vaultOnly(Request $request): string
    {
        $vault = VaultClientBody::query($request, ['vault'])['vault'] ?? '';

        return $vault !== '' ? $vault : throw VaultClientApiException::invalid('validation_failed', ['vault']);
    }

    private static function number(string $value, int $max): ?int
    {
        return preg_match('/^[1-9][0-9]{0,5}$/D', $value) === 1 && (int) $value <= $max ? (int) $value : null;
    }

    /**
     * 2 to 100 characters of text, or null.
     */
    private static function searchText(#[SensitiveParameter] string $value): ?string
    {
        $text = mb_check_encoding($value, 'UTF-8') ? trim($value) : '';

        return mb_strlen($text, 'UTF-8') >= 2 && mb_strlen($text, 'UTF-8') <= 100 && preg_match('/\p{Cc}/u', $text) !== 1 ? $text : null;
    }

    /**
     * What a client sends as an id goes into an event only when it has the form of one.
     */
    private static function idOrNull(string $id): ?string
    {
        return VaultClientReader::isId($id) ? $id : null;
    }
}
