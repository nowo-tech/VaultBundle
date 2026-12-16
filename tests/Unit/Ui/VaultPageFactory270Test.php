<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Ui;

use DateTimeImmutable;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\VaultBundle\Dto\VaultCataloguePage;
use Nowo\VaultBundle\Dto\VaultHealthItemResult;
use Nowo\VaultBundle\Dto\VaultHealthReport;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Routing\VaultScopeRouteResolverInterface;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Tests\Stub\TestUser;
use Nowo\VaultBundle\Tests\Support\PageFixtures;
use Nowo\VaultBundle\Ui\VaultPageFactory;
use Nowo\VaultBundle\Ui\VaultPages;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_map;
use function array_values;
use function http_build_query;

/**
 * 2.7 (Beacon VA-SCOPE-LAYOUT items 2–5, CARD-PRIMARY item 3): header actions of the scope list, the empty state, the
 * interim card copy of *New item* and the scope page options in the page context.
 */
final class VaultPageFactory270Test extends TestCase
{
    public function testScopeListHeaderActionsFollowTheMemberAndTheToolbar(): void
    {
        $routes  = PageFixtures::routes();
        $factory = PageFixtures::factory(PageFixtures::scopeLayoutPages());

        $full = $factory->scopeItems($routes, 'org-1', [], [], [], new FormView(), null, true, 'f1', true);
        self::assertSame(['vault-new-item', 'vault-add-folder', 'vault-health-link'], $this->testIds($full->header->actions));
        self::assertSame(VaultPages::FOLDER_DIALOG, $full->header->actions[1]->dialogId);
        self::assertSame('/nowo_vault_health?scope=org-1', $full->header->actions[2]->href);
        self::assertSame('lock', $full->empty?->icon);
        self::assertFalse($full->filtersFold, 'The search does not fold inside the toolbar.');
        self::assertSame('/nowo_vault_scope_items?scope=org-1', $full->filtersClearHref);

        $reader = $factory->scopeItems($routes, 'org-1', [], [], [], new FormView(), null, false, null);
        self::assertSame([], $reader->header->actions);

        // Default options: the 2.6 type buttons, no Add folder, the search folds as the theme says.
        $default = PageFixtures::factory()->scopeItems($routes, 'org-1', [], [], [], new FormView(), null, true, null, true);
        self::assertCount(9, $default->header->actions);
        self::assertSame('vault-health-link', $default->header->actions[8]->attributes['data-testid']);
        self::assertNull($default->filtersFold);
    }

    public function testNewItemEntryIsTheUiKitCardPrimaryActionOnlyWhileTheListHasRows(): void
    {
        $routes  = PageFixtures::routes();
        $factory = PageFixtures::factory(new VaultPages(headerActions: VaultPages::HEADER_ACTIONS_PAGE_ACTIONS));
        $item    = new VaultItem(VaultItemType::Login, 'Own', new TestUser(), 'c');

        $empty = $factory->items($routes, [], [], [], new FormView(), null, null, null);
        self::assertFalse($empty->header->actions[0]->cardPrimary, 'An empty list has its own New item in the empty state.');
        self::assertTrue($empty->cardPrimaryAction);

        $page = $factory->items($routes, [$item], [], [], new FormView(), null, null, null);
        self::assertTrue($page->header->actions[0]->cardPrimary);
        self::assertTrue($page->cardPrimaryAction);
        self::assertFalse($page->empty?->action?->cardPrimary ?? false);
        self::assertSame('vault-new-item-card', $page->header->actions[0]->cardCopyAttributes()['data-testid']);

        // Buttons mode (default): the per-type buttons are not marked.
        $buttons = PageFixtures::factory()->items($routes, [$item], [], [], new FormView(), null, null, null);
        self::assertFalse($buttons->header->actions[0]->cardPrimary);
    }

    /**
     * @group legacy
     */
    public function testDeprecatedCardPrimaryActionStillBuildsTheCopy(): void
    {
        $factory = PageFixtures::factory(new VaultPages(headerActions: VaultPages::HEADER_ACTIONS_PAGE_ACTIONS));
        $page    = $factory->items(PageFixtures::routes(), [new VaultItem(VaultItemType::Login, 'Own', new TestUser(), 'c')], [], [], new FormView(), null, null, null);

        $copy = @$factory->cardPrimaryAction($page);
        self::assertInstanceOf(Action::class, $copy);
        self::assertSame('vault-new-item-card', $copy->attributes['data-testid']);
        self::assertSame('primary', $copy->variant);
        self::assertSame(VaultPages::NEW_ITEM_DIALOG, $copy->dialogId);

        $bare = new ListPage(new PageHeader('t', null, [new Action('custom', 'x')]), []);
        self::assertNull(@$factory->cardPrimaryAction($bare));
    }

