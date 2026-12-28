<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Ui;

use DateTimeImmutable;
use Nowo\UiKitBundle\View\Action;
use Nowo\VaultBundle\Dto\VaultHealthItemResult;
use Nowo\VaultBundle\Dto\VaultHealthReport;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Tests\Stub\TestUser;
use Nowo\VaultBundle\Tests\Support\PageFixtures;
use Nowo\VaultBundle\Ui\VaultPageFactory;
use Nowo\VaultBundle\Ui\VaultPages;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_map;

/**
 * 2.12.0 (`web_ui.item_form_dialog`): the create / edit / view actions become remote dialog openers only when the option
 * (and, for View, `view`) is on; their href never changes; the type chooser's choices replace the chooser.
 */
final class VaultPageFactory2120Test extends TestCase
{
    public function testNoOpenerAttributesWhileTheOptionIsOff(): void
    {
        $factory = PageFixtures::factory(new VaultPages(headerActions: 'page_actions'), $this->translator());
        $routes  = PageFixtures::routes();
        $item    = new VaultItem(VaultItemType::Login, 'Own', new TestUser(), 'c');
        $page    = $factory->items($routes, [$item], [], [], new FormView(), null, null, null);

        foreach ([...$factory->itemTypeActions($routes, null, null), ...$page->rowActions($item, 0), ...$factory->newItemChoices($factory->itemTypeActions($routes, null, null))] as $action) {
            self::assertArrayNotHasKey('data-nowo-ui-dialog-src', $action->attributes);
            self::assertArrayNotHasKey('data-vault-item-dialog-opener', $action->attributes);
            self::assertArrayNotHasKey(VaultPageFactory::DIALOG_REPLACE_ATTRIBUTE, $action->attributes);
        }
        self::assertSame([], $factory->itemDialogOpener('new', '/x'));
        self::assertFalse((new VaultPages())->itemFormDialog());
        self::assertFalse((new VaultPages(itemFormDialog: ['view' => true]))->itemFormDialogView());
    }

