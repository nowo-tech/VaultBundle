<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\TimeTrack;

use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\TimeTrackBundle;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Service\VaultItemCommandsInterface;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\TimeTrack\DocumentedExample;
use Nowo\VaultBundle\Tests\App\TimeTrack\TimeTrackHost;
use Nowo\VaultBundle\Tests\App\TimeTrack\TimeTrackKernel;
use Nowo\VaultBundle\Tests\App\TimeTrack\TimeTrackModules;
use Nowo\VaultBundle\Tests\Integration\Ports\VariantKernelSupport;
use Nowo\VaultBundle\ValueObject\VaultUserRef;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_keys;
use function assert;
use function class_exists;
use function is_string;
use function json_decode;
use function str_repeat;

/**
 * Audit ZOK-M1: the example of docs/USAGE.md with the real TimeTrackBundle (2.13 or later). CI installs it with
 * .github/ci/time-track.sh; without it the test skips.
 */
final class DocumentedTokenSourceTest extends KernelTestCase
{
    use VariantKernelSupport;

    private ContainerInterface $container;

    private TimeTrackHost $host;

    private TimeTrackModules $modules;

    private User $user;

    protected function setUp(): void
    {
        if (!class_exists(TimeTrackBundle::class)) {
            self::markTestSkipped('Needs nowo-tech/time-track-bundle ^2.13 (.github/ci/time-track.sh).');
        }
        self::bootKernel(['environment' => 'test', 'debug' => false]);
        $this->container = self::getContainer();
        self::resetSchema($this->container);
        $host = $this->container->get(TimeTrackHost::class);
        assert($host instanceof TimeTrackHost);
        $this->host = $host;
        $modules    = $this->container->get(TimeTrackModules::class);
        assert($modules instanceof TimeTrackModules);
        $this->modules = $modules;
        $this->user    = (new User())->setEmail('alice@example.com')->setPassword('x');
        self::hostManager($this->container)->persist($this->user);
        self::hostManager($this->container)->flush();
    }

    protected static function getKernelClass(): string
    {
        return TimeTrackKernel::class;
    }

    #[Test]
    public function aTokenOfTheVaultFamilyReadsAndOpensAnItem(): void
    {
        $id    = $this->item();
        $token = $this->token();
        self::assertSame([200, null], $this->ask($token, 'GET', '/me', null));
        self::assertSame([200, null], $this->ask($token, 'GET', '/items?vault=personal'));
        self::assertSame([403, 'recent_check_required'], $this->ask($token, 'POST', '/items/' . $id . '/reveal', body: '{"field":"password","purpose":"show"}'));
        $session = self::hostManager($this->container)->getRepository(ClientToken::class)->findAll()[0]->getId();
        $secret  = $this->host->prove((string) $this->user->getId(), (string) $session);
        self::assertSame([200, null], $this->ask($token, 'POST', '/items/' . $id . '/reveal', body: '{"field":"password","purpose":"show"}', check: $secret));
    }

    #[Test]
    public function anyOtherTokenIsInvalid(): void
    {
        $chat = $this->token('chat', ['chat:read']);
        foreach ([$chat, 'unknown', str_repeat('a', 64)] as $token) {
            self::assertSame([401, 'invalid_token'], $this->ask($token, 'GET', '/me'));
        }
    }

    /**
     * The module is a question of the organization the request names, not of the first one of the person.
     */
    #[Test]
    public function theModuleIsCheckedForTheContextOfTheRequest(): void
    {
        $id                  = $this->item();
        $token               = $this->token();
        $this->modules->open = ['org-a'];
        $reveal              = '{"field":"password","purpose":"show"}';
        foreach ([['GET', '/items?vault=personal', null], ['GET', '/items/' . $id, null], ['GET', '/me', null], ['POST', '/items/' . $id . '/reveal', $reveal]] as [$method, $path, $body]) {
            self::assertSame([403, 'module_forbidden'], $this->ask($token, $method, $path, 'org-b', $body), $path);
        }
        self::assertSame([200, null], $this->ask($token, 'GET', '/items?vault=personal', 'org-a'));

        $this->modules->open = ['org-b'];
        self::assertSame([200, null], $this->ask($token, 'GET', '/items?vault=personal', 'org-b'));
        self::assertSame([403, 'module_forbidden'], $this->ask($token, 'GET', '/items?vault=personal', 'org-a'));
        // An organization the person is not in: the same answer, and never the first one instead.
        self::assertSame([403, 'module_forbidden'], $this->ask($token, 'GET', '/items?vault=personal', 'org-z'));
        self::assertSame([403, 'module_forbidden'], $this->ask($token, 'GET', '/me', 'org-z'));
    }

    /**
     * Audit ZOK-L3: TimeTrackBundle does not name the person of a closed module, and the session ends all the same.
     */
    #[Test]
    public function aSignOutEndsTheSessionWhereTheModuleIsClosedOrTheContextUnknown(): void
    {
        foreach ([[[], 'org-a'], [['org-a'], 'org-b'], [['org-a', 'org-b'], 'org-z'], [['org-a', 'org-b'], 'org-a'], [['org-a', 'org-b'], null]] as [$open, $context]) {
            $this->modules->open = ['org-a', 'org-b'];
            $token               = $this->token();
            self::assertSame([200, null], $this->ask($token, 'GET', '/me'));
            $this->modules->open = $open;
            self::assertSame([204, null], $this->ask($token, 'POST', '/logout', $context));
            $this->modules->open = ['org-a', 'org-b'];
            self::assertSame([401, 'invalid_token'], $this->ask($token, 'GET', '/me'));
        }
    }

    /**
     * A token with the scopes the documented configuration offers.
     *
     * @param list<string>|null $scopes
     */
    private function token(string $family = 'vault', ?array $scopes = null): string
    {
        $scopes ??= array_keys(DocumentedExample::scopeFamilies()['vault']['scopes']);
        $tokens = $this->container->get('test.tokens');
        assert($tokens instanceof ClientAuthService);

        return $tokens->issueFamilyToken($this->user, ClientType::Desktop, 'credential', $family, $scopes)['token'];
    }

    private function item(): string
    {
        $items = $this->container->get('test.items');
        assert($items instanceof VaultItemCommandsInterface);

        return $items->create(VaultUserRef::ofId((string) $this->user->getId(), 'alice@example.com', ['ROLE_USER']), VaultItemType::Login, 'Mail', ['username' => 'name', 'password' => 'REDACTED-TEST'])->id;
    }

    /**
     * @return array{0: int, 1: string|null} status and error code
     */
    private function ask(string $token, string $method, string $path, ?string $context = 'org-a', ?string $body = null, ?string $check = null): array
    {
        $server = ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'];
        if ($context !== null) {
            $server['HTTP_X_VAULT_CONTEXT'] = $context;
        }
        if ($check !== null) {
            $server['HTTP_X_VAULT_CHECK'] = $check;
        }
        assert(self::$kernel instanceof KernelInterface);
        $response = self::$kernel->handle(Request::create('/api/vault/v1' . $path, $method, [], [], [], $server, $body));
        $answer   = json_decode((string) $response->getContent(), true);
        $error    = $answer['error'] ?? null;
        self::assertTrue($error === null || is_string($error));

        return [$response->getStatusCode(), $error];
    }
}
