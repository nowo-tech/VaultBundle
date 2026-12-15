<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Ui;

use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\VaultBundle\Dto\VaultCataloguePage;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Tests\Support\PageFixtures;
use Nowo\VaultBundle\Ui\VaultPageFactory;
use Nowo\VaultBundle\Ui\VaultPages;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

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

    public function testCardPrimaryCopyOfTheMarkedNewItemEntry(): void
    {
        $routes  = PageFixtures::routes();
        $factory = PageFixtures::factory(new VaultPages(headerActions: VaultPages::HEADER_ACTIONS_PAGE_ACTIONS));
        $page    = $factory->items($routes, [], [], [], new FormView(), null, null, null);

        self::assertTrue($page->header->actions[0]->attributes[VaultPages::CARD_PRIMARY_ATTRIBUTE]);
        self::assertArrayNotHasKey(VaultPages::CARD_PRIMARY_ATTRIBUTE, $page->empty?->action?->attributes ?? [], 'The empty-state action is not marked.');

        $copy = $factory->cardPrimaryAction($page);
        self::assertInstanceOf(Action::class, $copy);
        self::assertSame('vault-new-item-card', $copy->attributes['data-testid']);
        self::assertArrayNotHasKey(VaultPages::CARD_PRIMARY_ATTRIBUTE, $copy->attributes);
        self::assertSame('primary', $copy->variant);
        self::assertSame(VaultPages::NEW_ITEM_DIALOG, $copy->dialogId);
        self::assertSame($page->header->actions[0]->label, $copy->label);
        self::assertSame($copy->attributes, $factory->context(['page' => $page])['nowo_vault_card_primary']?->attributes);

        // Without a test id the copy still gets one; unmarked actions are skipped.
        $bare = new ListPage(new PageHeader('t', null, [new Action('custom', 'x'), new Action('create', 'New', '/new', attributes: [VaultPages::CARD_PRIMARY_ATTRIBUTE => true])]), []);
        self::assertSame('vault-card-primary-card', $factory->cardPrimaryAction($bare)?->attributes['data-testid']);

        // Buttons mode (default): nothing marked, no copy.
        $buttons = PageFixtures::factory();
        self::assertNull($buttons->cardPrimaryAction($buttons->items($routes, [], [], [], new FormView(), null, null, null)));
        self::assertNull($buttons->context(['page' => 1])['nowo_vault_card_primary']);
        self::assertSame('kept', $buttons->context(['page' => $page, 'nowo_vault_card_primary' => 'kept'])['nowo_vault_card_primary']);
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
