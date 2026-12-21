<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Service\VaultItemCreator;
use Nowo\VaultBundle\Tests\App\ClientApi\ClientApiHost;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\Ports\HostRules;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\Tests\Integration\HostPorts\ClientServicesSupport;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\TerminableInterface;

use function array_column;
use function assert;
use function is_array;
use function json_decode;
use function json_encode;
use function sort;
use function str_replace;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * Requests to the client API of a variant kernel. Two contexts: `org-1` (every vault, everybody a colleague) and `org-2` (only
 * the shared list, and no colleagues). The session of a person is `session-<name>`, the token `token-<name>`.
 */
trait ClientApiSupport
{
    use ClientServicesSupport;

    private const SCOPES = ['vault:read', 'vault:reveal', 'vault:write'];

    private ClientApiHost $host;

    /** Where the application imported the routes. */
    private string $base = '/api/vault/v1';

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    private function bootApi(string $variant = 'private_id_new_worker_api'): void
    {
        StaticTestClock::reset();
        HostRules::$refused = [];
        $this->bootClientVariant($variant);
        $host = $this->container->get('app.client_api');
        assert($host instanceof ClientApiHost);
        $this->host           = $host;
        $this->host->contexts = [
            'org-1' => new VaultClientVaults(true, true, ['org-1' => 'Organization One'], [VaultClientVaults::FEATURE_REVEAL]),
            'org-2' => new VaultClientVaults(false, true, [], [VaultClientVaults::FEATURE_REVEAL]),
        ];
        foreach ($this->users as $name => $user) {
            $this->host->sessions['token-' . $name] = new VaultClientPrincipal($this->id($name), 'public-' . $name, 'session-' . $name, 'desktop', self::SCOPES);
            $this->host->colleagues['org-1'][]      = $this->id($name);
        }
    }

    private function clock(): StaticTestClock
    {
        $clock = $this->container->get('app.test_clock');
        assert($clock instanceof StaticTestClock);

        return $clock;
    }

    /**
     * @param array<string, string|null> $headers null removes a default header
     * @param array<string, mixed>|string|null $body
     */
    private function api(string $name, string $method, string $path, array|string|null $body = null, array $headers = [], ?string $ip = null): Response
    {
        $headers += ['Authorization' => 'Bearer token-' . $name, 'X-Org-Id' => 'org-1', 'X-Request-Id' => 'request-1'];
        if ($body !== null) {
            $headers += ['Content-Type' => 'application/json'];
        }
        $server = ['REMOTE_ADDR' => $ip ?? '192.0.2.1'];
        foreach ($headers as $header => $value) {
            if ($value !== null) {
                $server[($header === 'Content-Type' ? '' : 'HTTP_') . strtoupper(str_replace('-', '_', $header))] = $value;
            }
        }
        $request = Request::create($this->base . $path, $method, [], [], [], $server, is_array($body) ? json_encode($body === [] ? (object) [] : $body, JSON_THROW_ON_ERROR) : $body);
        assert(self::$kernel !== null);
        $response = self::$kernel->handle($request);
        if (self::$kernel instanceof TerminableInterface) {
            self::$kernel->terminate($request, $response);
        }

        return $response;
    }

    /**
     * The secret of a proof the person just gave for their session.
     */
    private function proof(string $name): string
    {
        return $this->host->prove($this->id($name), 'session-' . $name, $this->clock()->now());
    }

    private function reveal(string $name, string $itemId, string $field = 'password', string $purpose = 'show', ?string $secret = null): Response
    {
        return $this->api($name, 'POST', '/items/' . $itemId . '/reveal', ['field' => $field, 'purpose' => $purpose], ['X-Vault-Check' => $secret ?? $this->proof($name)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private static function assertError(int $status, string $error, Response $response): void
    {
        $body = self::json($response, $status);
        self::assertSame([false, $error], [$body['ok'], $body['error']]);
        self::assertSame($response->headers->get('X-Request-Id'), $body['requestId']);
    }

    /**
     * @return list<string> sorted titles of a page
     */
    private function titles(string $name, string $query, array $headers = []): array
    {
        $items = self::json($this->api($name, 'GET', '/items?' . $query, null, $headers))['items'];
        self::assertIsArray($items);
        $titles = array_column($items, 'title');
        sort($titles);

        return $titles;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function login(string $owner, string $title, array $payload = []): string
    {
        return $this->items()->create($this->ref($owner), VaultItemType::Login, $title, $payload + ['username' => 'name', 'password' => 'REDACTED-TEST'])->id;
    }

    private function scopeItem(string $creator, string $title): string
    {
        $items = $this->container->get(VaultItemCreator::class);
        assert($items instanceof VaultItemCreator);

        return $items->createInScope($this->users[$creator], VaultItemType::Login, $title, 'org-1', ['username' => 'name', 'password' => 'REDACTED-TEST'])->getId();
    }

    private function shareItem(string $owner, string $itemId, string $with, VaultPermission $permission = VaultPermission::Read): string
    {
        return $this->grants()->grant($this->ref($owner), VaultResourceType::Item, $itemId, GranteeType::User, $this->id($with), $permission)->id;
    }
}
