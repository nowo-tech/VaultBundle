<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\E2E;

use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemCreateCheckEvent;
use Nowo\VaultBundle\Exception\VaultItemChangedException;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Service\VaultGrantService;
use Nowo\VaultBundle\Service\VaultItemCreator;
use Nowo\VaultBundle\Service\VaultItemUpdater;
use Nowo\VaultBundle\Service\VaultTrashService;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\EventSubscriber\ReadOnlyTitleSubscriber;
use Nowo\VaultBundle\Tests\App\ItemDialogKernel;
use Nowo\VaultBundle\Tests\App\Security\TestScopeAccessResolver;
use Nowo\VaultBundle\Tests\E2E\Support\VaultWebTestTrait;
use Nowo\VaultBundle\Tests\Support\GrantSeeder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_unique;
use function array_values;
use function sort;

/**
 * 2.12.0 (VA-ITEM-DIALOG) on the ItemDialogKernel: the item routes answer the UiKit remote dialog fragment to a request
 * with `X-Nowo-Dialog: 1` (new: every type, personal, scope fallback and host mount; edit; view), the page otherwise;
 * 422 re-renders, 204 + `X-Nowo-Redirect` after a save, the edit conflict as 422 + root error, `Vary` and the no-store
 * headers on every answer, and a fragment that never shows more than the page (parity).
 */
final class VaultItemDialogEndToEndTest extends WebTestCase
{
    use VaultWebTestTrait;

    private const SCOPE = 'project-7';

    /** Placeholder secret values of the test items (never a credential). */
    private const FIXTURE = 'not-a-secret-fixture'; // ggignore: test placeholder, not a credential

    private const MOUNT = '/projects/7/vault';

    private const DIALOG = ['HTTP_X_NOWO_DIALOG' => '1', 'HTTP_ACCEPT' => 'text/html'];

