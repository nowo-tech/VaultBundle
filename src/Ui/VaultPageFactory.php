<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Ui;

use Nowo\UiKitBundle\Twig\ThemeExtension;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\BackLink;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Confirm;
use Nowo\UiKitBundle\View\DashboardPage;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\UiKitBundle\View\SettingsPage;
use Nowo\UiKitBundle\View\SettingsSection;
use Nowo\UiKitBundle\View\Table;
use Nowo\VaultBundle\Dto\VaultCataloguePage;
use Nowo\VaultBundle\Dto\VaultHealthItemResult;
use Nowo\VaultBundle\Dto\VaultHealthReport;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Entity\VaultTag;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Form\VaultItemFormType;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_map;
use function ceil;
use function max;

use const E_USER_DEPRECATED;

/**
 * Builds the UiKit view models of the manage pages (REQ-UI-003): page headers (title, intro, actions, back link),
 * columns, row actions (POST + CSRF-only FormViews; trash / purge / revoke / delete behind a Confirm), pagination,
 * empty states, forms and the runtime settings section. The controllers and the page contract test share it, so the
 * test renders exactly the view models the application gets. Access decisions stay in the controllers: the factory
 * only renders the actions it is given forms for. Stateless: safe in worker mode.
 *
 * `$routes` is the resolved `nowo_vault.routes` map (route key => {path, name}).
 */
