<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\E2E;

use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Service\VaultFolderService;
use Nowo\VaultBundle\Service\VaultItemCreator;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\ScopeMountsKernel;
use Nowo\VaultBundle\Tests\App\Security\TestScopeAccessResolver;
use Nowo\VaultBundle\Tests\E2E\Support\VaultWebTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use function str_repeat;

/**
 * 2.7 (Beacon VA-SCOPE-LAYOUT items 1–5 and CARD-PRIMARY item 3) on the ScopeMountsKernel: the scope pages mounted
 * under `/projects/{id}/vault`, every scope URL generated on the mount, the 301 from the fallback routes, the owner
 * context slot with the kit header hidden, the list toolbar with the folder dialog, the empty state (icon + host note),
 * the Password health action and the list card's copy of *New item*. Access stays the scope membership (deny 404).
 */
final class VaultScopeMountsEndToEndTest extends WebTestCase
{
    use VaultWebTestTrait;

    private const SCOPE = 'project-7';

    private const MOUNT = '/projects/7/vault';

    protected static function getKernelClass(): string
    {
        return ScopeMountsKernel::class;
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

    public function testEmptyMountedScopeListShowsTheOwnerContextAndTheIllustratedEmptyStateOnly(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));
        $client->loginUser($alice);

        $crawler = $client->request('GET', self::MOUNT);
        self::assertResponseIsSuccessful();
        self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
        $html = (string) $client->getResponse()->getContent();

        // Item 2: the owner context above the page; the kit header is hidden, its actions stay for the host menu.
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-scope-context"]//*[@data-testid="host-project-header"]'));
        self::assertStringContainsString('Project ' . self::SCOPE, $html);
        self::assertCount(0, $crawler->filterXPath('//h1[contains(., "Shared vault")]'), 'No kit page header.');
        $hostActions = $crawler->filterXPath('//*[@data-testid="host-action"]')->each(static fn ($n): string => $n->text());
        self::assertSame(['vault-new-item', 'vault-add-folder', 'vault-health-link'], $hostActions);
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-health-link"]'));

        // Item 4: no toolbar while empty and unfiltered; the lock icon and the host note under the empty state.
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-scope-toolbar"]'));
        self::assertCount(0, $crawler->filterXPath('//form[@role="search"]'));
        self::assertCount(1, $crawler->filterXPath('//*[contains(@class, "nowo-ui-empty--illustrated")]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-empty-note"]//*[@data-testid="host-empty-note"]'));
        // CARD-PRIMARY: the empty state carries the action, no card copy.
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-new-item-card"]'));

