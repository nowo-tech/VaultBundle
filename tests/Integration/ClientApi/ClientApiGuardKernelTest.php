<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\Event\VaultClientDeniedEvent;
use Nowo\VaultBundle\Event\VaultClientLoggedOutEvent;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Tests\App\Ports\HostRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function json_encode;
use function str_contains;
use function str_ends_with;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.10.0: who gets past the checks of the client API, in which order, and what a refusal says.
 */
final class ClientApiGuardKernelTest extends KernelTestCase
{
    use ClientApiSupport;

    private const UNKNOWN = '00000000-0000-4000-8000-000000000000';

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, string>|null}>
     */
    public static function routes(): iterable
    {
        yield 'me' => ['GET', '/me', null];
        yield 'vaults' => ['GET', '/vaults', null];
        yield 'items' => ['GET', '/items?vault=personal', null];
        yield 'item' => ['GET', '/items/' . self::UNKNOWN, null];
        yield 'folders' => ['GET', '/folders?vault=personal', null];
        yield 'tags' => ['GET', '/tags?vault=personal', null];
        yield 'reveal' => ['POST', '/items/' . self::UNKNOWN . '/reveal', ['field' => 'password', 'purpose' => 'show']];
        yield 'logout' => ['POST', '/logout', null];
    }

    /**
     * @param array<string, string>|null $body
     */
    #[Test]
    #[DataProvider('routes')]
    public function noRouteWorksWithoutAValidToken(string $method, string $path, ?array $body): void
    {
        $this->bootApi();
        foreach ([null, 'Basic dG9rZW4=', 'Bearer', 'Bearer unknown', 'Bearer ' . str_repeat('a', 4097)] as $header) {
            $response = $this->api('alice', $method, $path, $body, ['Authorization' => $header]);
            self::assertError(401, 'invalid_token', $response);
            self::assertStringContainsString('invalid_token', (string) $response->headers->get('WWW-Authenticate'));
        }
        self::assertSame([], $this->eventsNamed(VaultEvents::CLIENT_DENIED), 'nobody is known, so nobody is reported');
        self::assertSame([], $this->host->revoked);
    }

    /**
     * @param array<string, string>|null $body
     */
    #[Test]
    #[DataProvider('routes')]
    public function everyAnswerHasTheSecurityHeaders(string $method, string $path, ?array $body): void
    {
        $this->bootApi();
        foreach (['alice', 'nobody'] as $name) {
            $headers = $this->api($name, $method, $path, $body)->headers;
            self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));
            self::assertStringContainsString('private', (string) $headers->get('Cache-Control'));
            self::assertSame(['no-cache', 'nosniff', 'no-referrer', 'request-1'], [$headers->get('Pragma'), $headers->get('X-Content-Type-Options'), $headers->get('Referrer-Policy'), $headers->get('X-Request-Id')]);
            self::assertFalse($headers->has('Access-Control-Allow-Origin'));
            self::assertSame([], $headers->getCookies(), 'no session');
        }
    }

    #[Test]
    public function anUnusableRequestIdIsReplaced(): void
    {
        $this->bootApi();
        $response = $this->api('alice', 'GET', '/me', null, ['X-Request-Id' => 'short']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', (string) $response->headers->get('X-Request-Id'));
    }

    #[Test]
    public function anUnknownPathOrMethodAnswersJson(): void
    {
        $this->bootApi();
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/nothing'));
        $wrong = $this->api('alice', 'DELETE', '/me');
        self::assertError(405, 'method_not_allowed', $wrong);
        self::assertStringContainsString('GET', (string) $wrong->headers->get('Allow'));
        self::assertError(404, 'not_found', $this->api('alice', 'POST', '/items/' . self::UNKNOWN . '/trash'));
    }

    #[Test]
    public function aTokenOfSomebodyTheVaultDoesNotKnowIsInvalid(): void
    {
        $this->bootApi();
        $this->host->sessions['token-ghost'] = new VaultClientPrincipal('no-such-user', 'ghost', 'session-ghost', 'desktop', self::SCOPES);
        self::assertError(401, 'invalid_token', $this->api('ghost', 'GET', '/me'));
    }

    #[Test]
    public function onlyInvalidTokensSpendTheBudgetOfAnAddress(): void
    {
        $this->bootApi();
        // More than the address may refuse, and first: valid requests leave its budget alone.
        for ($i = 0; $i < 6; ++$i) {
            self::json($this->api('alice', 'GET', '/me'));
        }
        for ($i = 0; $i < 5; ++$i) {
            self::assertError(401, 'invalid_token', $this->api('nobody', 'GET', '/me'));
        }
        $spent = $this->api('nobody', 'GET', '/me');
        self::assertError(429, 'rate_limited', $spent);
        self::assertGreaterThan(0, (int) $spent->headers->get('Retry-After'));

        self::json($this->api('alice', 'GET', '/me'));
        self::assertError(401, 'invalid_token', $this->api('nobody', 'GET', '/me', null, [], '192.0.2.2'));
        $this->clock()->modify('+61 seconds');
        self::assertError(401, 'invalid_token', $this->api('nobody', 'GET', '/me'));
    }

    #[Test]
    public function aSessionHasABudgetOfItsOwn(): void
    {
        $this->bootApi('private_id_new_worker_apiread');
        for ($i = 0; $i < 120; ++$i) {
            self::json($this->api('alice', 'GET', '/me'));
        }
        $spent = $this->api('alice', 'GET', '/me', null, [], '192.0.2.2');
        self::assertError(429, 'rate_limited', $spent);
        self::assertGreaterThan(0, (int) $spent->headers->get('Retry-After'));
        self::json($this->api('bob', 'GET', '/me'));
        $this->clock()->modify('+61 seconds');
        self::json($this->api('alice', 'GET', '/me'));
    }

    #[Test]
    public function aClosedModuleIsSaidWithAndWithoutAKnownPerson(): void
    {
        $this->bootApi();
        $this->host->closed = ['token-alice'];
        self::assertError(403, 'module_forbidden', $this->api('alice', 'GET', '/vaults'));
        self::assertCount(1, $this->eventsNamed(VaultEvents::CLIENT_DENIED));

        // Signing out still works for a known person.
        self::assertSame(204, $this->api('alice', 'POST', '/logout')->getStatusCode());
        self::assertSame(['session-alice'], $this->host->revoked);

        $this->host->closedWithPrincipal = false;
        $this->host->closed              = ['token-bob'];
        self::assertError(403, 'module_forbidden', $this->api('bob', 'GET', '/vaults'));
        self::assertCount(1, $this->eventsNamed(VaultEvents::CLIENT_DENIED));
    }

    /**
     * Audit ZOK-L3: the client believes that the session ended, so it must end.
     */
    #[Test]
    public function aSessionEndsWhenTheVaultIsClosedAndTheApplicationDoesNotSayForWhom(): void
    {
        $this->bootApi();
        $this->host->closedWithPrincipal = false;
        $this->host->closed              = ['token-bob'];
        $answer                          = $this->api('bob', 'POST', '/logout');
        self::assertSame([204, ''], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertSame(['nobody known: session-bob'], $this->host->revoked);
        self::assertSame([], $this->eventsNamed(VaultEvents::CLIENT_LOGGED_OUT), 'there is nobody to name');

        $this->host->closed = [];
        self::assertError(401, 'invalid_token', $this->api('bob', 'GET', '/me'));

        // It is not free: five of them an address (the first one included).
        $this->host->closed = ['token-bob'];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(204, $this->api('bob', 'POST', '/logout')->getStatusCode());
        }
        self::assertError(429, 'rate_limited', $this->api('bob', 'POST', '/logout'));
        self::assertCount(4, $this->host->revoked);
        self::assertSame(204, $this->api('bob', 'POST', '/logout', null, [], '192.0.2.2')->getStatusCode());
    }

    #[Test]
    public function withoutARevokerSuchASignOutAnswersToo(): void
    {
        $this->bootApi('private_id_new_worker_apiread');
        $this->host->closedWithPrincipal = false;
        $this->host->closed              = ['token-bob'];
        self::assertSame(204, $this->api('bob', 'POST', '/logout')->getStatusCode());
        self::assertSame([], $this->host->revoked);
    }

    /**
     * Audit ZOK-L1: the router decodes the path once, so these are routes of the API. An import can add a prefix.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function otherSpellings(): iterable
    {
        yield 'a letter of the version' => ['/api/vault/%761', ''];
        yield 'a letter of the first part' => ['/%61pi/vault/v1', ''];
        yield 'every letter' => ['/%61%70%69/%76%61%75%6C%74/%76%31', ''];
        yield 'an import with a prefix' => ['/clients/api/vault/v1', '_prefixed'];
        yield 'both' => ['/clients/api/%76ault/v1', '_prefixed'];
    }

    #[Test]
    #[DataProvider('otherSpellings')]
    public function thePathIsReadAsTheRouterReadsIt(string $base, string $variant): void
    {
        $this->bootApi('private_id_new_worker_api' . $variant);
        $this->base = $base;
        $id         = $this->login('alice', 'T');
        foreach ([
            [200, null, $this->api('alice', 'GET', '/me')],
            [200, null, $this->reveal('alice', $id)],
            [401, 'invalid_token', $this->api('nobody', 'GET', '/me')],
            [404, 'not_found', $this->api('alice', 'GET', '/items/' . self::UNKNOWN)],
            [404, 'not_found', $this->api('alice', 'GET', '/nothing')],
            [405, 'method_not_allowed', $this->api('alice', 'DELETE', '/me')],
        ] as [$status, $error, $response]) {
            $error === null ? self::json($response, $status) : self::assertError($status, $error, $response);
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            self::assertSame(['nosniff', 'request-1'], [$response->headers->get('X-Content-Type-Options'), $response->headers->get('X-Request-Id')]);
        }
        self::assertStringStartsWith($variant === '' ? '/api/vault/v1/' : '/clients/api/vault/v1/', $this->host->asked[0]->path);
    }

    #[Test]
    public function everyRouteAsksForItsScope(): void
    {
        $this->bootApi();
        $secret = $this->proof('alice');
        $status = function (array $scopes, string $method, string $path, ?array $body = null) use ($secret): int {
            $this->host->sessions['token-alice'] = new VaultClientPrincipal($this->id('alice'), 'public-alice', 'session-alice', 'desktop', $scopes);

            return $this->api('alice', $method, $path, $body, ['X-Vault-Check' => $secret])->getStatusCode();
        };
        $body = ['field' => 'password', 'purpose' => 'show'];
        $id   = $this->login('alice', 'T');
        self::assertSame(403, $status([], 'GET', '/me'));
        self::assertSame(403, $status(['time:read'], 'GET', '/me'));
        foreach (self::SCOPES as $scope) {
            self::assertSame(200, $status([$scope], 'GET', '/me'), $scope);
        }
        foreach (['/vaults', '/items?vault=personal', '/items/' . $id, '/folders?vault=personal', '/tags?vault=personal'] as $path) {
            self::assertSame(200, $status(['vault:read'], 'GET', $path), $path);
            self::assertSame(403, $status(['vault:reveal', 'vault:write'], 'GET', $path), $path);
        }
        self::assertSame(200, $status(['vault:read', 'vault:reveal'], 'POST', '/items/' . $id . '/reveal', $body));
        self::assertSame(403, $status(['vault:read', 'vault:write'], 'POST', '/items/' . $id . '/reveal', $body));
        self::assertSame(403, $status(['vault:reveal', 'vault:write'], 'POST', '/items/' . $id . '/reveal', $body));
        self::assertError(403, 'insufficient_scope', $this->api('alice', 'GET', '/vaults'));
        self::assertSame(204, $status([], 'POST', '/logout'), 'any token may end itself');
    }

    #[Test]
    public function theContextComesFromItsHeaderOnly(): void
    {
        $this->bootApi();
        self::assertError(400, 'context_required', $this->api('alice', 'GET', '/vaults', null, ['X-Org-Id' => null]));
        self::assertError(400, 'context_required', $this->api('alice', 'GET', '/vaults', null, ['X-Org-Id' => null, 'X-Vault-Context' => 'org-1']));
        self::assertError(400, 'invalid_context', $this->api('alice', 'GET', '/vaults', null, ['X-Org-Id' => "a\x01b"]));
        self::assertError(403, 'context_forbidden', $this->api('alice', 'GET', '/vaults', null, ['X-Org-Id' => 'org-9']));
        self::assertError(403, 'context_forbidden', $this->api('alice', 'GET', '/me', null, ['X-Org-Id' => 'org-9']));

        $free = self::json($this->api('alice', 'GET', '/me', null, ['X-Org-Id' => null]));
        self::assertNull($free['context']);
        self::assertSame(['reveal' => false, 'writes' => false, 'attachments' => false, 'sharing' => false], $free['features']);

        $denied = $this->eventsNamed(VaultEvents::CLIENT_DENIED);
        self::assertCount(5, $denied);
        foreach ($denied as $event) {
            self::assertNull(self::originOf($event), 'no context, no origin');
        }
    }

    #[Test]
    public function meSaysWhatTheClientCanUse(): void
    {
        $this->bootApi();
        $me = self::json($this->api('alice', 'GET', '/me'));
        self::assertSame([
            'ok'           => true,
            'apiVersion'   => '1',
            'user'         => ['id' => 'public-alice', 'name' => 'alice@example.com'],
            'scopes'       => self::SCOPES,
            'context'      => 'org-1',
            'contexts'     => [['key' => 'org-1', 'label' => 'Label of org-1'], ['key' => 'org-2', 'label' => 'Label of org-2']],
            'features'     => ['reveal' => true, 'writes' => false, 'attachments' => false, 'sharing' => false],
            'check'        => ['maxAgeSeconds' => 600],
            'limits'       => ['titleLength' => 255, 'tagLength' => 64, 'attachmentBytes' => 512000, 'pageSize' => 100, 'itemsReadPerHour' => 20, 'itemsReadPerDay' => 60],
            'serverLogout' => true,
        ], $me);
        self::assertStringNotContainsString($this->id('alice'), json_encode($me, JSON_THROW_ON_ERROR), 'no internal id');

        $this->host->contexts['org-1'] = new VaultClientVaults(true, true, []);
        self::assertFalse(self::json($this->api('alice', 'GET', '/me'))['features']['reveal']);
        self::assertError(422, 'unknown_field', $this->api('alice', 'GET', '/me?debug=1'));
    }

    #[Test]
    public function revealAsksForTheSwitchAndTheFeatureOfTheContext(): void
    {
        $this->bootApi('private_id_new_worker_apiread');
        $id = $this->login('alice', 'T');
        self::assertFalse(self::json($this->api('alice', 'GET', '/me'))['features']['reveal']);
        self::assertFalse(self::json($this->api('alice', 'GET', '/me'))['serverLogout']);
        self::assertError(404, 'not_found', $this->reveal('alice', $id));
        $denied = $this->eventsNamed(VaultEvents::CLIENT_DENIED);
        self::assertCount(1, $denied);
        self::assertInstanceOf(VaultClientDeniedEvent::class, $denied[0]);
        self::assertSame('feature_off', $denied[0]->getReason());
        self::assertSame(204, $this->api('alice', 'POST', '/logout')->getStatusCode());
        $out = $this->eventsNamed(VaultEvents::CLIENT_LOGGED_OUT);
        self::assertInstanceOf(VaultClientLoggedOutEvent::class, $out[0] ?? null);
        self::assertFalse($out[0]->isRevoked());

        $this->bootApi();
        $id                            = $this->login('alice', 'T');
        $this->host->contexts['org-1'] = new VaultClientVaults(true, true, []);
        self::assertError(403, 'feature_forbidden', $this->reveal('alice', $id));
    }

    #[Test]
    public function theAccessPolicyOfTheVaultIsAsked(): void
    {
        $this->bootApi();
        HostRules::$refused = ['access:carol@example.com', 'list:bob@example.com'];
        foreach (['/me', '/vaults', '/items?vault=personal'] as $path) {
            self::assertError(403, 'module_forbidden', $this->api('carol', 'GET', $path));
        }
        self::json($this->api('bob', 'GET', '/me'));
        self::assertError(403, 'feature_forbidden', $this->api('bob', 'GET', '/vaults'));
        self::assertError(403, 'feature_forbidden', $this->reveal('bob', self::UNKNOWN));
        self::json($this->api('alice', 'GET', '/vaults'));
    }

    #[Test]
    public function everyBadCheckGetsTheSameAnswerForRealAndUnknownItems(): void
    {
        $this->bootApi();
        $real    = $this->login('alice', 'T');
        $good    = $this->proof('alice');
        $now     = $this->clock()->now();
        $me      = $this->id('alice');
        $secrets = [
            VaultClientDeniedEvent::CHECK_MISSING   => null,
            VaultClientDeniedEvent::CHECK_MALFORMED => 'short',
            VaultClientDeniedEvent::CHECK_UNKNOWN   => str_repeat('A', 43),
            VaultClientDeniedEvent::CHECK_FOREIGN   => $this->host->prove($me, 'session-other', $now),
            VaultClientDeniedEvent::CHECK_EXPIRED   => $this->host->prove($me, 'session-alice', $now->modify('-601 seconds')),
            VaultClientDeniedEvent::CHECK_FUTURE    => $this->host->prove($me, 'session-alice', $now->modify('+31 seconds')),
        ];
        $answers = [];
        foreach ([...$secrets, 'of another person' => $this->host->prove($this->id('bob'), 'session-alice', $now)] as $reason => $secret) {
            foreach ([$real, self::UNKNOWN, 'not-an-id'] as $id) {
                $this->events = [];
                $response     = $this->api('alice', 'POST', '/items/' . $id . '/reveal', 'not json', ['X-Vault-Check' => $secret, 'Content-Type' => 'text/plain']);
                self::assertSame(403, $response->getStatusCode());
                $answers[] = (string) $response->getContent();
                $denied    = $this->eventsNamed(VaultEvents::CLIENT_DENIED);
                self::assertCount(1, $denied);
                self::assertInstanceOf(VaultClientDeniedEvent::class, $denied[0]);
                self::assertSame($reason === 'of another person' ? VaultClientDeniedEvent::CHECK_FOREIGN : $reason, $denied[0]->getReason());
                self::assertNull($denied[0]->getTargetId(), 'checked before any id is read');
            }
        }
        self::assertSame(['{"ok":false,"error":"recent_check_required","requestId":"request-1"}'], array_unique($answers));
        self::assertSame(0, $this->changeCount());

        self::json($this->reveal('alice', $real, secret: $good));
        self::json($this->reveal('alice', $real, secret: $this->host->prove($me, 'session-alice', $now->modify('-600 seconds'))));
        self::json($this->reveal('alice', $real, secret: $this->host->prove($me, 'session-alice', $now->modify('+30 seconds'))));

        $this->host->checksFail = true;
        self::assertError(503, 'unavailable', $this->reveal('alice', $real, secret: $good));
    }

    #[Test]
    public function aListenerOfADenialCannotChangeIt(): void
    {
        $this->bootApi();
        $fail = static function (): never { throw new RuntimeException('listener'); };
        $this->dispatcher()->addListener(VaultEvents::CLIENT_DENIED, $fail);
        $this->dispatcher()->addListener(VaultEvents::CLIENT_LOGGED_OUT, $fail);
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . self::UNKNOWN));
        self::assertSame(204, $this->api('alice', 'POST', '/logout')->getStatusCode());
    }

    #[Test]
    public function logoutEndsTheSessionAtTheApplication(): void
    {
        $this->bootApi();
        $answer = $this->api('alice', 'POST', '/logout');
        self::assertSame([204, ''], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertSame(['session-alice'], $this->host->revoked);
        $out = $this->eventsNamed(VaultEvents::CLIENT_LOGGED_OUT);
        self::assertCount(1, $out);
        self::assertInstanceOf(VaultClientLoggedOutEvent::class, $out[0]);
        self::assertSame([$this->id('alice'), 'session-alice', 'desktop', 'request-1', true, null], [$out[0]->getUserId(), $out[0]->getTokenId(), $out[0]->getChannel(), $out[0]->getRequestId(), $out[0]->isRevoked(), $out[0]->getClientOrigin()]);
        self::assertError(401, 'invalid_token', $this->api('alice', 'GET', '/me'));
    }

    #[Test]
    public function theResolverIsAskedOnEveryRequestAndSeesNoSecretButTheToken(): void
    {
        $this->bootApi();
        $this->api('alice', 'GET', '/vaults');
        $this->api('alice', 'GET', '/vaults');
        self::assertCount(2, $this->host->asked);
        $request = $this->host->asked[1];
        self::assertSame(['GET', '/api/vault/v1/vaults', '192.0.2.1', 'org-1', 'request-1'], [$request->method, $request->path, $request->clientIp, $request->contextHeader, $request->requestId]);
        unset($this->host->sessions['token-alice']);
        self::assertError(401, 'invalid_token', $this->api('alice', 'GET', '/vaults'));
    }

    #[Test]
    public function aDenialNamesTheTargetOnlyWhenItLooksLikeAnId(): void
    {
        $this->bootApi();
        $this->api('alice', 'GET', '/items/' . self::UNKNOWN);
        $this->api('alice', 'GET', '/items/some-text');
        $events = array_map(static function (object $event): array {
            assert($event instanceof VaultClientDeniedEvent);

            return [$event->getUserId() !== '', $event->getTokenId(), $event->getChannel(), $event->getRoute(), $event->getRequestId(), $event->getError(), $event->getReason(), $event->getTargetId(), $event->getClientOrigin()?->contextKey];
        }, $this->eventsNamed(VaultEvents::CLIENT_DENIED));
        $common = [true, 'session-alice', 'desktop', 'item', 'request-1', 'not_found', 'not_found'];
        self::assertSame([[...$common, self::UNKNOWN, 'org-1'], [...$common, null, 'org-1']], $events);
    }

    #[Test]
    public function theApiIsAbsentUntilItIsConfigured(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $response = $this->api('alice', 'GET', '/me');
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertFalse($response->headers->has('X-Request-Id'));
        // What the schema tool and the migrations would create; the database may still have tables of other tests.
        $manager = self::hostManager($this->container);
        $tables  = array_map(static fn (Table $table): string => $table->getName(), (new SchemaTool($manager))->getSchemaFromMetadata($manager->getMetadataFactory()->getAllMetadata())->getTables());
        self::assertNotEmpty(array_filter($tables, static fn (string $table): bool => str_ends_with($table, 'vault_items')));
        self::assertSame([], array_values(array_filter($tables, static fn (string $table): bool => str_contains($table, 'client'))), 'no table');
    }
}