    public function testCreateEditAndViewOpenTheDialogAndKeepTheirHref(): void
    {
        $pages   = new VaultPages(headerActions: 'page_actions', itemFormDialog: ['enabled' => true, 'view' => true, 'size' => 'md']);
        $factory = PageFixtures::factory($pages, $this->translator());
        $routes  = PageFixtures::routes();
        $item    = new VaultItem(VaultItemType::Login, 'Own', new TestUser(), 'c');

        self::assertTrue($pages->itemFormDialog());
        self::assertTrue($pages->itemFormDialogView());
        self::assertSame('md', $pages->itemFormDialogSize());

        $types = $factory->itemTypeActions($routes, null, 'f1');
        self::assertSame('/nowo_vault_item_new?type=login&folder=f1', $types[0]->href);
        self::assertSame($types[0]->href, $types[0]->attributes['data-nowo-ui-dialog-src']);
        self::assertSame(VaultPages::ITEM_DIALOG, $types[0]->attributes['data-nowo-ui-dialog-open']);
        self::assertTrue($types[0]->attributes['data-nowo-ui-dialog-form']);
        self::assertSame('[vault.item_dialog.new_title %type%=[vault.type.login]]', $types[0]->attributes['data-nowo-ui-dialog-title']);
        self::assertSame('dialog', $types[0]->attributes['aria-haspopup']);
        self::assertSame('new', $types[0]->attributes['data-vault-item-dialog-opener']);
        self::assertSame('vault-new-login', $types[0]->attributes['data-testid']);
        self::assertArrayNotHasKey(VaultPageFactory::DIALOG_REPLACE_ATTRIBUTE, $types[0]->attributes, 'Only the chooser copies replace.');

        $choices = $factory->newItemChoices($types);
        self::assertCount(8, $choices);
        foreach ($choices as $i => $choice) {
            self::assertTrue($choice->attributes[VaultPageFactory::DIALOG_REPLACE_ATTRIBUTE]);
            self::assertSame($types[$i]->href, $choice->href);
            self::assertNotSame($types[$i], $choice);
        }

        $actions = $factory->items($routes, [$item], [], [$item->getId() => new FormView()], new FormView(), null, null, null)->rowActions($item, 0);
        $byKind  = [];
        foreach ($actions as $action) {
            $byKind[$action->kind] = $action;
        }
        self::assertSame('/nowo_vault_item_edit?id=' . $item->getId(), $byKind['edit']->href);
        self::assertSame($byKind['edit']->href, $byKind['edit']->attributes['data-nowo-ui-dialog-src']);
        self::assertSame('[vault.item_dialog.edit_title]', $byKind['edit']->attributes['data-nowo-ui-dialog-title']);
        self::assertSame('vault.action.edit', $byKind['edit']->label?->key);
        self::assertSame('[vault.item_dialog.view_title]', $byKind['view']->attributes['data-nowo-ui-dialog-title']);
        self::assertSame('view', $byKind['view']->attributes['data-vault-item-dialog-opener']);
        self::assertArrayNotHasKey('data-nowo-ui-dialog-src', $byKind['delete']->attributes);

        $scope = $factory->scopeItems($routes, 'org-1', [$item], [$item->getId() => VaultPermission::Write], [], new FormView(), null, true, null);
        self::assertSame(['view', 'edit'], array_map(static fn (Action $a): ?string => $a->attributes['data-vault-item-dialog-opener'] ?? null, $scope->rowActions($item, 0)));

        $report = new VaultHealthReport(VaultOwner::scope('org-1'), new DateTimeImmutable('2026-11-05 12:00:00'), 1, 0, [new VaultHealthItemResult($item->getId(), 'Mail', false, [], null, false, 3, null)]);
        $health = $factory->health($routes, 'org-1', $report)->rowActions($report->items[0], 0);
        self::assertSame('view', $health[0]->attributes['data-vault-item-dialog-opener']);
    }

    public function testViewStaysAPageWithoutTheViewOptionAndTitlesNeedATranslator(): void
    {
        $factory = PageFixtures::factory(new VaultPages(itemFormDialog: true));
        $routes  = PageFixtures::routes();
        $item    = new VaultItem(VaultItemType::Login, 'Own', new TestUser(), 'c');
        $actions = $factory->items($routes, [$item], [], [], new FormView(), null, null, null)->rowActions($item, 0);

        self::assertSame('view', $actions[0]->kind);
        self::assertArrayNotHasKey('data-nowo-ui-dialog-src', $actions[0]->attributes);
        self::assertSame('edit', $actions[2]->attributes['data-vault-item-dialog-opener']);
        self::assertArrayNotHasKey('data-nowo-ui-dialog-title', $actions[2]->attributes, 'No translator: UiKit uses the opener name.');
        self::assertSame('lg', (new VaultPages(itemFormDialog: true))->itemFormDialogSize());
        self::assertSame('lg', (new VaultPages(itemFormDialog: ['enabled' => true, 'size' => 'xl']))->itemFormDialogSize());
        self::assertSame(['dialog' => true, 'dialogFormId' => VaultPages::ITEM_DIALOG_FORM_ID], VaultPages::itemDialogVariables(true));
        self::assertSame(['dialog' => false, 'dialogFormId' => null], VaultPages::itemDialogVariables(false));
        $context = (new VaultPages(itemFormDialog: ['enabled' => true], tagInputEnabled: true))->context([]);
        self::assertSame(['enabled' => true, 'view' => false, 'size' => 'lg', 'id' => 'vault-item-dialog', 'tag_input' => true, 'password_strength' => false], $context['nowo_vault_item_form_dialog']);
    }

    private function translator(): TranslatorInterface
    {
        return new class implements TranslatorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                $params = '';
                foreach ($parameters as $key => $value) {
                    $params .= ' ' . $key . '=' . $value;
                }

                return '[' . $id . $params . ']';
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
    }
}
