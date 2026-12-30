# Templates

The manage Web UI follows the UiKit page contract (REQ-UI-003): every page extends a UiKit scaffold
(`@NowoUiKit/page/*.html.twig`), gets a view model from `Nowo\VaultBundle\Ui\VaultPageFactory` and fills only the
data blocks of its scaffold. Chrome (layout, page header, flashes, filters frame, table, row actions, confirm dialogs,
pagination, empty states, dialogs) comes from UiKit and is themed once in `nowo_ui_kit.theme`; the bundle ships no
local layout, page header, flash, pagination, confirm or modal partials. Bundle markup uses theme slots
(`nowo_ui_class()` / `nowo_ui_attrs()`) and `vault-*` layout hooks (`vault.css`) only.

The contract is locked by `tests/Integration/Contract/PageContractTest.php` (UiKit `PageContractTestCase`, strict
missing-translation rule), which renders every page below in its significant states.

## Table of contents

- [Pages](#pages)
  - [View-model fields used by the data blocks](#view-model-fields-used-by-the-data-blocks)
- [Unique pages](#unique-pages)
- [Partials](#partials)
- [Layout](#layout)
- [Per-page overrides](#per-page-overrides)
- [Allowed exceptions](#allowed-exceptions)

## Pages

| Page | Template | Scaffold | View model | Data blocks filled |
| --- | --- | --- | --- | --- |
| Vault home | `vault/home.html.twig` | `page/dashboard` | `DashboardPage` (header `vault.title`; action Open settings for admins when `config_storage.enabled`; back link to `dashboard_route`) | `nowo_ui_dashboard_cards` (My items / Shared (kept with `sharing.enabled: false`: the receiving side) / Trash, create an entry per item type, password generator), `nowo_ui_modals` (generator dialog); 1.18.0 block `vault_host_note` under the page header (`web_ui.host_note_template`) |
| My items | `vault/items.html.twig` | `page/list` | `ListPage` (header actions: one create action per item type; filters: `VaultItemSearchType`; columns: type, title, tags, folder; rowActions: view, share (with `sharing.enabled`), edit, delete = trash (1.18.0: in the row kebab menu with `web_ui.destructive_actions_in_menu`); `Pagination`; `EmptyState`) | `nowo_ui_list_filters` (folders and tags panels, then the default search region), `nowo_ui_list_row`; 1.18.0 block `vault_host_note` under the page header |
| Shared items | `vault/shared.html.twig` | `page/list` | `ListPage` (columns: type, title; rowActions as My items; `Pagination`; `EmptyState`) | `nowo_ui_list_row` |
| Trash | `vault/trash.html.twig` | `page/list` | `ListPage` (column: title; rowActions: restore, delete = purge behind a `Confirm`; `Pagination`; `EmptyState`) | — (default cells) |
| Item create / edit / view | `vault/item_form.html.twig` | `page/form` | `FormPage` (header: item type, intro = title; `VaultItemFormType`; submit `vault.action.save`; cancel = items list; read-only items: `formTag` false) | `nowo_ui_form_body` (2.12.0: prints `vault_item_form_fields` of `vault/_item_form_fields.html.twig`: per-item-type layout + child loop) |
| Item dialog fragment (2.12.0) | `vault/_item_form_dialog.html.twig` (`web_ui.templates.item_form_dialog`) | none (fragment) | The same `FormPage` as the item page | `vault_item_dialog` (all), `vault_item_dialog_intro`, `vault_item_dialog_actions`; the fields come from `vault_item_form_fields` |
| Share access | `vault/share.html.twig` | `page/form` | `FormPage` (`VaultShareType`; submit `vault.share.submit`) + `Table` of grants (`VaultPageFactory::grantsTable()`, row action delete = revoke behind a `Confirm`) | `nowo_ui_form_body`, `nowo_ui_form_aside` (current grants through the UiKit `table` partial) |
| Catalogue (1.16.0) | `vault/catalogue.html.twig` | `page/list` | `ListPage` from `VaultPageFactory::catalogue()` (filters: `VaultItemSearchType` + type / tag chips; columns: title, type, tags, last change (date), access; no bundle row action; `Pagination`; `EmptyState`) | `nowo_ui_list_filters`, `nowo_ui_list_row`; host block `vault_catalogue_row_actions` (`entry` only) |
| Scope vault (1.16.0) | `vault/scope_items.html.twig` | `page/list` | `ListPage` from `VaultPageFactory::scopeItems()` (header actions: one create action per item type when the member may create; filters: `VaultItemSearchType`; columns: type, title, tags, folder; rowActions by effective permission: view, edit (write), share + delete = trash (admin); `Pagination`; `EmptyState`) | `nowo_ui_list_filters` (scope folders and tags), `nowo_ui_list_row` |
| Password health (1.16.0) | `vault/health.html.twig` | `page/list` | `ListPage` from `VaultPageFactory::health()` (header: intro = scope key, back link to the scope vault; columns: title, status; rows: `VaultHealthItemResult` flags only; row action view; `EmptyState`) | `nowo_ui_list_filters` (summary counts), `nowo_ui_list_row` (weak reasons, reuse group, age, breached badges) |
| Decrypted export (1.16.0) | `vault/export.html.twig` | `page/form` | `FormPage` from `VaultPageFactory::export()` (header `vault.export.title` with a back link; `VaultPersonalExportType` (format); submit `vault.export.download`; cancel = vault home) | `nowo_ui_form_body` (warning, item count, CSV / attachment notes, child loop) |
| Runtime configuration | `vault/runtime_config.html.twig` | `page/settings` | `SettingsPage` (one section `runtime` with `VaultRuntimeConfigType`; intro = last update) | `nowo_ui_settings_section` (encryption key states + child loop + submit) |

Destructive actions (move an item or a folder to the trash, delete a tag, purge, remove access) are POST forms with a
CSRF-only `VaultActionType` FormView behind the UiKit confirm `<dialog>` (`View\Confirm`); there is no inline
`confirm()` / `on*=` handler and no inline `<script>` (the generator endpoint and its CSRF token are data attributes of
the generator dialog).

### View-model fields used by the data blocks

| Page | Extra variables (besides `page`) |
| --- | --- |
| Vault home | `routes`, `itemTypes`, `generatorForm`, `dashboardRoute` |
| My items | `routes`, `items`, `total`, `readOnlyMap`, `grantCounts`, `folders`, `tags`, `folderActions` (folder id => `Action` list), `tagActions` (tag id => `Action`), `folderForm`, `activeFolder`, `activeTag`, `searchQuery` |
| Shared items | `routes`, `items`, `readOnlyMap` |
| Trash | `routes`, `items` |
| Item form | `form`, `itemType`, `item`, `readOnly`, `viewMode`, `folders`, `routes`, `tagInputEnabled`, `passwordStrengthEnabled`, `activeFolder`, `revealFields`, `revealAutoHideSeconds` (1.16.0), `hasAttachment` (1.16.0), `scope` (2.7.0), `dialog` and `dialogFormId` (2.12.0: `false` / `null` on the page, `true` / `vault-item-dialog-form` in the fragment) |
| Share access | `grantsTable`, `grants`, `granteeLabels`, `resourceLabel`, `routes`, `sharingAvailable`, `expiredGrants` (1.16.0: grant id => expired, not yet purged) |
| Catalogue | `scope`, `catalogue` (`VaultCataloguePage`), `tags`, `itemTypes`, `activeType`, `activeTag`, `searchQuery`, `routes` |
| Scope vault | `scope`, `access` (`VaultScopeAccess`), `items`, `permissions` (item id => `VaultPermission`/null), `folders`, `tags`, `folderForm` (null without create), `activeFolder`, `activeTag`, `searchQuery`, `routes` |
| Password health | `scope`, `report` (`VaultHealthReport`: `examined`, `skipped`, `generatedAt`, `weakCount`, `reusedCount`, `oldCount`, `breachedCount`), `routes` |
| Decrypted export | `count`, `formats`, `includeAttachments`, `routes` |
| Runtime configuration | `routes`, `runtimeConfigRoute`, `dbUpdatedAt`, `hasDbEncryptionKey`, `hasYamlEncryptionKey`, `canStoreEncryptionKey`, `showOneTimeKeyWarning`, `form` |

Since 2.7.0 the scope pages (scope vault, catalogue, health, and the item form of a new scope item) fill `nowo_ui_page_header`: the block `vault_scope_context` (`web_ui.scope_context_template`), then the kit header unless `web_ui.scope_page_header` is false. The scope vault also fills `nowo_ui_list_after` (`web_ui.empty_note_template` under the empty state) and gets `filtered` (folder / tag / search / page > 1). With `web_ui.scope_list_toolbar` its filters region is one toolbar card. Every page gets `nowo_vault_card_primary`, `nowo_vault_scope_context_template`, `nowo_vault_scope_page_header`, `nowo_vault_scope_list_toolbar` and `nowo_vault_empty_note_template`. Scope URLs are generated with `nowo_vault_scope_path(routes, key, scope, params)`.

Since 2.12.0 every page also gets `nowo_vault_item_form_dialog` (`{enabled, view, size, id, tag_input, password_strength}`,
from `web_ui.item_form_dialog`). The opener pages (home, items, scope vault, shared, and health with `view`) print the one
dialog shell in `nowo_ui_modals` (block `vault_item_dialog_shell`) and the fragment's assets in `nowo_ui_styles` /
`nowo_ui_scripts` (blocks `vault_item_dialog_styles` / `vault_item_dialog_assets`); all print nothing while the option is
off.

Every page also receives, since 1.18.0, `nowo_vault_sharing_enabled` (`sharing.enabled`) and `nowo_vault_host_note_template` (`web_ui.host_note_template`). The 1.x bridge variables `nowo_vault_legacy_layout` / `nowo_vault_legacy_blocks` were removed in 2.0.

## Unique pages

None: every page extends a scaffold.

## Partials

| Partial | Role |
| --- | --- |
| `vault/_password_generator.html.twig` | Password generator fragment, answered by the GET of `password_generate` for UiKit's remote dialog (shell `vault-password-generator` on the home page) |
| `ui/_row_actions.html.twig` | 1.18.0: UiKit `row_actions` partial of `NowoVaultBundle` (registered only with `web_ui.destructive_actions_in_menu`): delegates to the host / kit partial and draws the actions marked `data-vault-row-menu` (Move to trash) in a kebab menu (`menu` partial, icon `more`) |
| `ui/_table.html.twig` | Lazy dialogs (UiKit `^2.68`): UiKit `table` partial of `NowoVaultBundle` (always registered; a host value wins): extends the host / kit `table` partial with `confirm_shared` on, so every vault table prints ONE shared confirm dialog (`nowo-ui-table-confirm`) instead of one per row; pass `confirm_shared: false` for the per-row dialogs |
| `vault/_scope_context.html.twig` | 2.7.0: the owner context slot of the scope pages (`web_ui.scope_context_template` with `scope`, `page`), included by the `vault_scope_context` block |
| `vault/_folder_dialog.html.twig` | 2.7.0: the folder dialog of the scope list toolbar (`vault-folder-dialog`, `VaultFolderCreateType`), opened by the *Add folder* header action |
| `vault/_item_form_fields.html.twig` | 2.12.0: blocks only (`use` it): `vault_item_form_fields` (everything inside the item form tag: reveal hook, attachment button, read-only notice, root errors, title, per-type fields, folder, tags, note, child loop), with the sub-blocks `vault_item_form_type_fields` and `vault_item_form_organise_fields`. Shared by the page and the dialog fragment: override `vault_item_form_fields` to change both |
| `vault/_item_form_dialog.html.twig` | 2.12.0: the item dialog fragment (see Pages). No `action` on the form (it posts to the URL loaded in the dialog); `[data-nowo-ui-dialog-actions]` with Cancel / Save (`form=`) goes to the UiKit footer; read-only: no form tag, Close only |
| `vault/_dialog_openers.html.twig` | 2.12.0: macros `new_item(type, url, cfg)`, `edit_item(url, cfg)`, `view_item(url, cfg)` printing the remote opener attributes of a link (`cfg` = `nowo_vault_item_form_dialog`; nothing while off) |
| `vault/_item_dialog_shell.html.twig` | 2.12.0: the one `remote_form_dialog` shell `vault-item-dialog` of an opener page (`backdrop_close: false`) |
| `vault/_item_dialog_assets.html.twig` | 2.12.0: tag-input / password-strength assets for the fragment on an opener page (same paths as the item page) |
| `Form/vault_item_form_theme.html.twig` | Tag container of the item form when `nowo-tech/tag-input-bundle` is installed (`FormPage::formThemes`) |

## Layout

`nowo_vault.web_ui.layout_template` (default `null`) is passed to the scaffolds as `page.layout`; null uses
`nowo_ui_kit.layouts.admin`. The layout must render the UiKit canonical blocks (`nowo_ui_page_header`, `nowo_ui_content`,
…). Since 2.0 a layout that does not define them (a 1.x layout rendering `{% block body %}`) fails the page with a
`LogicException` naming the layout and what to do: the bridge `vault/_legacy_layout.html.twig` (deprecated since 1.15)
was removed.

## Per-page overrides

`nowo_vault.web_ui.templates.<page>` (`home`, `items`, `item_form`, `item_form_dialog`, `trash`, `shared`, `share`, `runtime_config`, …): a
host template that extends `@!NowoVaultBundle/vault/<page>.html.twig` and overrides one data block, for example:

```twig
{# templates/vault/items.html.twig — nowo_vault.web_ui.templates.items: 'vault/items.html.twig' #}
{% extends '@!NowoVaultBundle/vault/items.html.twig' %}

{% block nowo_ui_list_after %}
    <p class="{{ nowo_ui_class('muted', page.bundle) }}">{{ 'app.vault.items_footer'|trans }}</p>
{% endblock %}
```

Re-skin every list / form / settings page of every bundle once by overriding the UiKit scaffolds in
`templates/bundles/NowoUiKitBundle/page/`, or remap the theme slots and tokens in `nowo_ui_kit.theme`
(per-bundle exceptions: `nowo_ui_kit.theme.bundles.NowoVaultBundle`).

## Allowed exceptions

- (none) — `PageContractTest` uses the default class allow-list of UiKit.
- Optional integrations keep their own widget options: `nowo-tech/password-strength-bundle` (`ui_framework`) and
  `nowo-tech/tag-input-bundle` (`input_class: nowo-ui-input`) render their own widgets; they are not exercised by the
  contract test (the integrations are optional).
