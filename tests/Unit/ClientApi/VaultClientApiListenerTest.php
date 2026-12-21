<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\ClientApi;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Nowo\VaultBundle\ClientApi\VaultClientApiController;
use Nowo\VaultBundle\ClientApi\VaultClientApiException;
use Nowo\VaultBundle\ClientApi\VaultClientApiListener;
use Nowo\VaultBundle\EventListener\VaultConflictListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Throwable;

use function count;
use function json_decode;

final class VaultClientApiListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: Throwable, 1: int, 2: string, 3: string|null}>
     */
    public static function failures(): iterable
    {
        $driver = new class('DEADLOCK DETAIL') extends AbstractException {};
        yield 'deadlock' => [new RuntimeException('x', 0, new DeadlockException($driver, null)), 409, 'CONFLICT_001', '1'];
        yield 'host limit' => [new TooManyRequestsHttpException(30, 'HOST DETAIL'), 429, 'rate_limited', '30'];
        yield 'bad request' => [new BadRequestHttpException('HOST DETAIL'), 400, 'request_refused', null];
        yield 'maintenance' => [new ServiceUnavailableHttpException(5, 'HOST DETAIL'), 503, 'server_error', '5'];
        yield 'anything' => [new RuntimeException('HOST DETAIL'), 500, 'server_error', null];
    }

    #[Test]
    #[DataProvider('failures')]
    public function aFailureIsAShortCode(Throwable $failure, int $status, string $error, ?string $retryAfter): void
    {
        $event = $this->failure('/api/vault/v1/items', $failure);
        (new VaultClientApiListener(new VaultConflictListener()))->onFailure($event);
        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame([$status, $retryAfter], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
        self::assertSame($error, json_decode((string) $response->getContent(), true)['error']);
        self::assertStringNotContainsString('DETAIL', (string) $response->getContent());
    }

    #[Test]
    public function otherPathsAndSubRequestsAreLeftAlone(): void
    {
        $listener = new VaultClientApiListener(new VaultConflictListener(), $profiler = $this->createMock(Profiler::class));
        $profiler->expects(self::once())->method('disable');
        foreach (['/api/vault/v10/items', '/api/vault', '/tools/vault'] as $path) {
            $event = $this->failure($path, new RuntimeException());
            $listener->onFailure($event);
            self::assertNull($event->getResponse());
            $event = $this->failure($path, new VaultClientApiException(404, 'not_found'));
            $listener->onRefusal($event);
            self::assertNull($event->getResponse());
            $listener->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST));
        }
        $listener->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/api/vault/v1'), HttpKernelInterface::MAIN_REQUEST));
        foreach ([['/api/vault/v1/me', HttpKernelInterface::SUB_REQUEST], ['/other', HttpKernelInterface::MAIN_REQUEST]] as [$path, $type]) {
            $response = new Response();
            $listener->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create($path), $type, $response));
            self::assertFalse($response->headers->has('X-Request-Id'));
        }
    }

    /**
     * Audit ZOK-L1: before the router ran there is only the path, and an encoded or prefixed one is a path of the API too.
     */
    #[Test]
    public function theProfilerIsOffBeforeTheRouterForEverySpelling(): void
    {
        $paths    = ['/api/vault/%761/me', '/%61pi/vault/v1/items', '/clients/api/vault/v1/me', '/clients/api/%76ault/v1/none'];
        $listener = new VaultClientApiListener(new VaultConflictListener(), $profiler = $this->createMock(Profiler::class));
        $profiler->expects(self::exactly(count($paths)))->method('disable');
        foreach ([...$paths, '/api/vault/%25761/me', '/api/vault%2Fv10/me'] as $path) {
            $listener->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST));
        }
    }

    /**
     * After it, the matched controller decides: ours under any path, and not a page of the application that only looks alike.
     */
    #[Test]
    public function theMatchedControllerDecides(): void
    {
        foreach ([
            ['/somewhere/else', VaultClientApiController::class . '::me', true],
            ['/docs/api/vault/v1/intro', 'App\\DocsController::page', false],
            ['/docs/api/vault/v1/intro', null, true],
            ['/api/vault/v1/own', 'App\\OwnController::page', true],
            ['/somewhere/else', [new VaultConflictListener(), 'x'], false],
        ] as [$path, $controller, $expected]) {
            $request = Request::create($path);
            if ($controller !== null) {
                $request->attributes->set('_controller', $controller);
            }
            self::assertSame($expected, VaultClientApiListener::isApi($request), $path);
        }
    }

    private function failure(string $path, Throwable $failure): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST, $failure);
    }
}