    protected static function getKernelClass(): string
    {
        return ItemDialogKernel::class;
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

    public function testNewItemOfEveryTypeAnswersTheFragmentToADialogRequestAndThePageOtherwise(): void
    {
        [$client] = $this->loggedIn();

        foreach (VaultItemType::cases() as $type) {
            $crawler = $client->request('GET', '/tools/vault/items/new/' . $type->value, server: self::DIALOG);
            self::assertResponseIsSuccessful($type->value);
            $this->assertDialogHeaders($client);
            $this->assertFragment($client, $crawler, form: true);
            self::assertSame('vault-item-dialog-form', $crawler->filterXPath('//button[@data-testid="vault-item-dialog-submit"]')->attr('form'));
            self::assertNotNull($crawler->filterXPath('//input[@name="vault_item_form[title]"]')->attr('autofocus'));

            $page = $client->request('GET', '/tools/vault/items/new/' . $type->value);
            self::assertResponseIsSuccessful();
            $this->assertDialogHeaders($client);
            self::assertStringContainsString('<html', (string) $client->getResponse()->getContent());
            self::assertCount(0, $page->filterXPath('//*[@data-testid="vault-item-dialog-content"]'));
            self::assertNull($page->filterXPath('//input[@name="vault_item_form[title]"]')->attr('autofocus'));
        }
    }

    public function testDialogSaveAnswers204WithTheListPathAndTheFlashShowsOnTheNextPage(): void
    {
        [$client, $alice] = $this->loggedIn();
        $folder           = $this->createFolder($alice, 'Work');

        // Invalid: 422, the fragment again with the field error.
        $crawler = $client->request('GET', '/tools/vault/items/new/login?folder=' . $folder->getId(), server: self::DIALOG);
        $form    = $this->dialogForm($crawler, ['vault_item_form[title]' => '']);
        $crawler = $client->request('POST', '/tools/vault/items/new/login?folder=' . $folder->getId(), $form->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertDialogHeaders($client);
        $this->assertFragment($client, $crawler, form: true);
        self::assertCount(0, $this->itemsOf($alice));

        // Valid: 204 + X-Nowo-Redirect (the list in the folder), no-store, nothing in the body.
        $form = $this->dialogForm($crawler, ['vault_item_form[title]' => 'Mail', 'vault_item_form[username]' => 'alice', 'vault_item_form[password]' => 'Redacted-Test-1']);
        $client->request('POST', '/tools/vault/items/new/login?folder=' . $folder->getId(), $form->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Nowo-Redirect', '/tools/vault/items?folder=' . $folder->getId());
        $this->assertDialogHeaders($client);
        self::assertSame('', (string) $client->getResponse()->getContent());
        self::assertCount(1, $this->itemsOf($alice));

        // The success flash shows on the page the dialog navigates to.
        $client->request('GET', '/tools/vault/items?folder=' . $folder->getId());
        self::assertStringContainsString($this->trans('vault.flash.item_created'), (string) $client->getResponse()->getContent());

        // The page keeps the 303 to the same list.
        $crawler = $client->request('GET', '/tools/vault/items/new/login');
        $client->submit($crawler->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form(['vault_item_form[title]' => 'Page']));
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects('/tools/vault/items');
        $this->assertDialogHeaders($client, fragment: false);
    }

    public function testEditAndViewFragments(): void
    {
        [$client, $alice] = $this->loggedIn();
        $item             = $this->createItem($alice, 'Mail', VaultItemType::Login, ['password' => self::FIXTURE . '-1']);

        $crawler = $client->request('GET', '/tools/vault/items/' . $item->getId() . '/edit', server: self::DIALOG);
        self::assertResponseIsSuccessful();
        $this->assertDialogHeaders($client);
        $this->assertFragment($client, $crawler, form: true);
        self::assertCount(1, $crawler->filterXPath('//*[@data-vault-reveal]'));
        self::assertCount(1, $crawler->filterXPath('//input[@name="vault_item_form[editToken]"]'));
        // No action attribute: UiKit posts the form to the URL loaded in the dialog.
        self::assertNull($crawler->filterXPath('//form[@id="vault-item-dialog-form"]')->attr('action'));

        $form = $this->dialogForm($crawler, ['vault_item_form[title]' => 'Mail 2']);
        $client->request('POST', '/tools/vault/items/' . $item->getId() . '/edit', $form->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Nowo-Redirect', '/tools/vault/items');
        $this->assertDialogHeaders($client);
        self::assertSame('Mail 2', $this->findItem($item->getId())?->getTitle());
        self::assertSame(self::FIXTURE . '-1', $this->payloadOf($item->getId())['password'] ?? null, 'an empty secret keeps the stored value');

        // View: read-only fragment, no form tag, Close only.
        $crawler = $client->request('GET', '/tools/vault/items/' . $item->getId(), server: self::DIALOG);
        self::assertResponseIsSuccessful();
        $this->assertDialogHeaders($client);
        $this->assertFragment($client, $crawler, form: false);
        self::assertSame($this->trans('vault.item_dialog.close'), $crawler->filterXPath('//*[@data-testid="vault-item-dialog-cancel"]')->text());
    }

    public function testAnEditConflictInADialogIs422WithARootErrorAndANewTokenAndNoFlash(): void
    {
        [$client, $alice] = $this->loggedIn();
        $item             = $this->createItem($alice, 'Mail', VaultItemType::Login, ['username' => 'old', 'password' => self::FIXTURE . '-1']);

        $stale    = $client->request('GET', '/tools/vault/items/' . $item->getId() . '/edit', server: self::DIALOG);
        $oldToken = $stale->filterXPath('//input[@name="vault_item_form[editToken]"]')->attr('value');
        $this->saveAsSomeoneElse($item->getId(), ['username' => 'old', 'password' => self::FIXTURE . '-2']);

        $form    = $this->dialogForm($stale, ['vault_item_form[title]' => 'Mail (stale)']);
        $crawler = $client->request('POST', '/tools/vault/items/' . $item->getId() . '/edit', $form->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('X-Error-Code', VaultItemChangedException::CODE);
        $this->assertDialogHeaders($client);
        $this->assertFragment($client, $crawler, form: true);
        self::assertStringContainsString($this->trans('vault.flash.item_changed'), $crawler->filterXPath('//*[@data-testid="vault-form-errors"]')->text());
        $newToken = $crawler->filterXPath('//input[@name="vault_item_form[editToken]"]')->attr('value');
        self::assertNotSame($oldToken, $newToken);
        self::assertSame('Mail', $this->findItem($item->getId())?->getTitle(), 'nothing of the stale save was written');

        // No flash was queued: the next page shows none.
        $client->request('GET', '/tools/vault/items');
        self::assertStringNotContainsString($this->trans('vault.flash.item_changed'), (string) $client->getResponse()->getContent());

        // The page keeps 409 + flash.
        $stale = $client->request('GET', '/tools/vault/items/' . $item->getId() . '/edit');
        $this->saveAsSomeoneElse($item->getId(), ['username' => 'old', 'password' => self::FIXTURE . '-3']);
        $client->submit($stale->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form(['vault_item_form[title]' => 'Mail (stale page)']));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertResponseHeaderSame('X-Error-Code', VaultItemChangedException::CODE);
        $this->assertDialogHeaders($client, fragment: false);
        self::assertStringContainsString('<html', (string) $client->getResponse()->getContent());
        self::assertStringContainsString($this->trans('vault.flash.item_changed'), (string) $client->getResponse()->getContent());
    }

    public function testABadCsrfTokenAndAnItemLimitAre422RootErrorsInTheDialog(): void
    {
        [$client, $alice] = $this->loggedIn();

        $crawler = $client->request('GET', '/tools/vault/items/new/login', server: self::DIALOG);
        $values  = $this->dialogForm($crawler, ['vault_item_form[title]' => 'Forged'])->getPhpValues();
        self::assertIsArray($values['vault_item_form']);
        $values['vault_item_form']['_token'] = 'forged';
        $crawler                             = $client->request('POST', '/tools/vault/items/new/login', $values, server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertDialogHeaders($client);
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-form-errors"]'));
        self::assertCount(0, $this->itemsOf($alice), 'nothing saved');

        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(VaultEvents::ITEM_CREATE_CHECK, static function (VaultItemCreateCheckEvent $event): void {
            $event->deny('plan_limit');
        });
        $crawler = $client->request('GET', '/tools/vault/items/new/login', server: self::DIALOG);
        $crawler = $client->request('POST', '/tools/vault/items/new/login', $this->dialogForm($crawler, ['vault_item_form[title]' => 'Over'])->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertDialogHeaders($client);
        $this->assertFragment($client, $crawler, form: true);
        self::assertStringContainsString($this->trans('vault.flash.item_create_denied'), $crawler->filterXPath('//*[@data-testid="vault-form-errors"]')->text());
        self::assertCount(0, $this->itemsOf($alice));
    }

    public function testAReadGrantGetsTheReadOnlyFragmentAndAPostIsForbidden(): void
    {
        [$client, $alice] = $this->loggedIn();
        $bob              = $this->createUser('bob@example.com');
        // A read grant opens the item with View (the read-only fragment); the edit route renders it read-only when the
        // host marks the item read-only (ReadOnlyTitleSubscriber) and refuses a submission.
        $item = $this->createItem($alice, ReadOnlyTitleSubscriber::PREFIX . 'Shared', VaultItemType::Login, ['password' => self::FIXTURE . '-1']);
        GrantSeeder::grant(self::getContainer()->get(VaultGrantService::class), VaultResourceType::Item, $item->getId(), GranteeType::User, (string) $bob->getId(), VaultPermission::Read, $this->managed($alice));
        $client->loginUser($bob);

        foreach (['', '/edit'] as $suffix) {
            $crawler = $client->request('GET', '/tools/vault/items/' . $item->getId() . $suffix, server: self::DIALOG);
            self::assertResponseIsSuccessful($suffix);
            $this->assertFragment($client, $crawler, form: false);
            self::assertStringNotContainsString(self::FIXTURE . '-1', (string) $client->getResponse()->getContent());
        }

        $client->request('POST', '/tools/vault/items/' . $item->getId() . '/edit', ['vault_item_form' => ['title' => 'Hijack']], server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(ReadOnlyTitleSubscriber::PREFIX . 'Shared', $this->findItem($item->getId())?->getTitle());
    }

    public function testTrashedItemsScopeMismatchesAndNonMembersAreDeniedInBothModes(): void
    {
        [$client, $alice] = $this->loggedIn();
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true), 'project-8');
        $trashed = $this->createItem($alice, 'Old');
        self::getContainer()->get(VaultTrashService::class)->moveItemToTrash($this->findItem($trashed->getId()) ?? $trashed, $this->managed($alice));
        $other = self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Other portal', 'project-8', []);
        unset(TestScopeAccessResolver::$members[(string) $alice->getId()]['project-8']);

        foreach ([[], self::DIALOG] as $server) {
            foreach (['/tools/vault/items/' . $trashed->getId(), '/tools/vault/items/' . $trashed->getId() . '/edit', self::MOUNT . '/items/' . $other->getId(), self::MOUNT . '/items/' . $other->getId() . '/edit', '/projects/8/vault/items/' . $other->getId(), '/projects/8/vault/items/new/login'] as $url) {
                $client->request('GET', $url, server: $server);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
            }
        }
    }

    public function testScopeNewItemOnTheFallbackRouteAndOnTheMount(): void
    {
        [$client, $alice] = $this->loggedIn();
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));

        $crawler = $client->request('GET', self::MOUNT . '/items/new/credit_card', server: self::DIALOG);
        self::assertResponseIsSuccessful();
        $this->assertDialogHeaders($client);
        $this->assertFragment($client, $crawler, form: true);
        $client->request('POST', self::MOUNT . '/items/new/credit_card', $this->dialogForm($crawler, ['vault_item_form[title]' => 'Card'])->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Nowo-Redirect', self::MOUNT);
        $this->assertDialogHeaders($client);

        // Invalid on the mount: 422 fragment.
        $crawler = $client->request('GET', self::MOUNT . '/items/new/login', server: self::DIALOG);
        $crawler = $client->request('POST', self::MOUNT . '/items/new/login', $this->dialogForm($crawler, ['vault_item_form[title]' => ''])->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertFragment($client, $crawler, form: true);

        // The fallback route (a POST is never redirected to the mount): the 204 points at the mount.
        $crawler = $client->request('GET', self::MOUNT . '/items/new/secure_note', server: self::DIALOG);
        $client->request('POST', '/tools/vault/scopes/' . self::SCOPE . '/items/new/secure_note', $this->dialogForm($crawler, ['vault_item_form[title]' => 'Note'])->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Nowo-Redirect', self::MOUNT);

        // Page mode on the mount: 303 to the mount.
        $crawler = $client->request('GET', self::MOUNT . '/items/new/login');
        $this->assertDialogHeaders($client, fragment: false);
        $client->submit($crawler->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form(['vault_item_form[title]' => 'Page']));
        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertResponseRedirects(self::MOUNT);

        // A scope item's edit in a dialog goes back to the mount.
        $item    = self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Runbook', self::SCOPE, ['password' => self::FIXTURE . '-p']);
        $crawler = $client->request('GET', self::MOUNT . '/items/' . $item->getId() . '/edit', server: self::DIALOG);
        $this->assertFragment($client, $crawler, form: true);
        $client->request('POST', self::MOUNT . '/items/' . $item->getId() . '/edit', $this->dialogForm($crawler, ['vault_item_form[title]' => 'Runbook 2'])->getPhpValues(), server: self::DIALOG);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Nowo-Redirect', self::MOUNT);
    }

    /**
     * Parity: for every item type with stored secrets, the fragment holds no stored secret value and marks the same secret
     * fields as the page (edit and view).
     */
    public function testTheFragmentNeverShowsMoreThanThePage(): void
    {
        [$client, $alice] = $this->loggedIn();

        foreach (VaultItemType::cases() as $type) {
            $payload = [];
            foreach (VaultItemFormData::secretPayloadFields($type) as $i => $field) {
                $payload[$field] = self::FIXTURE . '-' . $type->value . '-' . $i;
            }
            $item = $this->createItem($alice, 'Parity ' . $type->value, $type, $payload);

            foreach (['/edit', ''] as $suffix) {
                $url  = '/tools/vault/items/' . $item->getId() . $suffix;
                $page = $client->request('GET', $url);
                self::assertResponseIsSuccessful();
                $pageHtml   = (string) $client->getResponse()->getContent();
                $pageFields = $this->secretFields($page);
                $fragment   = $client->request('GET', $url, server: self::DIALOG);
                self::assertResponseIsSuccessful();
                $fragmentHtml = (string) $client->getResponse()->getContent();

                foreach ($payload as $value) {
                    self::assertStringNotContainsString($value, $pageHtml, $url);
                    self::assertStringNotContainsString($value, $fragmentHtml, $url);
                }
                self::assertNotSame([], $pageFields, $url);
                self::assertSame($pageFields, $this->secretFields($fragment), $url);
                // Same per-item reveal token as the page.
                self::assertSame($page->filterXPath('//*[@data-vault-reveal]')->attr('data-vault-reveal-url'), $fragment->filterXPath('//*[@data-vault-reveal]')->attr('data-vault-reveal-url'));
            }
        }
    }

    public function testOpenerPagesCarryOneShellAndRemoteOpenersThatKeepTheirHref(): void
    {
        [$client, $alice] = $this->loggedIn();
        $this->member($alice, new VaultScopeAccess(VaultPermission::Admin, true, true, true));
        $item = $this->createItem($alice, 'Mail');
        self::getContainer()->get(VaultItemCreator::class)->createInScope($this->managed($alice), VaultItemType::Login, 'Runbook', self::SCOPE, ['password' => 'x']);

        // Items list (page_actions header): the chooser's choices open the item dialog and replace the chooser.
        $crawler = $client->request('GET', '/tools/vault/items');
        self::assertCount(1, $crawler->filterXPath('//dialog[@id="vault-item-dialog"][@data-nowo-ui-remote-form]'));
        $choice = $crawler->filterXPath('//dialog[@id="vault-new-item-dialog"]//*[@data-testid="vault-new-login"]');
        self::assertSame('/tools/vault/items/new/login', $choice->attr('href'));
        self::assertSame('/tools/vault/items/new/login', $choice->attr('data-nowo-ui-dialog-src'));
        self::assertSame('vault-item-dialog', $choice->attr('data-nowo-ui-dialog-open'));
        self::assertSame('new', $choice->attr('data-vault-item-dialog-opener'));
        self::assertSame('dialog', $choice->attr('aria-haspopup'));
        self::assertNotNull($choice->attr('data-nowo-ui-dialog-replace'));
        self::assertNotNull($choice->attr('data-nowo-ui-dialog-form'));
        self::assertStringContainsString($this->trans('vault.type.login'), (string) $choice->attr('data-nowo-ui-dialog-title'));
        $edit = $crawler->filterXPath('//*[@data-vault-item-dialog-opener="edit"]');
        self::assertCount(1, $edit);
        self::assertSame('/tools/vault/items/' . $item->getId() . '/edit', $edit->attr('href'));
        self::assertSame($this->trans('vault.item_dialog.edit_title'), $edit->attr('data-nowo-ui-dialog-title'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-vault-item-dialog-opener="view"]'));

        // Home: the type links.
        $crawler = $client->request('GET', '/tools/vault');
        self::assertCount(1, $crawler->filterXPath('//dialog[@id="vault-item-dialog"]'));
        self::assertSame('/tools/vault/items/new/passport', $crawler->filterXPath('//*[@data-testid="vault-home-new-passport"]')->attr('data-nowo-ui-dialog-src'));

        // Scope list on the mount, shared list and health (view).
        foreach ([self::MOUNT, '/tools/vault/shared'] as $url) {
            $crawler = $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertCount(1, $crawler->filterXPath('//dialog[@id="vault-item-dialog"]'), $url);
        }
        $crawler = $client->request('GET', self::MOUNT);
        self::assertSame(self::MOUNT . '/items/new/login', $crawler->filterXPath('//dialog[@id="vault-new-item-dialog"]//*[@data-testid="vault-scope-new-login"]')->attr('data-nowo-ui-dialog-src'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-vault-item-dialog-opener="edit"][starts-with(@href, "' . self::MOUNT . '/items/")]'));
        // Health (once: a second report within the cooldown is 429): the rows' View opens the dialog (view: true).
        $crawler = $client->request('GET', self::MOUNT . '/health');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//dialog[@id="vault-item-dialog"]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-vault-item-dialog-opener="view"]'));
    }

    private function assertDialogHeaders(KernelBrowser $client, bool $fragment = true): void
    {
        $headers = $client->getResponse()->headers;
        self::assertContains('X-Nowo-Dialog', $client->getResponse()->getVary(), 'Vary on every answer');
        self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $headers->get('Cache-Control'));
        if ($fragment) {
            self::assertSame('no-cache', $headers->get('Pragma'));
            self::assertSame('0', $headers->get('Expires'));
            self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        }
    }

    private function assertFragment(KernelBrowser $client, Crawler $crawler, bool $form): void
    {
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('<html', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('text/html', (string) $client->getResponse()->headers->get('Content-Type'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-item-dialog-content"]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-nowo-ui-dialog-actions][@data-testid="vault-item-dialog-actions"]'));
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="vault-item-dialog-cancel"][@data-nowo-ui-dialog-close]'));
        self::assertCount($form ? 1 : 0, $crawler->filterXPath('//form[@id="vault-item-dialog-form"]'));
        self::assertCount($form ? 1 : 0, $crawler->filterXPath('//form'));
        self::assertCount($form ? 1 : 0, $crawler->filterXPath('//button[@data-testid="vault-item-dialog-submit"][@type="submit"]'));
    }

    /**
     * @param array<string, string> $values
     */
    private function dialogForm(Crawler $crawler, array $values): Form
    {
        return $crawler->filterXPath('//form[@id="vault-item-dialog-form"]')->form($values);
    }

    /**
     * @return list<string>
     */
    private function secretFields(Crawler $crawler): array
    {
        $fields = array_values(array_unique($crawler->filterXPath('//*[@data-vault-secret-field]')->each(static fn (Crawler $n): string => (string) $n->attr('data-vault-secret-field'))));
        sort($fields);

        return $fields;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function saveAsSomeoneElse(string $id, array $payload): void
    {
        $item = $this->findItem($id);
        self::assertInstanceOf(VaultItem::class, $item);
        self::getContainer()->get(VaultItemUpdater::class)->update($item, $item->getTitle(), $payload + ['websites' => ['https://example.com']], $item->getFolder());
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadOf(string $id): array
    {
        $item = $this->findItem($id);
        self::assertInstanceOf(VaultItem::class, $item);

        return self::getContainer()->get(VaultPayloadCryptographerInterface::class)->decrypt($item->getCiphertext());
    }

    private function trans(string $key): string
    {
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        return $translator->trans($key, [], 'NowoVaultBundle');
    }

    /**
     * @return array{0: KernelBrowser, 1: User}
     */
    private function loggedIn(): array
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $client->loginUser($alice);

        return [$client, $alice];
    }

    /**
     * @return list<VaultItem>
     */
    private function itemsOf(User $user): array
    {
        return self::getContainer()->get(VaultItemRepositoryInterface::class)->findByCreator($user);
    }

    private function member(User $user, VaultScopeAccess $access, string $scope = self::SCOPE): void
    {
        TestScopeAccessResolver::$members[(string) $user->getId()][$scope] = $access;
    }
}