final readonly class VaultPageFactory
{
    /** 2.12.0: UiKit's replace mark of an opener inside another dialog (the type chooser's choices). */
    public const DIALOG_REPLACE_ATTRIBUTE = 'data-nowo-ui-dialog-replace';

    /**
     * Keeps the URL generator and the page settings used to build the view models.
     */
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private VaultPages $pages = new VaultPages(),
        /** 2.7: scope URLs on the host mounts (`scopes.routes`); null = the `/scopes/{scope}` routes. */
        private ?VaultScopeUrlGenerator $scopeUrls = null,
        /** 2.12.0: titles of the item dialog openers (`web_ui.item_form_dialog`); null = the opener's own name. */
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * Page variables plus the shared ones (legacy layout bridge).
     *
     * @param array<string, mixed> $vars
     *
     * @return array<string, mixed>
     */
    public function context(array $vars): array
    {
        return $this->pages->context($vars);
    }

    /**
     * The header action marked as the card primary action, as the list card draws it.
     *
     * @deprecated since 2.8.0, UiKit draws the copy itself (`View\Action::$cardPrimary`); use
     *             `Action::cardCopyAttributes()` on the header action. Removed in 3.0.
     */
    public function cardPrimaryAction(ListPage $page): ?Action
    {
        @trigger_error('VaultPageFactory::cardPrimaryAction() is deprecated since 2.8.0 and will be removed in 3.0: UiKit draws the card primary action.', E_USER_DEPRECATED);

        foreach ($page->header->actions as $action) {
            if (!$action->cardPrimary) {
                continue;
            }

            return new Action(
                $action->kind,
                $action->label,
                $action->href,
                $action->route,
                $action->params,
                $action->method,
                icon: $action->icon,
                variant: 'primary',
                attributes: $action->cardCopyAttributes(),
                dialogId: $action->dialogId,
                title: $action->title,
            );
        }

        return null;
    }

    /**
     * Vault landing page: sections, item types and the password generator are cards of the dashboard; the runtime
     * settings action appears for admins when the database-backed configuration is enabled.
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    public function home(array $routes, ?string $runtimeConfigRoute, ?string $dashboardRoute): DashboardPage
    {
        $actions = [];
        if ($runtimeConfigRoute !== null) {
            $actions[] = new Action('config', VaultPages::label('vault.action.open_settings'), $this->url($runtimeConfigRoute), icon: 'config', variant: 'secondary', attributes: ['data-testid' => 'vault-runtime-config-link']);
        }

        return new DashboardPage(
            header: new PageHeader(
                VaultPages::label('vault.title'),
                VaultPages::label('vault.home.intro'),
                $actions,
                back: $this->dashboardBack($dashboardRoute),
            ),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-home'],
        );
    }

    /**
     * Items list: one create action per item type (kept in the active folder), search filter, item cells, row
     * actions View / Access / Edit / Trash (the last three only for items the user may change).
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<VaultItem> $items
     * @param array<string, bool> $readOnlyMap item id => read-only for the current user
     * @param array<string, FormView> $trashForms item id => CSRF-only trash form
     */
    public function items(
        array $routes,
        array $items,
        array $readOnlyMap,
        array $trashForms,
        FormView $searchForm,
        ?Pagination $pagination,
        ?string $activeFolder,
        ?string $dashboardRoute,
    ): ListPage {
        $create = $this->createActions($this->itemTypeActions($routes, null, $activeFolder), $items !== []);

        return new ListPage(
            header: new PageHeader(
                VaultPages::label('vault.home.items.title'),
                VaultPages::label('vault.home.items.description'),
                $create,
                back: $this->homeBack($routes, $dashboardRoute),
                actionsLayout: $this->pages->headerActionsInPageMenu() ? 'split' : 'toolbar',
            ),
            columns: [
                new Column('type', VaultPages::label('vault.list.type'), priority: 2),
                new Column('title', VaultPages::label('vault.list.title'), required: true),
                new Column('tags', VaultPages::label('vault.form.tags'), priority: 3),
                new Column('folder', VaultPages::label('vault.list.folder'), priority: 2),
            ],
            rows: $items,
            filters: $searchForm,
            rowActions: fn (VaultItem $item): array => $this->itemActions($routes, $item, $readOnlyMap, $trashForms),
            pagination: $pagination,
            empty: new EmptyState(null, VaultPages::label('vault.empty.items'), $this->pages->headerActionsInPageMenu() ? $this->newItemAction('primary') : null),
            filtersClearHref: $this->url($routes['items']['name'], array_filter(['folder' => $activeFolder], static fn (?string $v): bool => $v !== null && $v !== '')),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-items'],
            actionsLabel: VaultPages::label('vault.list.actions'),
            filtersSubmit: new Action('filter', VaultPages::label('vault.action.search'), icon: 'filter'),
            filtersClear: new Action('cancel', VaultPages::label('vault.search.clear')),
            cardPrimaryAction: true,
        );
    }

    /**
     * One create link per item type (kept in the active folder); with `scope`, the scope vault's create route.
     *
     * @param array<string, array{path: string, name: string}> $routes
     *
     * @return list<Action>
     */
    public function itemTypeActions(array $routes, ?string $scope, ?string $activeFolder): array
    {
        $actions = [];
        foreach (VaultItemType::cases() as $type) {
            $params = ['type' => $type->value, 'folder' => $activeFolder];
            $href   = $scope === null
                ? $this->url($routes['item_new']['name'], array_filter($params, static fn (?string $v): bool => $v !== null && $v !== ''))
                : $this->scopeUrl($routes, 'scope_item_new', $scope, $params);
            $actions[] = new Action(
                'create',
                VaultPages::label('vault.type.' . $type->value),
                $href,
                icon: 'create',
                variant: 'secondary',
                attributes: ['data-testid' => ($scope === null ? 'vault-new-' : 'vault-scope-new-') . $type->value] + $this->itemDialogOpener('new', $href, $type),
            );
        }

        return $actions;
    }

    /**
     * 2.2 (`web_ui.header_actions: page_actions`): the single "New item" entry that opens the item type chooser dialog
     * ({@see VaultPages::NEW_ITEM_DIALOG}); `primary` for the empty state, `secondary` for the page-actions menu.
     * 2.8: `$cardPrimary` marks the header entry for the list card too (UiKit `View\Action::$cardPrimary`).
     */
    public function newItemAction(string $variant = 'secondary', bool $cardPrimary = false): Action
    {
        return new Action(
            'create',
            VaultPages::label('vault.action.new_item'),
            icon: 'create',
            variant: $variant,
            attributes: ['data-testid' => 'vault-new-item'],
            dialogId: VaultPages::NEW_ITEM_DIALOG,
            cardPrimary: $cardPrimary,
        );
    }

    /**
     * 2.7 (`web_ui.scope_list_toolbar`): *Add folder* as a header action of the scope list, opening the folder dialog
     * ({@see VaultPages::FOLDER_DIALOG}).
     */
    public function addFolderAction(): Action
    {
        return new Action(
            'create',
            VaultPages::label('vault.folder.add'),
            variant: 'secondary',
            attributes: ['data-testid' => 'vault-add-folder'],
            dialogId: VaultPages::FOLDER_DIALOG,
        );
    }

    /**
     * The links the type chooser dialog lists: the per-type create links with `page_actions`, none by default (the
     * header then carries the buttons and the pages print no dialog).
     *
     * @param list<Action> $typeActions {@see self::itemTypeActions()}
     *
     * @return list<Action>
     */
    public function newItemChoices(array $typeActions): array
    {
        if (!$this->pages->headerActionsInPageMenu()) {
            return [];
        }
        if (!$this->pages->itemFormDialog()) {
            return $typeActions;
        }

        // 2.12.0 (Q3a): inside the chooser a type replaces the chooser with the item dialog. UiKit honours the attribute on
        // plain openers; vault.js closes the chooser itself until UiKit honours it on remote form openers too.
        return array_map(static fn (Action $action): Action => new Action(
            kind: $action->kind,
            label: $action->label,
            href: $action->href,
            icon: $action->icon,
            variant: $action->variant,
            attributes: [self::DIALOG_REPLACE_ATTRIBUTE => true] + $action->attributes,
        ), $typeActions);
    }

    /**
     * 2.12.0 (`web_ui.item_form_dialog`): the attributes that make a link an opener of the item dialog
     * ({@see VaultPages::ITEM_DIALOG}): UiKit's remote form opener on the link's own URL (the href stays: a modified
     * click or no JavaScript opens the page), the dialog title, `aria-haspopup="dialog"` and
     * `data-vault-item-dialog-opener="new|edit|view"`. Empty while the option (or, for View, `view`) is off.
     *
     * @return array<string, bool|string>
     */
    public function itemDialogOpener(string $kind, string $href, ?VaultItemType $type = null): array
    {
        if (!$this->pages->itemFormDialog() || ($kind === 'view' && !$this->pages->itemFormDialogView())) {
            return [];
        }

        return ThemeExtension::remoteFormOpener(VaultPages::ITEM_DIALOG, $this->itemDialogTitle($kind, $type), false, $href) + [
            'aria-haspopup'                 => 'dialog',
            'data-vault-item-dialog-opener' => $kind,
        ];
    }

    /**
     * Title of the item dialog for an opener (translated now: opener attributes are plain strings).
     */
    private function itemDialogTitle(string $kind, ?VaultItemType $type): ?string
    {
        if (!$this->translator instanceof TranslatorInterface) {
            return null;
        }

        return match ($kind) {
            'new'   => $this->translator->trans('vault.item_dialog.new_title', ['%type%' => $this->translator->trans('vault.type.' . ($type ?? VaultItemType::Login)->value, [], VaultPages::DOMAIN)], VaultPages::DOMAIN),
            'view'  => $this->translator->trans('vault.item_dialog.view_title', [], VaultPages::DOMAIN),
            default => $this->translator->trans('vault.item_dialog.edit_title', [], VaultPages::DOMAIN),
        };
    }

    /**
     * The header create actions: one button per item type, or the one "New item" entry with `page_actions`.
     *
     * @param list<Action> $typeActions
     *
     * @return list<Action>
     */
    private function createActions(array $typeActions, bool $hasRows): array
    {
        // The list card repeats "New item" only while the list has rows (an empty list has its own in the empty state).
        return $this->pages->headerActionsInPageMenu() ? [$this->newItemAction(cardPrimary: $hasRows)] : $typeActions;
    }

    /**
     * Folder actions of the items list: Share and Trash (POST + CSRF behind a Confirm that counts the items it
     * detaches).
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<VaultFolder> $folders
     * @param array<string, FormView> $trashForms folder id => CSRF-only trash form
     * @param array<string, int> $itemCounts folder id => active items
     *
     * @return array<string, list<Action>> folder id => actions
     */
    public function folderActions(array $routes, array $folders, array $trashForms, array $itemCounts): array
    {
        $actions = [];
        foreach ($folders as $folder) {
            $id    = $folder->getId();
            $count = $itemCounts[$id] ?? 0;

            $actions[$id] = [
                ...($this->pages->sharingEnabled() ? [new Action('share', VaultPages::label('vault.share.manage'), $this->url($routes['folder_share']['name'], ['id' => $id]), icon: 'share', display: 'icon')] : []),
                new Action(
                    'delete',
                    VaultPages::label('vault.action.trash'),
                    $this->url($routes['folder_trash']['name'], ['id' => $id]),
                    method: 'POST',
                    confirm: new Confirm(
                        VaultPages::label('vault.confirm.trash_folder_title', ['%name%' => $folder->getName()]),
                        $count > 0 ? VaultPages::label('vault.confirm.trash_folder_with_items', ['%count%' => $count]) : VaultPages::label('vault.confirm.trash_folder'),
                        VaultPages::label('vault.action.trash'),
                        cancelLabel: VaultPages::label('vault.action.cancel'),
                    ),
                    icon: 'delete',
                    variant: 'danger',
                    form: $trashForms[$id] ?? null,
                    display: 'icon',
                ),
            ];
        }

        return $actions;
    }

    /**
     * Tag delete actions of the items list (POST + CSRF behind a Confirm; the form keeps the list filters).
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<VaultTag> $tags
     * @param array<string, FormView> $deleteForms tag id => CSRF-only delete form
     *
     * @return array<string, Action> tag id => action
     */
    public function tagActions(array $routes, array $tags, array $deleteForms): array
    {
        $actions = [];
        foreach ($tags as $tag) {
            $id           = $tag->getId();
            $actions[$id] = new Action(
                'delete',
                VaultPages::label('vault.action.delete_tag'),
                $this->url($routes['tag_delete']['name'], ['id' => $id]),
                method: 'POST',
                confirm: new Confirm(
                    VaultPages::label('vault.action.delete_tag'),
                    VaultPages::label('vault.confirm.delete_tag', ['%name%' => $tag->getName()]),
                    VaultPages::label('vault.action.delete_tag'),
                    cancelLabel: VaultPages::label('vault.action.cancel'),
                ),
                icon: 'delete',
                variant: 'danger',
                form: $deleteForms[$id] ?? null,
                display: 'icon',
            );
        }

        return $actions;
    }

    /**
     * Items shared with the user: same row actions as the items list.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<VaultItem> $items
     * @param array<string, bool> $readOnlyMap
     * @param array<string, FormView> $trashForms
     */
    public function shared(array $routes, array $items, array $readOnlyMap, array $trashForms, Pagination $pagination, ?string $dashboardRoute): ListPage
    {
        return new ListPage(
            header: new PageHeader(
                VaultPages::label('vault.nav.shared'),
                VaultPages::label('vault.shared.hint'),
                back: $this->homeBack($routes, $dashboardRoute),
            ),
            columns: [
                new Column('type', VaultPages::label('vault.list.type'), priority: 2),
                new Column('title', VaultPages::label('vault.list.title'), required: true),
            ],
            rows: $items,
            rowActions: fn (VaultItem $item): array => $this->itemActions($routes, $item, $readOnlyMap, $trashForms),
            pagination: $pagination,
            empty: new EmptyState(null, VaultPages::label('vault.empty.shared')),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-shared'],
            actionsLabel: VaultPages::label('vault.list.actions'),
        );
    }

    /**
     * Trash: Restore (POST + CSRF) and Purge (POST + CSRF behind a Confirm) per item.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<VaultItem> $items
     * @param array<string, FormView> $restoreForms
     * @param array<string, FormView> $purgeForms
     */
    public function trash(array $routes, array $items, array $restoreForms, array $purgeForms, Pagination $pagination, ?string $dashboardRoute): ListPage
    {
        $actions = [];
        foreach ($items as $item) {
            $id           = $item->getId();
            $actions[$id] = [
                new Action('restore', VaultPages::label('vault.action.restore'), $this->url($routes['item_restore']['name'], ['id' => $id]), method: 'POST', icon: 'restore', form: $restoreForms[$id] ?? null),
                Action::delete(
                    $this->url($routes['item_purge']['name'], ['id' => $id]),
                    confirm: new Confirm(
                        VaultPages::label('vault.confirm.purge_title', ['%name%' => $item->getTitle()]),
                        VaultPages::label('vault.confirm.purge'),
                        VaultPages::label('vault.action.purge'),
                        cancelLabel: VaultPages::label('vault.action.cancel'),
                    ),
                    label: VaultPages::label('vault.action.purge'),
                    form: $purgeForms[$id] ?? null,
                ),
            ];
        }

        return new ListPage(
            header: new PageHeader(
                VaultPages::label('vault.nav.trash'),
                VaultPages::label('vault.home.trash.description'),
                back: $this->homeBack($routes, $dashboardRoute),
            ),
            columns: [new Column('title', VaultPages::label('vault.list.title'), required: true)],
            rows: $items,
            rowActions: static fn (VaultItem $item): array => $actions[$item->getId()] ?? [],
            pagination: $pagination,
            empty: new EmptyState(null, VaultPages::label('vault.empty.trash')),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-trash'],
            actionsLabel: VaultPages::label('vault.list.actions'),
        );
    }

    /**
     * Item create / edit / view. Read-only items (view mode or a read grant) render without the submit row: the form
     * tag is printed by the page (formTag false) so an attempted POST still reaches the controller's access check.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<string> $formThemes
     * @param string|null $backUrl back / cancel target (1.16.0: the scope list for a scope item); null = the items list
     */
    public function itemForm(array $routes, FormView $form, VaultItemType $type, ?VaultItem $item, bool $readOnly, ?string $activeFolder, array $formThemes = [], ?string $backUrl = null): FormPage
    {
        $backUrl ??= $this->url($routes['items']['name'], array_filter(['folder' => $activeFolder], static fn (?string $v): bool => $v !== null && $v !== ''));

        return new FormPage(
            header: new PageHeader(
                VaultPages::label('vault.type.' . $type->value),
                $item?->getTitle(),
                back: new BackLink($backUrl, VaultPages::label('vault.action.back'), 'vault-back'),
            ),
            form: $form,
            submitLabel: VaultPages::label('vault.action.save'),
            cancelHref: $backUrl,
            cancelLabel: VaultPages::label('vault.action.back'),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-item-form'],
            formThemes: $formThemes,
            formTag: !$readOnly,
            // 2.12.0: autocomplete off on the form tag (VaultItemFormType::FORM_ATTRIBUTES).
            formAttributes: ['class' => 'vault-form', 'data-vault-item-form' => $type->value, 'data-vault-readonly' => '0'] + VaultItemFormType::FORM_ATTRIBUTES,
        );
    }

    /**
     * Scope vault list (1.16.0): one create action per item type when the member may create, search filter, item
     * cells, row actions View / Access / Edit / Trash according to the member's effective permission per item.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param list<VaultItem> $items
     * @param array<string, VaultPermission|null> $permissions item id => effective permission
     * @param array<string, FormView> $trashForms item id => CSRF-only trash form (scope admins)
     */
    public function scopeItems(
        array $routes,
        string $scope,
        array $items,
        array $permissions,
        array $trashForms,
        FormView $searchForm,
        ?Pagination $pagination,
        bool $canCreate,
        ?string $activeFolder,
        bool $canHealth = false,
    ): ListPage {
        $actions = $canCreate ? $this->createActions($this->itemTypeActions($routes, $scope, $activeFolder), $items !== []) : [];
        $toolbar = $this->pages->scopeListToolbar();
        if ($canCreate && $toolbar) {
            $actions[] = $this->addFolderAction();
        }
        // 2.7 `web_ui.share_secret_route`: a host page, offered to members who may create.
        $shareSecretRoute = $this->pages->shareSecretRoute();
        if ($canCreate && $shareSecretRoute !== null) {
            $actions[] = new Action('custom', VaultPages::label('vault.scope.share_secret_link'), $this->url($shareSecretRoute), variant: 'secondary', attributes: ['data-testid' => 'vault-share-secret']);
        }
        // 2.7: Password health for members with `health` (the caller checks that the health route exists).
        if ($canHealth) {
            $actions[] = new Action('custom', VaultPages::label('vault.scope.health_link'), $this->scopeUrl($routes, 'health', $scope), variant: 'secondary', attributes: ['data-testid' => 'vault-health-link']);
        }

        return new ListPage(
            header: new PageHeader(
                VaultPages::label('vault.scope.items.title'),
                VaultPages::label('vault.scope.items.description', ['%scope%' => $scope]),
                $actions,
                back: new BackLink($this->url($routes['index']['name']), VaultPages::label('vault.title'), 'vault-back'),
                actionsLayout: $this->pages->headerActionsInPageMenu() ? 'split' : 'toolbar',
            ),
            columns: [
                new Column('type', VaultPages::label('vault.list.type'), priority: 2),
                new Column('title', VaultPages::label('vault.list.title'), required: true),
                new Column('tags', VaultPages::label('vault.form.tags'), priority: 3),
                new Column('folder', VaultPages::label('vault.list.folder'), priority: 2),
            ],
            rows: $items,
            filters: $searchForm,
            rowActions: fn (VaultItem $item): array => $this->scopeItemActions($routes, $scope, $item, $permissions[$item->getId()] ?? null, $trashForms),
            pagination: $pagination,
            empty: new EmptyState(null, VaultPages::label('vault.empty.items'), $canCreate && $this->pages->headerActionsInPageMenu() ? $this->newItemAction('primary') : null, 'lock'),
            filtersClearHref: $this->scopeUrl($routes, 'scope_items', $scope),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-scope-items'],
            actionsLabel: VaultPages::label('vault.list.actions'),
            filtersSubmit: new Action('filter', VaultPages::label('vault.action.search'), icon: 'filter'),
            filtersClear: new Action('cancel', VaultPages::label('vault.search.clear')),
            // 2.7: inside the toolbar card the search does not fold on its own.
            filtersFold: $toolbar ? false : null,
            cardPrimaryAction: true,
        );
    }

    /**
     * Scope catalogue (1.16.0): metadata only, no row action of the bundle (the host renders *Request access* in the
     * `vault_catalogue_row_actions` block); filters: title search, type and tag chips.
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    public function catalogue(array $routes, string $scope, VaultCataloguePage $catalogue, FormView $searchForm, Pagination $pagination): ListPage
    {
        return new ListPage(
            header: new PageHeader(
                VaultPages::label('vault.catalogue.title'),
                VaultPages::label('vault.catalogue.description', ['%scope%' => $scope]),
                back: new BackLink($this->scopeUrl($routes, 'scope_items', $scope), VaultPages::label('vault.scope.items.title'), 'vault-back'),
            ),
            columns: [
                new Column('title', VaultPages::label('vault.list.title'), required: true),
                new Column('type', VaultPages::label('vault.list.type'), priority: 2),
                new Column('tags', VaultPages::label('vault.form.tags'), priority: 3),
                new Column('updatedOn', VaultPages::label('vault.catalogue.updated_on'), priority: 2),
                new Column('access', VaultPages::label('vault.catalogue.access')),
            ],
            rows: $catalogue->entries,
            filters: $searchForm,
            pagination: $pagination,
            empty: new EmptyState(null, VaultPages::label('vault.catalogue.empty')),
            filtersClearHref: $this->scopeUrl($routes, 'catalogue', $scope),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-catalogue'],
            actionsLabel: VaultPages::label('vault.list.actions'),
            filtersSubmit: new Action('filter', VaultPages::label('vault.action.search'), icon: 'filter'),
            filtersClear: new Action('cancel', VaultPages::label('vault.search.clear')),
        );
    }

    /**
     * Scope password health (1.16.0): one row per examined login item with its flags (never a value).
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    public function health(array $routes, string $scope, VaultHealthReport $report): ListPage
    {
        return new ListPage(
            header: new PageHeader(
                VaultPages::label('vault.health.title'),
                VaultPages::label('vault.health.description', ['%scope%' => $scope]),
                back: new BackLink($this->scopeUrl($routes, 'scope_items', $scope), VaultPages::label('vault.scope.items.title'), 'vault-back'),
            ),
            columns: [
                new Column('title', VaultPages::label('vault.list.title'), required: true),
                new Column('status', VaultPages::label('vault.health.status')),
            ],
            rows: $report->items,
            rowActions: fn (VaultHealthItemResult $result): array => [$this->viewAction($this->scopeItemUrl($routes, 'item_view', $scope, $result->itemId))],
            empty: new EmptyState(null, VaultPages::label('vault.health.empty')),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-health'],
            actionsLabel: VaultPages::label('vault.list.actions'),
        );
    }

    /**
     * Decrypted personal export (1.16.0): the warning, the format choice and *Download* (POST + CSRF).
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    public function export(array $routes, FormView $form): FormPage
    {
        $backUrl = $this->url($routes['index']['name']);

        return new FormPage(
            header: new PageHeader(
                VaultPages::label('vault.export.title'),
                VaultPages::label('vault.export.description'),
                back: new BackLink($backUrl, VaultPages::label('vault.action.back'), 'vault-back'),
            ),
            form: $form,
            submitLabel: VaultPages::label('vault.export.download'),
            cancelHref: $backUrl,
            cancelLabel: VaultPages::label('vault.action.back'),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-export'],
            formAttributes: ['class' => 'vault-form'],
        );
    }

    /**
     * Share page of an item or folder: the grant form; the existing grants come from {@see self::grantsTable()}.
     *
     * @param array<string, mixed> $backParams
     */
    public function share(FormView $form, string $resourceLabel, string $backRoute, array $backParams): FormPage
    {
        $backUrl = $this->url($backRoute, $backParams);

        return new FormPage(
            header: new PageHeader(
                VaultPages::label('vault.share.title'),
                $resourceLabel,
                back: new BackLink($backUrl, VaultPages::label('vault.action.back'), 'vault-back'),
            ),
            form: $form,
            submitLabel: VaultPages::label('vault.share.submit'),
            cancelHref: $backUrl,
            cancelLabel: VaultPages::label('vault.action.back'),
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-share'],
            formAttributes: ['class' => 'vault-form'],
        );
    }

    /**
     * Existing grants of the share page (rendered in the aside column through the UiKit `table` partial).
     *
     * @param list<VaultGrant> $grants
     * @param array<string, FormView> $revokeForms grant id => CSRF-only revoke form
     */
    public function grantsTable(array $grants, array $revokeForms, string $resourceId, string $revokeRoute): Table
    {
        $actions = [];
        foreach ($grants as $grant) {
            $id           = $grant->getId();
            $actions[$id] = [new Action(
                'delete',
                VaultPages::label('vault.action.revoke_access'),
                $this->url($revokeRoute, ['id' => $resourceId, 'grantId' => $id]),
                method: 'POST',
                confirm: new Confirm(
                    VaultPages::label('vault.action.revoke_access'),
                    VaultPages::label('vault.confirm.revoke_access'),
                    VaultPages::label('vault.action.revoke_access'),
                    cancelLabel: VaultPages::label('vault.action.cancel'),
                ),
                icon: 'delete',
                variant: 'danger',
                form: $revokeForms[$id] ?? null,
            )];
        }

        return new Table(
            columns: [
                new Column('granteeType', VaultPages::label('vault.share.grantee_type')),
                new Column('granteeId', VaultPages::label('vault.share.grantee_id'), required: true),
                new Column('permission', VaultPages::label('vault.share.permission')),
            ],
            rows: $grants,
            rowActions: static fn (VaultGrant $grant): array => $actions[$grant->getId()] ?? [],
            caption: VaultPages::label('vault.share.existing'),
            actionsLabel: VaultPages::label('vault.list.actions'),
            responsive: 'cards',
            bundle: VaultPages::BUNDLE,
            attributes: ['data-testid' => 'vault-grants'],
        );
    }

    /**
     * Runtime configuration screen: one settings section with the encryption key / attachment size / password level
     * form (the section block renders the encryption key states).
     */
    public function runtimeConfig(FormView $form, ?string $lastUpdate, ?string $dashboardRoute): SettingsPage
    {
        return new SettingsPage(
            header: new PageHeader(
                VaultPages::label('vault.runtime_config.title'),
                VaultPages::label('vault.runtime_config.intro'),
                back: $this->dashboardBack($dashboardRoute),
            ),
            sections: [new SettingsSection(
                'runtime',
                VaultPages::label('vault.runtime_config.section'),
                form: $form,
                intro: $lastUpdate !== null ? VaultPages::label('vault.runtime_config.last_update', ['%datetime%' => $lastUpdate]) : null,
                submitLabel: VaultPages::label('vault.action.save'),
            )],
            current: 'runtime',
            bundle: VaultPages::BUNDLE,
            layout: $this->pages->layout(),
            attributes: ['data-testid' => 'vault-runtime-config'],
        );
    }

    /**
     * Pager of the items / shared / trash lists (REQ-PERF-001); null values of `$query` are dropped.
     *
     * @param array<string, string|null> $query
     */
    public function pagination(string $route, int $page, int $perPage, int $total, array $query = []): Pagination
    {
        return new Pagination(
            $page,
            $perPage,
            $total,
            max(1, (int) ceil($total / $perPage)),
            $route,
            array_filter($query, static fn (?string $value): bool => $value !== null && $value !== ''),
        );
    }

    /**
     * Row actions of an item: View, then Share (with `sharing.enabled`) / Edit / Trash when the user may change it.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param array<string, bool> $readOnlyMap
     * @param array<string, FormView> $trashForms
     *
     * @return list<Action>
     */
    private function itemActions(array $routes, VaultItem $item, array $readOnlyMap, array $trashForms): array
    {
        $id      = $item->getId();
        $actions = [$this->viewAction($this->url($routes['item_view']['name'], ['id' => $id]))];
        if ($readOnlyMap[$id] ?? false) {
            return $actions;
        }

        if ($this->pages->sharingEnabled()) {
            $actions[] = new Action('share', VaultPages::label('vault.action.share'), $this->url($routes['item_share']['name'], ['id' => $id]), icon: 'share');
        }
        $actions[] = $this->editAction($this->url($routes['item_edit']['name'], ['id' => $id]));
        if (isset($trashForms[$id])) {
            $actions[] = $this->trashAction($routes, $item, $trashForms[$id]);
        }

        return $actions;
    }

    /**
     * View of an item row (2.12.0: an item dialog opener with `web_ui.item_form_dialog.view`).
     */
    private function viewAction(string $href): Action
    {
        $opener = $this->itemDialogOpener('view', $href);

        return $opener === [] ? Action::view($href, VaultPages::label('vault.action.view')) : new Action('view', VaultPages::label('vault.action.view'), $href, attributes: $opener);
    }

    /**
     * Edit of an item row (2.12.0: an item dialog opener with `web_ui.item_form_dialog`).
     */
    private function editAction(string $href): Action
    {
        $opener = $this->itemDialogOpener('edit', $href);

        return $opener === [] ? Action::edit($href, VaultPages::label('vault.action.edit')) : new Action('edit', VaultPages::label('vault.action.edit'), $href, attributes: $opener);
    }

    /**
     * Move to trash of an item row: POST + CSRF behind a Confirm. With `web_ui.destructive_actions_in_menu` (1.18.0) it
     * carries {@see VaultPages::ROW_MENU_ATTRIBUTE}: the bundle's `row_actions` partial draws it as the last item of the
     * row's kebab menu (danger style, same confirm dialog) instead of an inline danger button.
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    private function trashAction(array $routes, VaultItem $item, FormView $form): Action
    {
        return new Action(
            'delete',
            VaultPages::label('vault.action.trash'),
            $this->url($routes['item_trash']['name'], ['id' => $item->getId()]),
            method: 'POST',
            confirm: new Confirm(
                VaultPages::label('vault.confirm.trash_title', ['%name%' => $item->getTitle()]),
                VaultPages::label('vault.confirm.trash'),
                VaultPages::label('vault.action.trash'),
                cancelLabel: VaultPages::label('vault.action.cancel'),
            ),
            attributes: $this->pages->destructiveActionsInMenu() ? [VaultPages::ROW_MENU_ATTRIBUTE => true] : [],
            form: $form,
        );
    }

    /**
     * Row actions of a scope item: View for any access, Edit with write, Share (with `sharing.enabled`) and Trash with admin.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param array<string, FormView> $trashForms
     *
     * @return list<Action>
     */
    private function scopeItemActions(array $routes, string $scope, VaultItem $item, ?VaultPermission $permission, array $trashForms): array
    {
        $id      = $item->getId();
        $actions = [$this->viewAction($this->scopeItemUrl($routes, 'item_view', $scope, $id))];
        if ($permission?->allowsWrite() === true) {
            $actions[] = $this->editAction($this->scopeItemUrl($routes, 'item_edit', $scope, $id));
        }
        if ($permission?->allowsAdmin() === true) {
            if ($this->pages->sharingEnabled()) {
                $actions[] = new Action('share', VaultPages::label('vault.action.share'), $this->url($routes['item_share']['name'], ['id' => $id]), icon: 'share');
            }
            if (isset($trashForms[$id])) {
                $actions[] = $this->trashAction($routes, $item, $trashForms[$id]);
            }
        }

        return $actions;
    }

    /**
     * Back link of the list pages: the host dashboard when configured, else the vault home.
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    private function homeBack(array $routes, ?string $dashboardRoute): BackLink
    {
        return $dashboardRoute !== null
            ? new BackLink($this->url($dashboardRoute), VaultPages::label('vault.action.back'), 'vault-back')
            : new BackLink($this->url($routes['index']['name']), VaultPages::label('vault.title'), 'vault-back');
    }

    private function dashboardBack(?string $dashboardRoute): ?BackLink
    {
        return $dashboardRoute !== null ? new BackLink($this->url($dashboardRoute), VaultPages::label('vault.action.back'), 'vault-back') : null;
    }

    /**
     * URL of a scope page: on its host mount ({@see VaultScopeUrlGenerator}), else the `/scopes/{scope}` route.
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param array<string, string|null> $params
     */
    private function scopeUrl(array $routes, string $key, string $scope, array $params = []): string
    {
        return $this->scopeUrls instanceof VaultScopeUrlGenerator
            ? $this->scopeUrls->generate($routes, $key, $scope, $params)
            : $this->url($routes[$key]['name'], ['scope' => $scope] + array_filter($params, static fn (?string $v): bool => $v !== null && $v !== ''));
    }

    /**
     * URL of a scope item's page (`item_view`, `item_edit`): on the host mount of its scope when one serves it.
     *
     * @param array<string, array{path: string, name: string}> $routes
     */
    private function scopeItemUrl(array $routes, string $key, string $scope, string $id): string
    {
        return $this->scopeUrls instanceof VaultScopeUrlGenerator
            ? $this->scopeUrls->generate($routes, $key, $scope, ['id' => $id])
            : $this->url($routes[$key]['name'], ['id' => $id]);
    }

    /**
     * @param array<string, int|string> $params
     */
    private function url(string $route, array $params = []): string
    {
        return $this->urlGenerator->generate($route, $params);
    }
}
