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
        self::assertSame(['vault-new-item', 'vault-add-folder', 'vault-share-secret', 'vault-health-link'], $hostActions);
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
            'vault_item_form[title]'    => 'Acme portal',
            'vault_item_form[password]' => 'not-a-secret-fixture-42',
        ]);
        $values                              = $form->getPhpValues();
        $values['vault_item_form']['folder'] = $folderId;
        $values['vault_item_form']['tags']   = ['prod'];
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects(self::MOUNT . '?folder=' . $folderId);

        $crawler = $client->request('GET', self::MOUNT);
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('not-a-secret-fixture-42', $html, 'No secret value in the list.');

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
        self::assertStringNotContainsString('not-a-secret-fixture-42', (string) $client->getResponse()->getContent());

        // Saving a scope item from its edit page goes back to the mount.
        $item    = self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Runbook', self::SCOPE, ['password' => 'not-a-secret-fixture-p']);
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
        self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Acme portal', self::SCOPE, ['password' => 'not-a-secret-fixture-p']);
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

        $this->createItem($alice, 'Mine', VaultItemType::Login, ['password' => 'not-a-secret-fixture-p']);
        $crawler = $client->request('GET', '/tools/vault/items');
        self::assertResponseIsSuccessful();
        $card = $crawler->filterXPath('//*[@data-testid="vault-new-item-card"]');
        self::assertCount(1, $card);
        self::assertSame('vault-new-item-dialog', $card->attr('aria-controls'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-new-item"][@data-vault-card-primary]'), 'The header entry carries the interim mark.');
        self::assertCount(0, $crawler->filterXPath('//*[@data-testid="vault-scope-context"]'), 'No owner context on personal pages.');
    }

    public function testShareSecretActionIsGatedByCreateAndPointsToTheHostRoute(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $bob    = $this->createUser('bob@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, create: true));
        $this->member($bob, new VaultScopeAccess(VaultPermission::Read));

        $client->loginUser($alice);
        $crawler = $client->request('GET', self::MOUNT);
        self::assertContains('vault-share-secret', $crawler->filterXPath('//*[@data-testid="host-action"]')->each(static fn ($n): string => $n->text()));

        $client->loginUser($bob);
        $crawler = $client->request('GET', self::MOUNT);
        self::assertResponseIsSuccessful();
        self::assertNotContains('vault-share-secret', $crawler->filterXPath('//*[@data-testid="host-action"]')->each(static fn ($n): string => $n->text()));
    }

    public function testItemPagesStayOnTheMountAndNeverCrossScopes(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true), 'project-8');
        $creator  = self::getContainer()->get(VaultItemCreator::class);
        $mine     = $creator->createInScope($this->managed($alice), VaultItemType::Login, 'Acme portal', self::SCOPE, ['password' => 'not-a-secret-fixture-p']);
        $other    = $creator->createInScope($this->managed($alice), VaultItemType::Login, 'Other portal', 'project-8', ['password' => 'not-a-secret-fixture-p']);
        $personal = $this->createItem($alice, 'Personal', VaultItemType::Login, ['password' => 'not-a-secret-fixture-p']);
        unset(TestScopeAccessResolver::$members[(string) $alice->getId()]['project-8']);
        $client->loginUser($alice);

        // The list links the item on the mount; its view and edit pages carry the owner context.
        $crawler = $client->request('GET', self::MOUNT);
        self::assertSame(self::MOUNT . '/items/' . $mine->getId(), $crawler->filterXPath('//a[normalize-space(.)="Acme portal"]')->attr('href'));
        $crawler = $client->request('GET', self::MOUNT . '/items/' . $mine->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="host-project-header"]'));
        self::assertStringNotContainsString('not-a-secret-fixture-p', (string) $client->getResponse()->getContent());
        $crawler = $client->request('GET', self::MOUNT . '/items/' . $mine->getId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="host-project-header"]'));
        $client->submit($crawler->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form(['vault_item_form[title]' => 'Acme portal 2']));
        self::assertResponseRedirects(self::MOUNT);

        // An item of another scope (or a personal one) is not found on this mount, even with a scope in the query.
        foreach ([$other, $personal] as $item) {
            foreach (['', '/edit'] as $suffix) {
                $client->request('GET', self::MOUNT . '/items/' . $item->getId() . $suffix . '?scope=project-8');
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $item->getId() . $suffix);
            }
        }
        $client->request('POST', self::MOUNT . '/items/' . $other->getId() . '/edit', ['vault_item_form' => ['title' => 'Hijack']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $client->request('GET', self::MOUNT . '/items/00000000-0000-4000-8000-000000000000');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // A non-member of the item's own mount gets the deny status, never the item.
        $client->request('GET', '/projects/8/vault/items/' . $other->getId());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testFallbackRedirectFollowsThePagesOwnPermissionCheck(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        // A member without the catalogue, health and create rights: denied (404), not redirected.
        $this->member($alice, new VaultScopeAccess(VaultPermission::Read));
        $client->loginUser($alice);
        foreach (['/catalogue', '/health', '/items/new/login'] as $path) {
            $client->request('GET', '/tools/vault/scopes/' . self::SCOPE . $path);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $path);
        }
    }

    private function member(User $user, VaultScopeAccess $access, string $scope = self::SCOPE): void
    {
        TestScopeAccessResolver::$members[(string) $user->getId()][$scope] = $access;
    }
}
