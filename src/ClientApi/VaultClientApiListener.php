<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use Nowo\VaultBundle\EventListener\VaultConflictListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;

use function array_change_key_case;
use function array_intersect_key;
use function is_string;
use function rawurldecode;
use function str_contains;
use function str_starts_with;

use const JSON_UNESCAPED_SLASHES;

/**
 * What surrounds the client API's answers (2.10.0), for its routes and for every path under `/api/vault/v1`, also one that
 * is no route (see {@see isApi()}):
 *
 * - the profiler is off: it would store the token, the check secret and a value;
 * - errors are `{"ok": false, "error": <code>, "requestId": <id>}`, never a page, and never the message of an exception;
 * - a lock conflict answers 409 with `CONFLICT_001` or `CONFLICT_002`, like the web pages;
 * - no answer is cached, sniffed or sent on as a referrer. No CORS header: a browser page of another origin is no client.
 *
 * Stateless.
 *
 * @internal
 */
final readonly class VaultClientApiListener
{
    /** Before the router and the firewall. */
    public const REQUEST_PRIORITY = 2047;

    /** The API's own refusals: before the framework logs an exception. */
    public const REFUSAL_PRIORITY = 16;

    /** Everything else: after the framework logged it (0), before it renders a page (-128). */
    public const FAILURE_PRIORITY = -64;

    /** After the application's own response listeners. */
    public const RESPONSE_PRIORITY = -1024;

    public function __construct(
        private VaultConflictListener $conflicts,
        private ?Profiler $profiler = null,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && self::isApi($event->getRequest())) {
            $this->profiler?->disable();
        }
    }

    public function onRefusal(ExceptionEvent $event): void
    {
        $refusal = $event->getThrowable();
        if ($refusal instanceof VaultClientApiException && self::isApi($event->getRequest())) {
            $event->setResponse(self::answer($event->getRequest(), $refusal));
        }
    }

    public function onFailure(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!self::isApi($request)) {
            return;
        }

        $failure  = $event->getThrowable();
        $conflict = $this->conflicts->describe($request, $failure);
        if ($conflict !== null) {
            $event->setResponse(self::answer($request, new VaultClientApiException($conflict['status'], $conflict['code'], $conflict['headers'])));

            return;
        }

        $status  = $failure instanceof HttpExceptionInterface ? $failure->getStatusCode() : 500;
        $headers = $failure instanceof HttpExceptionInterface ? array_intersect_key(array_change_key_case($failure->getHeaders()), ['allow' => true, 'retry-after' => true]) : [];
        $event->setResponse(self::answer($request, new VaultClientApiException($status, match (true) {
            $status === 404 => 'not_found',
            $status === 405 => 'method_not_allowed',
            $status === 429 => 'rate_limited',
            $status >= 500  => 'server_error',
            default         => 'request_refused',
        }, $headers)));
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isApi($request)) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'no-store, private');
        $headers->set('Pragma', 'no-cache');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set(VaultClientRequestId::HEADER, VaultClientRequestId::of($request));
    }

    public static function isApi(Request $request): bool
    {
        $controller = $request->attributes->get('_controller');
        if (is_string($controller) && str_starts_with($controller, VaultClientApiController::class . '::')) {
            return true;
        }

        $path = rawurldecode($request->getPathInfo()) . '/';

        return str_starts_with($path, VaultClientApiRouteLoader::PATH_PREFIX . '/')
            || ($controller === null && str_contains($path, VaultClientApiRouteLoader::PATH_PREFIX . '/'));
    }

    private static function answer(Request $request, VaultClientApiException $refusal): JsonResponse
    {
        $response = new JsonResponse(null, $refusal->status, $refusal->headers);
        $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_SLASHES);

        return $response->setData(['ok' => false, 'error' => $refusal->error, 'requestId' => VaultClientRequestId::of($request)] + $refusal->extra);
    }
}