    public function testScopeOptionsReachThePageContext(): void
    {
        $context = PageFixtures::factory(PageFixtures::scopeLayoutPages(false))->context([]);

        self::assertSame(PageFixtures::SCOPE_CONTEXT_TEMPLATE, $context['nowo_vault_scope_context_template']);
        self::assertFalse($context['nowo_vault_scope_page_header']);
        self::assertTrue($context['nowo_vault_scope_list_toolbar']);
        self::assertSame(PageFixtures::EMPTY_NOTE_TEMPLATE, $context['nowo_vault_empty_note_template']);
        self::assertTrue(PageFixtures::scopeLayoutPages()->scopeListToolbar());
        self::assertFalse((new VaultPages())->scopeListToolbar());

        $blank = (new VaultPages(scopeContextTemplate: '', emptyNoteTemplate: ''))->context([]);
        self::assertNull($blank['nowo_vault_scope_context_template']);
        self::assertNull($blank['nowo_vault_empty_note_template']);
    }

    public function testScopeUrlsWithoutTheGeneratorUseTheFallbackRoutes(): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $name, array $parameters = []): string => $name . '|' . http_build_query($parameters));
        $factory = new VaultPageFactory($urls);
        $routes  = PageFixtures::routes();

        $page = $factory->catalogue($routes, 'org-1', new VaultCataloguePage([], 0, 1, 50), new FormView(), $factory->pagination('x', 1, 50, 0));
        self::assertSame('nowo_vault_catalogue|scope=org-1', $page->filtersClearHref);
        self::assertSame('nowo_vault_scope_items|scope=org-1', $page->header->back?->href);
        self::assertSame('nowo_vault_scope_item_new|scope=org-1&type=login&folder=f1', $factory->itemTypeActions($routes, 'org-1', 'f1')[0]->href);

        $mounted = new VaultPageFactory($urls, new VaultPages(), new VaultScopeUrlGenerator($urls));
        self::assertSame('nowo_vault_scope_item_new|scope=org-1&type=login', $mounted->itemTypeActions($routes, 'org-1', null)[0]->href);
    }

    public function testShareSecretActionNeedsTheHostRouteAndTheCreateRight(): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $name, array $parameters = []): string => '/' . $name . '?' . http_build_query($parameters));
        $routes = PageFixtures::routes();
        $on     = new VaultPageFactory($urls, new VaultPages(shareSecretRoute: 'host_share_secret'));

        $page = $on->scopeItems($routes, 'org-1', [], [], [], new FormView(), null, true, null, true);
        self::assertContains('vault-share-secret', $this->testIds($page->header->actions));
        $share = array_values(array_filter($page->header->actions, static fn (Action $a): bool => ($a->attributes['data-testid'] ?? null) === 'vault-share-secret'))[0];
        self::assertSame('/host_share_secret?', $share->href);

        // Gated by create; off by default and with an empty route name.
        self::assertNotContains('vault-share-secret', $this->testIds($on->scopeItems($routes, 'org-1', [], [], [], new FormView(), null, false, null)->header->actions));
        self::assertNotContains('vault-share-secret', $this->testIds(PageFixtures::factory()->scopeItems($routes, 'org-1', [], [], [], new FormView(), null, true, null)->header->actions));
        self::assertNull((new VaultPages(shareSecretRoute: ''))->shareSecretRoute());
        self::assertSame('host_share_secret', (new VaultPages(shareSecretRoute: 'host_share_secret'))->shareSecretRoute());
    }

    public function testScopeItemLinksUseTheMountOrTheItemsOwnRoute(): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $name, array $parameters = []): string => $name . '|' . http_build_query($parameters));
        $routes = PageFixtures::routes();
        $id     = '00000000-0000-4000-8000-000000000001';
        $report = new VaultHealthReport(VaultOwner::scope('org-1'), new DateTimeImmutable('2026-11-05 12:00:00'), 1, 0, [new VaultHealthItemResult($id, 'Mail', false, [], null, false, 3, null)]);

        $plain = (new VaultPageFactory($urls))->health($routes, 'org-1', $report);
        self::assertSame('nowo_vault_item_view|id=' . $id, $plain->rowActions($report->items[0])[0]->href);

        $resolver = new class implements VaultScopeRouteResolverInterface {
            public function scopeFor(array $parameters): string
            {
                return 'org-' . ($parameters['id'] ?? '');
            }

            public function parametersFor(string $scope): ?array
            {
                return $scope === 'org-1' ? ['id' => 1] : null;
            }
        };
        $generator = new VaultScopeUrlGenerator($urls, [['prefix' => '/o/{id}/vault', 'name_prefix' => 'org_vault', 'resolver' => 'r', 'requirements' => []]], new ServiceLocator(['r' => static fn (): VaultScopeRouteResolverInterface => $resolver]));
        $mounted   = (new VaultPageFactory($urls, new VaultPages(), $generator))->health($routes, 'org-1', $report);
        self::assertSame('org_vault_item_view|id=1&itemId=' . $id, $mounted->rowActions($report->items[0])[0]->href);
    }

    /**
     * @param array<int|string, Action> $actions
     *
     * @return list<string>
     */
    private function testIds(array $actions): array
    {
        return array_values(array_map(static fn (Action $action): string => (string) ($action->attributes['data-testid'] ?? ''), $actions));
    }
}
