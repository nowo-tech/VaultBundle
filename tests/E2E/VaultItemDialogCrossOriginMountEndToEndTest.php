<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\E2E;

use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Service\VaultItemCreator;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\HttpsMountDialogKernel;
use Nowo\VaultBundle\Tests\App\Security\TestScopeAccessResolver;
use Nowo\VaultBundle\Tests\E2E\Support\VaultWebTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use function array_map;

/**
 * 2.12.0 (ZRK-L2): the list route of the project mount is https-only, so after a save on the mount (an http request)
 * the router generates an absolute `https://` URL: another origin. The save is committed and the answer never fails:
 * the page gets the pre-2.12 redirect to that URL (303), the dialog a 204 to the vault index (a same-origin path), never
 * to the cross-origin URL.
 */
final class VaultItemDialogCrossOriginMountEndToEndTest extends WebTestCase
{
    use VaultWebTestTrait;

    private const MOUNT = '/projects/7/vault';

    private const LIST_URL = 'https://localhost/projects/7/vault';

    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1', 'HTTP_ACCEPT' => 'text/html'];

    protected static function getKernelClass(): string
    {
        return HttpsMountDialogKernel::class;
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

    public function testASaveOnAMountWithAnotherOriginNeverFailsAndTheDialogStaysSameOrigin(): void
    {
        [$client, $alice] = $this->member();

        // New on the mount (VaultScopeController): the dialog goes to the vault index, the page to the generated URL.
        foreach ([['Dialog new', self::DIALOG, '/tools/vault'], ['Page new', [], null]] as [$title, $server, $dialogTarget]) {
            $this->save($client, self::MOUNT . '/items/new/login', $title, $server, $dialogTarget);
        }

        // Edit on the mount (VaultManageController, scope item): same rule.
        $item = self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Runbook', 'project-7', []);
        foreach ([['Dialog edit', self::DIALOG, '/tools/vault'], ['Page edit', [], null]] as [$title, $server, $dialogTarget]) {
            $this->save($client, self::MOUNT . '/items/' . $item->getId() . '/edit', $title, $server, $dialogTarget);
        }

        // Every save is committed (the last edit wins).
        $titles = array_map(static fn (VaultItem $i): string => $i->getTitle(), $this->vaultManager()->getRepository(VaultItem::class)->findAll());
        self::assertContains('Dialog new', $titles);
        self::assertContains('Page new', $titles);
        self::assertSame('Page edit', $this->findItem($item->getId())?->getTitle());
    }

    /**
     * @param array<string, string> $server
     */
    private function save(KernelBrowser $client, string $url, string $title, array $server, ?string $dialogTarget): void
    {
        $crawler = $client->request('GET', $url, server: $server);
        self::assertResponseIsSuccessful($url);
        $form = $crawler->filterXPath($dialogTarget !== null ? '//form[@id="vault-item-dialog-form"]' : '//form[.//input[@name="vault_item_form[title]"]]')->form(['vault_item_form[title]' => $title]);
        $client->request('POST', $url, $form->getPhpValues(), server: $server);
        $response = $client->getResponse();
        self::assertContains('X-Nowo-Dialog', $response->getVary(), $url);
        if ($dialogTarget !== null) {
            self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, $url);
            self::assertResponseHeaderSame('X-Nowo-Redirect', $dialogTarget);
            self::assertFalse($response->headers->has('Location'));

            return;
        }
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER, $url);
        self::assertSame(self::LIST_URL, $response->headers->get('Location'), 'the page keeps the pre-2.12 redirect');
        self::assertFalse($response->headers->has('X-Nowo-Redirect'));
    }

    /**
     * @return array{0: KernelBrowser, 1: User}
     */
    private function member(): array
    {
        $client                                                                  = $this->bootClient();
        $alice                                                                   = $this->createUser('alice@example.com');
        TestScopeAccessResolver::$members[(string) $alice->getId()]['project-7'] = new VaultScopeAccess(VaultPermission::Admin, true, true, true);
        $client->loginUser($alice);

        return [$client, $alice];
    }
}
