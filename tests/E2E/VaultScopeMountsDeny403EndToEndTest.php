<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\E2E;

use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\ScopeMountsDeny403Kernel;
use Nowo\VaultBundle\Tests\App\Security\TestScopeAccessResolver;
use Nowo\VaultBundle\Tests\E2E\Support\VaultWebTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use function array_unique;
use function array_values;

/**
 * ZKK-L1: with the default `security.deny_status` (403) a mount whose resolver refuses the route parameters (an unknown
 * project) answers exactly like a non-member of an existing one, so the status never tells whether the id exists. An
 * anonymous request is handled by the firewall (no 404 oracle either).
 */
final class VaultScopeMountsDeny403EndToEndTest extends WebTestCase
{
    use VaultWebTestTrait;

    protected static function getKernelClass(): string
    {
        return ScopeMountsDeny403Kernel::class;
    }

    protected function setUp(): void
    {
        StaticTestClock::reset();
        TestScopeAccessResolver::$members = [];
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::ensureKernelShutdown();
    }

    public function testUnknownIdAndNonMemberGetTheSameStatus(): void
    {
        $client                                                                  = $this->bootClient();
        $alice                                                                   = $this->createUser('alice@example.com');
        TestScopeAccessResolver::$members[(string) $alice->getId()]['project-7'] = new VaultScopeAccess(VaultPermission::Admin, create: true);
        $client->loginUser($alice);

        // 0 is refused by the resolver, 13 maps to an invalid scope key, 2 is a project alice does not belong to.
        $statuses = [];
        foreach (['/projects/0/vault', '/projects/13/vault', '/projects/2/vault', '/projects/0/vault/health', '/projects/2/vault/health', '/projects/0/vault/items/00000000-0000-4000-8000-000000000000'] as $url) {
            $client->request('GET', $url);
            $statuses[$url] = $client->getResponse()->getStatusCode();
        }
        self::assertSame([Response::HTTP_FORBIDDEN], array_values(array_unique($statuses)), 'Unknown and foreign ids look the same.');

        $client->request('GET', '/projects/7/vault');
        self::assertResponseIsSuccessful();
    }

    public function testAnonymousRequestsDoNotTellKnownFromUnknownIds(): void
    {
        $client = $this->bootClient();

        $statuses = [];
        foreach (['/projects/0/vault', '/projects/2/vault', '/projects/7/vault', '/projects/abc/vault'] as $url) {
            $client->request('GET', $url);
            $statuses[$url] = $client->getResponse()->getStatusCode();
        }
        // Ids that fail the route requirement are plain 404 (no route); mapped or refused ids are alike.
        self::assertSame($statuses['/projects/0/vault'], $statuses['/projects/2/vault']);
        self::assertSame($statuses['/projects/0/vault'], $statuses['/projects/7/vault']);
        self::assertNotSame(Response::HTTP_NOT_FOUND, $statuses['/projects/0/vault']);
    }

    public function testUserWithoutVaultAccessGetsAccessDeniedOnARefusedMapping(): void
    {
        $client = $this->bootClient();
        $client->request('GET', '/tools/vault/items');
        $expected = $client->getResponse()->getStatusCode();

        $client->request('GET', '/projects/0/vault');
        self::assertResponseStatusCodeSame($expected);
    }
}