        // Item 3: the dialogs of the header actions stay on the page (the host menu opens them).
        self::assertCount(1, $crawler->filterXPath('//dialog[@id="vault-new-item-dialog"]'));
        $dialog = $crawler->filterXPath('//dialog[@id="vault-folder-dialog"]');
        self::assertCount(1, $dialog);
        self::assertSame(self::MOUNT . '/folders', $dialog->filterXPath('//form')->attr('action'));
        self::assertSame(self::MOUNT . '/items/new/login', $crawler->filterXPath('//*[@data-testid="vault-scope-new-login"]')->attr('href'));
    }

    public function testFoldersItemsAndListOnTheMount(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));
        $client->loginUser($alice);

        // Folder dialog form: CSRF checked, redirect to the mount.
        $client->request('POST', self::MOUNT . '/folders', ['_token' => 'forged', 'name' => 'Ops']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $client->request('POST', self::MOUNT . '/folders', ['_token' => $this->csrf($client, 'vault_scope_folder_create_' . self::SCOPE), 'name' => 'Ops']);
        self::assertResponseRedirects(self::MOUNT);
        $folders = self::getContainer()->get(VaultFolderService::class)->listForScope(self::SCOPE);
        self::assertCount(1, $folders);
        $folderId = $folders[0]->getId();

        // New item on the mount: back link and redirect on the mount.
        $crawler = $client->request('GET', self::MOUNT . '/items/new/login?folder=' . $folderId);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="host-project-header"]'));
        $form = $crawler->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form([
            'vault_item_form[title]'    => 'Stripe',
            'vault_item_form[password]' => 'MountSecret-Value-42',
        ]);
        $values                              = $form->getPhpValues();
        $values['vault_item_form']['folder'] = $folderId;
        $values['vault_item_form']['tags']   = ['prod'];
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects(self::MOUNT . '?folder=' . $folderId);

        $crawler = $client->request('GET', self::MOUNT);
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('MountSecret-Value-42', $html, 'No secret value in the list.');

        // Item 3: one toolbar card with folder chips, the search and tag chips, all on the mount.
        $toolbar = $crawler->filterXPath('//*[@data-testid="vault-scope-toolbar"]');
        self::assertCount(1, $toolbar);
        self::assertSame(self::MOUNT . '?folder=' . $folderId, $toolbar->filterXPath('//*[@data-testid="vault-folder"]/a')->attr('href'));
        self::assertSame(self::MOUNT, $toolbar->filterXPath('//form[@role="search"]')->attr('action'));
        $tagHref = (string) $toolbar->filterXPath('//*[@data-testid="vault-tag"]/a')->attr('href');
        self::assertStringStartsWith(self::MOUNT . '?tag=', $tagHref);
        self::assertCount(0, $crawler->filterXPath('//*[@data-vault-folder-toggle]'), 'No inline folder form toggle.');
        self::assertCount(0, $toolbar->filterXPath('//*[contains(@class, "nowo-ui-filters-collapse")]'), 'The search does not fold on its own.');

        // CARD-PRIMARY: New item again in the list card, same dialog, own testid.
        $card = $toolbar->filterXPath('//*[@data-testid="vault-new-item-card"]');
        self::assertCount(1, $card);
        self::assertSame('vault-new-item-dialog', $card->attr('aria-controls'));
        self::assertNull($card->attr('data-vault-card-primary'));

        // Catalogue and health on the mount; their back links too.
        $crawler = $client->request('GET', self::MOUNT . '/catalogue?type=login');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="host-project-header"]'));
        self::assertStringContainsString('href="' . self::MOUNT . '/catalogue?tag=', (string) $client->getResponse()->getContent());
        $crawler = $client->request('GET', self::MOUNT . '/health');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="host-project-header"]'));
        self::assertStringNotContainsString('MountSecret-Value-42', (string) $client->getResponse()->getContent());

        // Saving a scope item from its edit page goes back to the mount.
        $item    = self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Runbook', self::SCOPE, ['password' => 'p']);
        $crawler = $client->request('GET', '/tools/vault/items/' . $item->getId() . '/edit');
        $client->submit($crawler->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form(['vault_item_form[title]' => 'Runbook v2']));
        self::assertResponseRedirects(self::MOUNT);
    }

    public function testPagerLinksStayOnTheMount(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, create: true));
        $creator = self::getContainer()->get(VaultItemCreator::class);
        for ($i = 0; $i < 51; ++$i) {
            $creator->createInScope($this->managed($alice), VaultItemType::Login, 'Login ' . $i, self::SCOPE, ['password' => str_repeat('x', 3)]);
        }
        $client->loginUser($alice);

        $client->request('GET', self::MOUNT);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('#href="/projects/7/vault\?([^"]*&amp;)?page=2"#', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('_nowo_vault_scope_mount', (string) $client->getResponse()->getContent());
        $crawler = $client->request('GET', self::MOUNT . '?page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-scope-toolbar"]'), 'A later page is not "empty and unfiltered".');
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-health-link"]'));
    }

    public function testFallbackRoutesRedirectMembersOnlyAndRefusedMappingsAre404(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $bob    = $this->createUser('bob@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));
        $client->loginUser($alice);

        $client->request('GET', '/tools/vault/scopes/' . self::SCOPE . '?q=str&folder=f1');
        self::assertResponseStatusCodeSame(Response::HTTP_MOVED_PERMANENTLY);
        self::assertSame(self::MOUNT . '?folder=f1&q=str', $client->getResponse()->headers->get('Location'));
        foreach (['/items/new/login' => '/items/new/login', '/catalogue' => '/catalogue', '/health' => '/health'] as $from => $to) {
            $client->request('GET', '/tools/vault/scopes/' . self::SCOPE . $from);
            self::assertResponseStatusCodeSame(Response::HTTP_MOVED_PERMANENTLY, $from);
            self::assertSame(self::MOUNT . $to, $client->getResponse()->headers->get('Location'));
        }

        // A scope no mount serves keeps its fallback page.
        TestScopeAccessResolver::$members[(string) $alice->getId()]['org-1'] = new VaultScopeAccess(VaultPermission::Admin, create: true);
        $client->request('GET', '/tools/vault/scopes/org-1');
        self::assertResponseIsSuccessful();

        // The folder POST on the fallback route is not redirected (CSRF checked, back to the mount).
        $client->request('POST', '/tools/vault/scopes/' . self::SCOPE . '/folders', ['_token' => $this->csrf($client, 'vault_scope_folder_create_' . self::SCOPE), 'name' => 'Ops']);
        self::assertResponseRedirects(self::MOUNT);

        // Non-members get the deny status (404) on both routes: the mount of a scope is never revealed.
        $client->loginUser($bob);
        foreach (['/tools/vault/scopes/' . self::SCOPE, self::MOUNT, self::MOUNT . '/health', self::MOUNT . '/items/new/login'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
        }

        // Refused mapping, invalid scope key and an id that fails the mount requirement: 404.
        $client->loginUser($alice);
        foreach (['/projects/0/vault', '/projects/13/vault', '/projects/abc/vault'] as $url) {
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
        }
    }

    public function testMemberWithoutCreateOrHealthGetsNoHeaderActionsAndNoCardCopy(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $bob    = $this->createUser('bob@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, create: true));
        $this->member($bob, new VaultScopeAccess(VaultPermission::Read));
        self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Stripe', self::SCOPE, ['password' => 'p']);
        $client->loginUser($bob);

        $crawler = $client->request('GET', self::MOUNT);
        self::assertResponseIsSuccessful();
        self::assertSame([], $crawler->filterXPath('//*[@data-testid="host-action"]')->each(static fn ($n): string => $n->text()));
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-new-item-card"]'));
        self::assertCount(0, $crawler->filterXPath('//dialog[@id="vault-folder-dialog"]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-scope-toolbar"]'));
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-scope-toolbar"]//*[@data-testid="vault-folders"]'), 'No folder chips without folders.');

        $client->request('GET', self::MOUNT . '/items/new/login');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $client->request('POST', self::MOUNT . '/folders', ['_token' => $this->csrf($client, 'vault_scope_folder_create_' . self::SCOPE), 'name' => 'Ops']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $client->request('GET', self::MOUNT . '/health');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testPersonalItemsListDrawsTheCardCopyOfNewItem(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $client->loginUser($alice);

        $crawler = $client->request('GET', '/tools/vault/items');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-new-item-card"]'), 'Empty list: the empty state carries it.');

        $this->createItem($alice, 'Mine', VaultItemType::Login, ['password' => 'p']);
        $crawler = $client->request('GET', '/tools/vault/items');
        self::assertResponseIsSuccessful();
        $card = $crawler->filterXPath('//*[@data-testid="vault-new-item-card"]');
        self::assertCount(1, $card);
        self::assertSame('vault-new-item-dialog', $card->attr('aria-controls'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-new-item"][@data-vault-card-primary]'), 'The header entry carries the interim mark.');
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-scope-context"]'), 'No owner context on personal pages.');
    }

    private function member(User $user, VaultScopeAccess $access): void
    {
        TestScopeAccessResolver::$members[(string) $user->getId()][self::SCOPE] = $access;
    }
}
