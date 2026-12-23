<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientPrincipalResolverInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientRecentCheckInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientTokenRevokerInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultModuleForbiddenException;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRecentCheck;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRequest;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\Event\VaultClientDeniedEvent;
use Nowo\VaultBundle\Event\VaultClientLoggedOutEvent;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Port\VaultAccessCheckerGate;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use Nowo\VaultBundle\Support\VaultUserRefResolver;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Nowo\VaultBundle\ValueObject\VaultUserRef;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function is_string;
use function preg_match;
use function rawurldecode;
use function strlen;

/**
 * The checks of every client API request (2.10.0), in this order: bearer token, the application's resolver, the budget of
 * the session, scope, context, access policy, feature switch, recent check. Ids and bodies are read only afterwards, so none
 * of these answers says anything about an item.
 *
 * Every refusal of a known person sends one {@see VaultClientDeniedEvent}, except a spent budget; since 2.11.0 a `503
 * unavailable` too. Stateless (FrankenPHP worker mode, kernel reset off): the token is resolved again on every request.
 *
 * @internal
 */
final readonly class VaultClientApiGuard
{
    public const SCOPE_READ   = 'vault:read';
    public const SCOPE_REVEAL = 'vault:reveal';
    public const SCOPE_WRITE  = 'vault:write';

    public const CHECK_HEADER = 'X-Vault-Check';

    private const MAX_TOKEN_BYTES = 4096;

    /** How far the clock of the server that stored a proof may be ahead. */
    private const MAX_CLOCK_LEAD = 30;

    public function __construct(
        private VaultClientPrincipalResolverInterface $principals,
        private VaultClientContextPolicyInterface $contexts,
        private VaultClientBudget $budget,
        private VaultUserRefResolver $refs,
        private VaultUserReferenceResolverInterface $references,
        private VaultAccessCheckerGate $access,
        private string $contextHeader,
        private bool $reveal = false,
        private ?VaultClientRecentCheckInterface $recentCheck = null,
        private int $recentCheckMaxAge = 600,
        private ?VaultClientTokenRevokerInterface $revoker = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * `GET /me`: any vault scope, and a context only when the client sent one.
     */
    public function forProfile(Request $request): VaultClientSession
    {
        $session = $this->identify($request, 'me');
        if (!$session->principal->hasScope(self::SCOPE_READ) && !$session->principal->hasScope(self::SCOPE_REVEAL) && !$session->principal->hasScope(self::SCOPE_WRITE)) {
            $this->refuse($session, 403, 'insufficient_scope');
        }
        if ($request->headers->has($this->contextHeader)) {
            $session = $this->inContext($request, $session);
        }
        $this->requireAccess($session);

        return $session;
    }

    /**
     * A route that reads titles, names and rights.
     */
    public function forReading(Request $request, string $route): VaultClientSession
    {
        $session = $this->identify($request, $route);
        $this->requireScope($session, self::SCOPE_READ);
        $session = $this->inContext($request, $session);
        $this->requireAccess($session);
        if (!$this->access->canList($session->user())) {
            $this->refuse($session, 403, 'feature_forbidden');
        }

        return $session;
    }

    /**
     * `POST /items/{id}/reveal`: everything of a reading route, the switch and the recent check.
     */
    public function forReveal(Request $request): VaultClientSession
    {
        $session = $this->identify($request, 'reveal');
        $this->requireScope($session, self::SCOPE_READ);
        $this->requireScope($session, self::SCOPE_REVEAL);
        $session = $this->inContext($request, $session);
        $this->requireAccess($session);
        if (!$this->access->canList($session->user())) {
            $this->refuse($session, 403, 'feature_forbidden');
        }
        if (!$this->reveal || !$this->recentCheck instanceof VaultClientRecentCheckInterface) {
            $this->refuse($session, 404, 'not_found', 'feature_off');
        }
        if (!$session->vaults()->allows(VaultClientVaults::FEATURE_REVEAL)) {
            $this->refuse($session, 403, 'feature_forbidden');
        }
        $reason = $this->checkProblem($this->recentCheck, $session->principal, $request->headers->get(self::CHECK_HEADER));
        if ($reason === VaultClientDeniedEvent::CHECK_UNAVAILABLE) {
            $this->refuse($session, 503, 'unavailable', $reason);
        }
        if ($reason !== null) {
            $this->refuse($session, 403, 'recent_check_required', $reason);
        }

        return $session;
    }

    /**
     * `POST /logout`: any valid token, also when the vault is closed for the person. When the application does not say who
     * that is, the request spends the budget of the address and only the application learns of the sign-out.
     */
    public function logOut(Request $request): void
    {
        $token = self::bearer($request) ?? $this->refuseToken($request);
        try {
            $principal = $this->principals->resolve($token, $this->describe($request));
        } catch (VaultModuleForbiddenException $forbidden) {
            $principal = $forbidden->principal;
            if (!$principal instanceof VaultClientPrincipal) {
                $this->spendAddress($request);
                $this->revoker?->revoke(null, $token, $this->describe($request));

                return;
            }
        }
        if (!$principal instanceof VaultClientPrincipal) {
            $this->refuseToken($request);
        }
        $this->spendToken($principal);

        $this->revoker?->revoke($principal, $token, $this->describe($request));
        $this->tell(new VaultClientLoggedOutEvent($principal->userId, $principal->tokenId, $principal->channel, VaultClientRequestId::of($request), $this->canRevoke()), VaultEvents::CLIENT_LOGGED_OUT);
    }

    public function canRevoke(): bool
    {
        return $this->revoker instanceof VaultClientTokenRevokerInterface;
    }

    /**
     * Whether values can be opened in the context of this request: the switch and the application's answer.
     */
    public function mayReveal(VaultClientSession $session): bool
    {
        return $this->reveal && $session->vaults()->allows(VaultClientVaults::FEATURE_REVEAL);
    }

    /**
     * Refuses a known person: one denied event, then the answer.
     *
     * @param string|null $reason what the application is told; the client only gets the error code
     *
     * @throws VaultClientApiException
     */
    public function refuse(VaultClientSession $session, int $status, string $error, ?string $reason = null, ?string $targetId = null): never
    {
        $principal = $session->principal;
        $this->logger?->notice('Vault client API request refused.', ['bundle' => 'nowo_vault', 'action' => 'client_denied', 'user_id' => $principal->userId, 'route' => $session->route, 'error' => $error, 'reason' => $reason ?? $error, 'request_id' => $session->requestId]);
        $this->tell(new VaultClientDeniedEvent($principal->userId, $principal->tokenId, $principal->channel, $session->route, $session->requestId, $error, $reason ?? $error, $targetId, $session->origin(), $principal->family), VaultEvents::CLIENT_DENIED);

        throw new VaultClientApiException($status, $error);
    }

    /**
     * Steps 1 to 3: the token, the person behind it and the budget of the session.
     */
    private function identify(Request $request, string $route): VaultClientSession
    {
        $token = self::bearer($request) ?? $this->refuseToken($request);
        try {
            $principal = $this->principals->resolve($token, $this->describe($request));
        } catch (VaultModuleForbiddenException $forbidden) {
            if ($forbidden->principal instanceof VaultClientPrincipal) {
                $this->spendToken($forbidden->principal);
                $this->refuse(new VaultClientSession($forbidden->principal, $route, VaultClientRequestId::of($request)), 403, 'module_forbidden');
            }

            throw new VaultClientApiException(403, 'module_forbidden');
        }
        // The vault looks the person up itself: a token of somebody it does not know is worth nothing here.
        $user = $principal instanceof VaultClientPrincipal ? $this->refs->resolve(VaultUserRef::ofId($principal->userId)) : null;
        if (!$principal instanceof VaultClientPrincipal || !$user instanceof UserInterface || !$this->references->isAccepted($user)) {
            $this->refuseToken($request);
        }
        $this->spendToken($principal);

        return new VaultClientSession($principal, $route, VaultClientRequestId::of($request), $user);
    }

    private function spendToken(VaultClientPrincipal $principal): void
    {
        $wait = $this->budget->spendToken($principal->tokenId);
        if ($wait !== null) {
            throw VaultClientApiException::rateLimited($wait);
        }
    }

    /**
     * No valid token: these requests spend the budget of the address, and so does a sign-out of nobody known.
     */
    private function refuseToken(Request $request): never
    {
        $this->spendAddress($request);

        throw new VaultClientApiException(401, 'invalid_token', ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
    }

    private function spendAddress(Request $request): void
    {
        $wait = $this->budget->spendAddress($request->getClientIp());
        if ($wait !== null) {
            throw VaultClientApiException::rateLimited($wait);
        }
    }

    private function requireScope(VaultClientSession $session, string $scope): void
    {
        if (!$session->principal->hasScope($scope)) {
            $this->refuse($session, 403, 'insufficient_scope');
        }
    }

    /**
     * The vault's own access policy, for the person of the token.
     */
    private function requireAccess(VaultClientSession $session): void
    {
        if (!$this->access->canAccess($session->user())) {
            $this->refuse($session, 403, 'module_forbidden');
        }
    }

    private function inContext(Request $request, VaultClientSession $session): VaultClientSession
    {
        $key = $request->headers->get($this->contextHeader);
        if ($key === null) {
            $this->refuse($session, 400, 'context_required');
        }
        try {
            new VaultClientOrigin($session->principal->channel, $session->principal->tokenId, $key, $session->requestId);
        } catch (InvalidArgumentException) {
            $this->refuse($session, 400, 'invalid_context');
        }
        $vaults = $this->contexts->vaultsIn($session->principal, $key);
        if (!$vaults instanceof VaultClientVaults) {
            $this->refuse($session, 403, 'context_forbidden');
        }

        return new VaultClientSession($session->principal, $session->route, $session->requestId, $session->user, $key, $vaults);
    }

    /**
     * Why the check secret is refused, for the application only; null when it is good. {@see VaultClientDeniedEvent::CHECK_UNAVAILABLE}
     * when the application's storage failed (503).
     */
    private function checkProblem(VaultClientRecentCheckInterface $checks, VaultClientPrincipal $principal, #[SensitiveParameter] ?string $secret): ?string
    {
        if ($secret === null || $secret === '') {
            return VaultClientDeniedEvent::CHECK_MISSING;
        }
        if (!VaultClientCheckSecret::isWellFormed($secret)) {
            return VaultClientDeniedEvent::CHECK_MALFORMED;
        }

        try {
            $check = $checks->verify($principal, $secret);
        } catch (Throwable $exception) {
            $this->logger?->error('Vault recent check failed.', ['bundle' => 'nowo_vault', 'action' => 'client_check_failed', 'user_id' => $principal->userId, 'exception' => $exception::class]);

            return VaultClientDeniedEvent::CHECK_UNAVAILABLE;
        }
        if (!$check instanceof VaultClientRecentCheck) {
            return VaultClientDeniedEvent::CHECK_UNKNOWN;
        }
        if ($check->userId !== $principal->userId || $check->tokenId !== $principal->tokenId) {
            return VaultClientDeniedEvent::CHECK_FOREIGN;
        }

        $age = ($this->clock?->now() ?? new DateTimeImmutable())->getTimestamp() - $check->provedAt->getTimestamp();

        return match (true) {
            $age > $this->recentCheckMaxAge => VaultClientDeniedEvent::CHECK_EXPIRED,
            $age < -self::MAX_CLOCK_LEAD    => VaultClientDeniedEvent::CHECK_FUTURE,
            default                         => null,
        };
    }

    private function describe(Request $request): VaultClientRequest
    {
        return new VaultClientRequest($request->getMethod(), rawurldecode($request->getPathInfo()), $request->getClientIp(), $request->headers->get($this->contextHeader), VaultClientRequestId::of($request));
    }

    /**
     * Sends a notification. The answer is already decided, so a listener that fails changes nothing.
     */
    private function tell(Event $event, string $name): void
    {
        try {
            $this->eventDispatcher?->dispatch($event, $name);
        } catch (Throwable $exception) {
            $this->logger?->error('A listener of a vault client API event failed.', ['bundle' => 'nowo_vault', 'action' => $name, 'exception' => $exception::class]);
        }
    }

    private static function bearer(Request $request): ?string
    {
        $header = $request->headers->get('Authorization');

        return is_string($header) && strlen($header) <= self::MAX_TOKEN_BYTES + 7 && preg_match('/^Bearer ([A-Za-z0-9._~+\/-]+=*)$/iD', $header, $match) === 1 ? $match[1] : null;
    }
}
