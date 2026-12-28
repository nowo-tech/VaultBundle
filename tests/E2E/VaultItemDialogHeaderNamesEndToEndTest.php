<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\E2E;

use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Tests\App\BeaconDialogHeaderKernel;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\Security\TestScopeAccessResolver;
use Nowo\VaultBundle\Tests\E2E\Support\VaultWebTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2.12.0: with Beacon's header names (`nowo_ui_kit.remote_dialog.request_header: X-Beacon-Dialog`, redirect header
 * `X-Beacon-Redirect`) both item controllers (manage: new / edit / view; scope: new on the mount) answer the fragment
 * to `X-Beacon-Dialog: 1` only, vary on that header and answer a save with 204 + `X-Beacon-Redirect`.
 */
final class VaultItemDialogHeaderNamesEndToEndTest extends WebTestCase
{
    use VaultWebTestTrait;

    private const MOUNT = '/projects/7/vault';

    /** Placeholder secret values of the test items (never a credential). */
    private const FIXTURE = 'not-a-secret-fixture'; // ggignore: test placeholder, not a credential

    private const BEACON = ['HTTP_X_BEACON_DIALOG' => '1', 'HTTP_ACCEPT' => 'text/html'];

    protected static function getKernelClass(): string
    {
        return BeaconDialogHeaderKernel::class;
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

    public function testTheConfiguredHeaderNamesAreHonouredByBothControllers(): void
    {
        $client                                                                  = $this->bootClient();
        $alice                                                                   = $this->createUser('alice@example.com');
        TestScopeAccessResolver::$members[(string) $alice->getId()]['project-7'] = new VaultScopeAccess(VaultPermission::Admin, true, true, true);
        $client->loginUser($alice);
        $item = $this->createItem($alice, 'Mail', VaultItemType::Login, ['password' => self::FIXTURE . '-1']);

        foreach (['/tools/vault/items/new/login', '/tools/vault/items/' . $item->getId() . '/edit', '/tools/vault/items/' . $item->getId(), self::MOUNT . '/items/new/login'] as $url) {
            $crawler = $client->request('GET', $url, server: self::BEACON);
            self::assertResponseIsSuccessful($url);
            self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-item-dialog-content"]'), $url);
            self::assertContains('X-Beacon-Dialog', $client->getResponse()->getVary(), $url);
            self::assertStringNotContainsString('<html', (string) $client->getResponse()->getContent(), $url);

            // UiKit's default name is not the dialog header here: the page.
            $crawler = $client->request('GET', $url, server: ['HTTP_X_NOWO_DIALOG' => '1']);
            self::assertResponseIsSuccessful($url);
            self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-item-dialog-content"]'), $url);
            self::assertContains('X-Beacon-Dialog', $client->getResponse()->getVary(), $url);
        }

        foreach ([['/tools/vault/items/new/login', '/tools/vault/items'], [self::MOUNT . '/items/new/login', self::MOUNT], ['/tools/vault/items/' . $item->getId() . '/edit', '/tools/vault/items']] as [$url, $target]) {
            $crawler = $client->request('GET', $url, server: self::BEACON);
            $client->request('POST', $url, $crawler->filterXPath('//form[@id="vault-item-dialog-form"]')->form(['vault_item_form[title]' => 'Saved'])->getPhpValues(), server: self::BEACON);
            self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, $url);
            self::assertResponseHeaderSame('X-Beacon-Redirect', $target);
            self::assertFalse($client->getResponse()->headers->has('X-Nowo-Redirect'));
            self::assertContains('X-Beacon-Dialog', $client->getResponse()->getVary());
        }
    }
}
