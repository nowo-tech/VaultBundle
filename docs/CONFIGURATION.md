# Configuration

All options under `nowo_vault` in `config/packages/nowo_vault.yaml`.

## Table of contents

- [Required](#required)
- [Host users (1.17.0)](#host-users-1170)
- [Database](#database)
- [Conflict answers (`conflict_response`)](#conflict-answers-conflict_response)
- [Event timing (`events`)](#event-timing-events)
- [Personal data and UserKit (`personal_data`)](#personal-data-and-userkit-personal_data)
- [Sharing (`sharing`)](#sharing-sharing)
- [Security](#security)
- [Teams](#teams)
- [Attachments](#attachments)
- [Password field](#password-field)
- [Routes](#routes)
- [Pagination](#pagination)
- [Clock and logger](#clock-and-logger)
- [Manage Web UI (`web_ui`)](#manage-web-ui-web_ui)
  - [Layout and project chrome](#layout-and-project-chrome)
  - [CSS stack, icons and row actions](#css-stack-icons-and-row-actions)
  - [Per-page templates](#per-page-templates)
  - [Keys removed in 2.0](#keys-removed-in-20)
- [CSRF protection](#csrf-protection)
- [Firewall](#firewall)
- [Database-backed runtime configuration](#database-backed-runtime-configuration)
  - [YAML-only (bootstrap — never stored in DB)](#yaml-only-bootstrap--never-stored-in-db)
  - [DB-eligible (optional overrides in `{table_prefix}_settings`)](#db-eligible-optional-overrides-in-table_prefix_settings)
  - [Updating from your application](#updating-from-your-application)
- [Browser extension](#browser-extension)
  - [Purging expired tokens](#purging-expired-tokens)
- [Scope vaults (`scopes`)](#scope-vaults-scopes)
  - [Mounting the scope pages under a host URL (2.7.0)](#mounting-the-scope-pages-under-a-host-url-270)
- [Temporary grants (`grants.temporary`)](#temporary-grants-grantstemporary)
- [Catalogue (`catalogue`)](#catalogue-catalogue)
- [SearchKit group (`search_kit`)](#searchkit-group-search_kit)
- [Reveal (`reveal`)](#reveal-reveal)
- [Client API (`client_api`)](#client-api-client_api)
- [Password health (`health`)](#password-health-health)
- [Decrypted personal export (`export`)](#decrypted-personal-export-export)
- [Standard Symfony host](#standard-symfony-host)
- [DDD / hexagonal host](#ddd--hexagonal-host)

## Required

| Option | Description |
|--------|-------------|
| `user_class` | FQCN of User entity (`UserInterface` + `getId()`) |

## Host users (1.17.0)

| Option | Default | Description |
|--------|---------|-------------|
| `user_mapping` | `relation` | `relation`: Doctrine relations to `user_class` (foreign keys to the host users table). `id`: the host user id in a string column (`VARCHAR(128)`, no relation, no foreign key); `user_class` need not be a Doctrine entity. See [USAGE.md](USAGE.md#ddd--hexagonal-host) |
| `accepted_user_classes` | `[]` | Security-user classes other than `user_class` that map to a vault user by `getId()`. Any other signed-in user is refused (fail closed) |
| `encryption_key` | Base64-encoded 32-byte libsodium key for payload encryption (YAML/env bootstrap; optional encrypted DB override in `vault_settings.encryption_key` with `nowo-tech/doctrine-encrypt-bundle`) |

Generate a key:

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

## Database

| Option | Default | Description |
|--------|---------|-------------|
| `table_prefix` | `vault_` | Prefix for vault tables (`vault_items`, `vault_folders`, `vault_grants`, `vault_tags`, `vault_item_tag`, `vault_settings`) |
| `database.driver` | `doctrine_orm` | Persistence driver (`doctrine_mongodb` is reserved — **not implemented yet**) |
| `database.platform` | `postgresql` | Documented platform (`mongodb` is **planned**; only PostgreSQL/MySQL/SQLite are supported today) |
| `database.entity_manager` | `default` | Doctrine ORM entity manager that maps the vault entities: the source of the vault's private manager (its connection, mapping configuration, event manager and SQL filters); the vault never flushes, clears or resets it. A name Doctrine does not know fails the build |
| `database.private_entity_manager` | `true` | **No effect since 2.0** (deprecated, removed in 3.0): the vault always reads and writes its rows through its own private entity manager on the connection of `entity_manager`, so a vault write never flushes your pending changes and a failed vault write never closes your manager (REQ-ARCH-001 rule 6). `false` (the 1.18 wiring) fails the build. See [UPGRADING](UPGRADING.md#private-manager-only) |
| `database.mapping_type` | `attribute` | 1.19.0. `xml` maps the entities from `src/Resources/config/doctrine/*.orm.xml` (same tables, columns, indexes and constraints) |
| `database.register_mapping` | `true` | 1.19.0. `false`: the bundle does not prepend its mapping; map `Nowo\VaultBundle\Entity` yourself (e.g. from the shipped XML on a dedicated manager, then set `entity_manager` to it) |
| `database.conditional_mapping` | `false` | 1.18.0: `true` maps `{table_prefix}_settings` only with `config_storage.enabled` and `{table_prefix}_extension_tokens` only with `browser_extension.enabled`; the tables of a disabled feature are hidden from the schema tools (never created, never dropped). See [UPGRADING](UPGRADING.md#existing-settings-and-token-tables-conditional-mapping) |

```yaml
nowo_vault:
    database:
        conditional_mapping: true      # no vault_settings / vault_extension_tokens while their features are off
```

With the private entity manager on, the manager is created on demand, replaced when a failed vault write closed it or
after a rollback on its connection (doctrine/dbal 4: a DBAL middleware is attached to the connection of
`entity_manager` only; with DBAL 3 it is replaced at the next boundary), and dropped at every unit-of-work boundary
(start and end of the main request, of a Messenger message and of the outermost console command). Vault changes still
pending at a boundary are dropped and logged as a warning. The vault's bulk and DBAL writes run inside a savepoint
when your code opened a transaction on the connection (both modes).

## Conflict answers (`conflict_response`)

1.20 (REQ-RUNTIME-003). A deadlock, lock wait timeout or serialization failure on a vault route answers a conflict
instead of a 500. See [CONCURRENCY.md](CONCURRENCY.md) for the codes and the write paths.

| Option | Default | Description |
|--------|---------|-------------|
| `conflict_response.status` | `null` | `409` (`CONFLICT_001` / `CONFLICT_002`) or `503`. Null: nowo-tech/transaction-doctrine's `conflict_response` when its bundle is registered, else 409 |
| `conflict_response.retry_after` | `null` | `Retry-After` seconds of a `CONFLICT_001` answer. Null: transaction-doctrine's value, else 1 |
| `conflict_response.commit_tracking` | `bundle` | Commits counted for `CONFLICT_002` when transaction-doctrine's `commit_detection` is off: `bundle` (the connection of `database.entity_manager` and of every other manager mapping the vault's entities), `all` (every Doctrine connection) or `off`. With `commit_detection` on (its `nowo_transaction_doctrine.commit_tracking_middleware` exists), its ledger is reused |

```yaml
nowo_vault:
    conflict_response:
        status: 503        # keep a 503 for lock conflicts (default 409)
        retry_after: 2
```

## Event timing (`events`)

2.1.0 (REQ-ARCH-001 rule 7, opt-in). The change events (`ITEM_CHANGED`, `FOLDER_CHANGED`, `TAG_CHANGED`, `GRANT_*`;
since 2.5.0 also `PERSONAL_DATA_ERASED` and `EXTENSION_TOKEN_REVOKED`) always leave after the vault's own commit. This option decides what happens inside a transaction **your** code opened
on the vault's connection, where the vault's unit is only a savepoint.

| Option | Default | Description |
|--------|---------|-------------|
| `events.after_host_commit` | `false` | `false`: the 2.0 timing, the events leave when the vault's unit ends (before your commit). `true`: they wait for your outermost commit, follow your savepoints, are dropped when you roll back, and are dispatched at the next idle point (the next vault change outside a transaction, or the end of the request, Messenger message or console command), never inside the commit call. doctrine/dbal 4 only (DBAL 3: no effect). **The default becomes `true` in 3.0.** |

```yaml
nowo_vault:
    events:
        after_host_commit: true
```

## Personal data and UserKit (`personal_data`)

2.5.0. With nowo-tech/user-kit-bundle installed, the vault adds the eraser `vault` and the export section `vault` to
UserKit's GDPR tools (UserKit's own `personal_data.enabled` must be on). See [USAGE](USAGE.md#with-userkit-250).

| Option | Default | Description |
|--------|---------|-------------|
| `personal_data.user_kit` | `true` | Register the UserKit eraser and export provider when UserKit is installed (nothing is registered without it). `false` when your application already calls `VaultPersonalDataEraserInterface` / `VaultPersonalDataExporterInterface` itself: a provider of yours with the section key `vault` would make UserKit's export fail (duplicate section). |
| `personal_data.batch_size` | `500` | Ids per statement of the UserKit erasure (1 to 5000). |

```yaml
nowo_vault:
    personal_data:
        user_kit: true
        batch_size: 500
```

## Sharing (`sharing`)

| Option | Default | Description |
|--------|---------|-------------|
| `sharing.enabled` | `true` | 1.18.0: `false` hides every share UI (item and folder *Share* actions, the *Shared* badge) and does not register the share / revoke routes (`item_share`, `item_grant_revoke`, `folder_share`, `folder_grant_revoke`): they answer 404, also through a host route. Existing grants and grants created with `VaultGrantService` keep giving access; the *Shared with me* list and its home card stay (the receiving side) |

```yaml
nowo_vault:
    sharing:
        enabled: false   # e.g. until the host lists grantees (GRANT_LIST_QUERY)
```

Templates read the switch as `nowo_vault_sharing_enabled`.

**Existing grants stay active.** With `sharing.enabled: false` owners no longer see which items are shared (no badge)
and cannot revoke a grant from the UI, yet every existing grant keeps giving access. Revoke the grants you do not want
**before** turning sharing off, or revoke them from your code with `VaultGrantService::revokeAs()`.

## Security

| Option | Default | Description |
|--------|---------|-------------|
| `security.access_checker` | null | Custom service id implementing `VaultAccessPolicyInterface` (framework-free); a service that does not implement it (or still implements the `VaultAccessCheckerInterface` removed in 2.0) fails the build. See [Standard Symfony host](#standard-symfony-host) |
| `security.admin_roles` | `[ROLE_ADMIN]` | Bypass feature checks |
| `security.access_roles` | `[ROLE_USER]` | Open manage UI (hosts may set `ROLE_ADMIN` for admin-only) |
| `security.create_roles` | `[ROLE_USER]` | Create items/folders |
| `security.list_roles` | `[ROLE_USER]` | List vault |
| `security.delete_roles` | `[ROLE_USER]` | Trash / purge / share admin |
| `security.allow_unauthenticated` | `false` | DEV/DEMO only — wires AllowAll checker; production MUST keep `false` |
| `security.deny_status` | `403` | Status of a permission denial on an item / folder (view, edit, share, grant revoke, field reveal): `403`, or `404` so an id never confirms that the resource exists |
| `security.allow_unlisted_grantees` | `false` | **UNSAFE when true** (pre-1.15.2 behaviour): without a `GRANT_LIST_QUERY` listener, any typed user / team id can be granted. `false` = nobody can be granted until a listener lists grantees |
| `security.secret_access_rate_limit` | enabled, `60` per `60` s, `cache.app` | Per-user fixed window on requests that return decrypted secrets: the `item_reveal` route and the browser extension `/logins` share **one** budget (429 + `Retry-After`). Each reveal and each `/logins` call costs one unit, whatever the number of credentials `/logins` returns (up to `browser_extension.max_login_items`; each one dispatches `ITEM_REVEALED`). Keyed by user id, or by user identifier when the user object has no id. `cache_pool` must be shared by every PHP process / worker and persistent (e.g. `cache.app` on Redis or a shared filesystem): an array or per-process pool gives each process its own counter. Best effort: concurrent requests can slightly exceed the budget (non-atomic read-modify-write) |

Manage UI requires `symfony/security-bundle` when `allow_unauthenticated` is `false`.

An empty role list never grants access (the default checker denies it). When **every** list (`admin_roles`,
`access_roles`, `create_roles`, `list_roles`, `delete_roles`) is empty, `allow_unauthenticated` is `false` and no
`access_checker` is configured, the container refuses to compile (nobody could use the vault).

## Teams

| Option | Default | Description |
|--------|---------|-------------|
| `team_membership_resolver` | null | Service implementing `VaultTeamMembershipProviderInterface`; null = no teams |

## Attachments

| Option | Default | Description |
|--------|---------|-------------|
| `max_attachment_bytes` | `512000` | Max document attachment size (stored encrypted in payload) |

## Password field

Options for the login item password field. They apply only when `nowo-tech/password-strength-bundle` is installed (the field is then a `PasswordStrengthType`); without it the bundle renders a plain password input and ignores these keys.

| Option | Default | Description |
|--------|---------|-------------|
| `password_field.level` | `medium` | Strength meter level and validator policy (`weak`, `medium`, `strong`). DB-eligible (runtime config screen). |
| `password_field.generator_mode` | `input` | Password generator shown next to the field: `off` (no generator), `input` (the generated password is written straight into the input) or `modal` (the generated password is shown in a modal the user confirms). YAML-only. |
| `password_field.use_password_toggle` | `true` | Show the show/hide toggle when `nowo-tech/password-toggle-bundle` is installed (passed to the field's `use_password_toggle` option); `false` keeps a plain masked input. YAML-only. |

```yaml
nowo_vault:
    password_field:
        level: strong
        generator_mode: modal
        use_password_toggle: true
```

## Routes

All routes are configurable under `nowo_vault.routes` and `nowo_vault.browser_extension.routes` (`path` + `name` per key; see `Configuration.php` defaults) and `web_ui.path_prefix` is prepended to every path. Import them once with the loader type `nowo_vault` (see [INSTALLATION.md](INSTALLATION.md)).

Each controller action declares its route with a Symfony `#[Route]` attribute (REQ-SF-004): HTTP methods, requirements, the default path / name and the configuration key (`options: {nowo_vault_route: <key>}`). The `nowo_vault` loader reads those attributes and applies the configured `path` / `name`, so the attribute defaults equal the configuration defaults and existing overrides keep working. Do **not** import `vendor/nowo-tech/vault-bundle/src/Controller/` as an `attribute` resource: that would register the routes a second time with the default paths, ignoring your configuration.

Since 1.16.0 the scope routes `scope_items` (`/tools/vault/scopes/{scope}`), `scope_item_new` (`/tools/vault/scopes/{scope}/items/new/{type}`) and `scope_folder_create` (`POST /tools/vault/scopes/{scope}/folders`) exist only with `scopes.enabled: true` (see [Scope vaults](#scope-vaults-scopes)).

Since 1.15.2 the `item_reveal` route (`POST /tools/vault/items/{id}/reveal/{field}`) returns one secret field as JSON; the item pages never contain stored secrets (see [SECURITY](SECURITY.md#secret-fields)). Every bundle response is sent with `Cache-Control: no-store, private` and `Pragma: no-cache`.

## Pagination

| Option | Default | Description |
|--------|---------|-------------|
| `pagination.per_page` | `50` | Items per page on the items, shared and trash lists (`?page=N`, 1–1000). Search results are capped at 50 and not paginated |

```yaml
nowo_vault:
    pagination:
        per_page: 25
```

## Clock and logger

Services that compare times (extension token expiry and last-use touch; since 1.16.0 grant expiry on every read, the expired-grant purge and `secret_changed_at`) use the `Psr\Clock\ClockInterface` service when the host registers one (FrameworkBundle does with `symfony/clock`), so tests can freeze time; without it they use the system clock. Doctrine entities still stamp `createdAt` / `updatedAt` / `deletedAt` with the system time (entities cannot receive services, REQ-ORM-001); `VaultExtensionToken::isExpired()` / `touch()` accept an optional `$now`.

Sensitive operations log through the injected `logger` service (`Psr\Log\LoggerInterface`, default Monolog channel `app` when MonologBundle is installed; nothing is logged without a logger). See [SECURITY.md](SECURITY.md#logging) for what is and is not logged.

## Manage Web UI (`web_ui`)

The manage pages follow the UiKit page contract (REQ-UI-003): each page extends a UiKit scaffold
(`@NowoUiKit/page/{dashboard,list,form,settings}.html.twig`) and the host themes every bundle page once in
`nowo_ui_kit` (layouts, CSS stack, theme slots and tokens). Page → scaffold map, data blocks and view models:
[TEMPLATES.md](TEMPLATES.md).

| Option | Default | Description |
|--------|---------|-------------|
| `web_ui.enabled` | `true` | Register the manage UI routes (home, items, shared, trash, item forms, sharing, runtime config). `false` keeps only the browser-extension API |
| `web_ui.path_prefix` | `''` | Prefix prepended to every vault route path (manage UI and browser-extension API), e.g. `/admin` |
| `web_ui.layout_template` | `null` | Layout the pages extend. `null` = `nowo_ui_kit.layouts.admin` (recommended). It must render the UiKit canonical blocks: since 2.0 a 1.x layout without them fails the page with a `LogicException` (the bridge was removed) |
| `web_ui.host_note_template` | `null` | 1.18.0: Twig template included under the page header of the home and the items list (block `vault_host_note`; variables `page`, `routes`), e.g. a link to another tool. No `templates` override needed |
| `web_ui.destructive_actions_in_menu` | `false` | 1.18.0: *Move to trash* of the item rows becomes the last (danger) item of a UiKit kebab menu after the inline actions; same confirm dialog |
| `web_ui.header_actions` | `buttons` | `buttons`: one *+ type* button per item type in the header of the items lists. `page_actions`: one *New item* entry in the page-actions menu (UiKit split header) that opens a dialog with the type chooser; the empty list offers it too. UiKit 2.21+ |
| `web_ui.scope_context_template` | `null` | 2.7.0: Twig template rendered above the scope pages (scope list, new scope item, catalogue, health; block `vault_scope_context`; variables `scope`, `page`), e.g. the owner project's header and tabs |
| `web_ui.scope_page_header` | `true` | 2.7.0: `false` hides the UiKit page header of the scope pages (the host draws its own). The header actions stay in `page.header.actions` for the host's page-actions menu, and their dialogs stay on the page |
| `web_ui.scope_list_toolbar` | `false` | 2.7.0: one toolbar card on the scope list: folder chips (only with folders), the search (not folded) and tag chips, instead of the Folders / Tags cards and a separate filter card. *Add folder* becomes a header action that opens a dialog (`vault-folder-dialog`). No toolbar while the list is empty and unfiltered |
| `web_ui.share_secret_route` | `null` | 2.7.0: name of a host route (without parameters) offered as a *Share secret* header action of the scope list, shown to members who may create items (`data-testid="vault-share-secret"`). `null` = no action |
| `web_ui.empty_note_template` | `null` | 2.7.0: Twig template rendered right under the empty state of the scope list (`scope`, `page`) |
| `web_ui.item_form_dialog` | `{enabled: false, view: false, size: lg}` | 2.12.0: the item form in a UiKit remote dialog. `true` / `false` is the shorthand for `{enabled: …}`. `enabled`: the new-item links (header buttons, type chooser, home) and the rows' *Edit* open the form in one dialog shell per page (`vault-item-dialog`); the links keep their `href`. `view` (requires `enabled`, else an `InvalidConfigurationException`): the rows' *View* and the health page's *View* open the read-only item there too. `size`: `md` or `lg`. Markup only: the item routes answer the fragment to any request with the dialog header, whatever this option says. See [USAGE](USAGE.md#item-form-in-a-dialog-2120) |
| `web_ui.templates.<page>` | `{}` | Per-page template override: `home`, `items`, `item_form`, `item_form_dialog` (2.12.0, the dialog fragment), `trash`, `shared`, `share`, `runtime_config`, `scope_items`, `catalogue` (1.16.0), `health`, `export`. Unknown page ids are rejected |

```yaml
nowo_vault:
    web_ui:
        path_prefix: ''             # e.g. /admin
        layout_template: ~          # null = nowo_ui_kit.layouts.admin
        host_note_template: ~       # 1.18.0, e.g. 'vault/_host_note.html.twig'
        destructive_actions_in_menu: false   # 1.18.0
        item_form_dialog:           # 2.12.0; `true` is the shorthand for {enabled: true}
            enabled: false
            view: false             # requires enabled
            size: lg                # md | lg
```

Host note template example (`templates/vault/_host_note.html.twig`):

```twig
<p class="{{ nowo_ui_class('muted', page.bundle) }}">
    {{ 'app.vault.secret_hint'|trans }} <a href="{{ path('app_secret_new') }}">{{ 'app.vault.share_a_secret'|trans }}</a>
</p>
```

All `web_ui` keys are YAML-only (never stored in the runtime DB settings).

### Layout and project chrome

Set the project layout **once** for every Nowo bundle in UiKit; the layout (or a one-file bridge) renders the canonical
blocks `nowo_ui_document_title`, `nowo_ui_head`, `nowo_ui_styles`, `nowo_ui_page_header`, `nowo_ui_flashes`,
`nowo_ui_content`, `nowo_ui_modals`, `nowo_ui_scripts`:

```yaml
nowo_ui_kit:
    layouts:
        admin: 'layouts/admin.html.twig'
```

```twig
{# templates/layouts/admin.html.twig — bridge to the project layout #}
{% extends 'base.html.twig' %}
{% use '@NowoUiKit/layout/_bridge.html.twig' %}

{% block title %}{{ block('nowo_ui_bridge_title') }}{% endblock %}
{% block stylesheets %}{{ parent() }}<link rel="stylesheet" href="{{ asset('css/nowo-ui.css', 'nowo_ui_kit') }}">{{ nowo_ui_tokens() }}{{ block('nowo_ui_bridge_assets') }}{% endblock %}
{% block body %}{{ block('nowo_ui_bridge_body') }}{% endblock %}
{% block javascripts %}{{ parent() }}{{ include(nowo_ui_partial('scripts', nowo_ui_bundle|default(null))) }}{{ block('nowo_ui_bridge_end') }}{% endblock %}
```

Only when the vault pages must use a **different** layout than the other bundles, set
`nowo_vault.web_ui.layout_template`. The vault pages stack their own assets in the canonical blocks with
`{{ parent() }}`: `vault.css` (asset package `nowo_vault`) in `nowo_ui_styles`, `vault.js` in `nowo_ui_scripts`; the
host layout keeps its global CSS / JS. The bundle ships no default layout and never loads a CSS framework from a CDN.

### CSS stack, icons and row actions

Inherited from UiKit (one theme per host); the vault markup has no framework classes of its own (theme slots +
`nowo-ui-*` / `vault-*` hooks):

```yaml
nowo_ui_kit:
    css_framework: bootstrap5      # bootstrap5 | bootstrap4 | tabler | tailwind | foundation | custom | none
    icon_set: bootstrap-icons      # bootstrap-icons | tabler-icons | ux_icon | svg_inline | none
    row_actions_display: icon      # icon | text | icon_text
    theme:
        tokens: { primary: 'var(--brand)' }
        bundles:
            NowoVaultBundle: { classes: { table: 'data-table data-table--dense' } }   # vault-only exception
```

Examples per stack:

| Stack | `nowo_ui_kit` |
| --- | --- |
| Bootstrap 5 / Tabler | `css_framework: bootstrap5` (or `tabler`), `icon_set: bootstrap-icons` (or `tabler-icons`) |
| Tailwind | `css_framework: tailwind`, `icon_set: svg_inline` |
| Foundation | `css_framework: foundation`, `icon_set: svg_inline` |
| Own styles | `css_framework: custom` (semantic `nowo-ui-*` only), `theme.classes` / `theme.tokens` map them to the design system |

Form fields use the FormKit profile `vault` (seeded by the bundle: `nowo-ui-input` on every field, translated
placeholders / help only); the host form theme (`twig.form_themes` / `nowo_form_kit.css_framework`) styles them.

### Per-page templates

```yaml
nowo_vault:
    web_ui:
        templates:
            items: 'vault/items.html.twig'   # extends '@!NowoVaultBundle/vault/items.html.twig', overrides one data block
```

### Keys removed in 2.0

Deprecated since 1.15; setting one fails the build with the key to set instead.

| Removed | Replacement |
| --- | --- |
| `route_prefix` | `web_ui.path_prefix` |
| `templates.layout` | `web_ui.layout_template` (`null` = `nowo_ui_kit.layouts.admin`) |
| `templates.<page>` | `web_ui.templates.<page>` (`templates.index` → `home`) |
| `css_framework` | `nowo_ui_kit.css_framework` (+ `icon_set`); the Twig global `nowo_vault_css_framework` was removed too |

## CSRF protection

The manage UI requires Symfony CSRF protection: every mutating action (trash, restore, purge, folder / tag actions,
sharing and revocation, runtime config, password generator) validates a token, and the item / share / folder forms use
the form CSRF extension. With `web_ui.enabled: true` the container **refuses to compile** when
`security.csrf.token_manager` or the form CSRF extension is missing, or `framework.form.csrf_protection` is `false`
(`CsrfProtectionPass`, fail closed). `symfony/security-csrf` is a hard dependency. An API-only install (browser
extension) sets `web_ui.enabled: false`.

## Firewall

Document `nowo_vault.firewall` in your `security.yaml`. Protect manage routes with host `access_control` (and keep `allow_unauthenticated: false` in production). Feature checks ask `VaultAccessPolicyInterface` inside the controllers.

## Database-backed runtime configuration

Optional storage for **runtime** settings that can change without redeploying YAML. Bootstrap options always stay in YAML/env.

```yaml
nowo_vault:
    config_storage:
        enabled: true
        cache_pool: cache.app   # Symfony cache pool for merged config
    routes:
        runtime_config:
            path: /tools/vault/runtime-config
            name: nowo_vault_runtime_config
```

When `enabled: true`, Doctrine creates/uses `{table_prefix}_settings` (default `vault_settings`) with JSON overrides. The bundle merges **YAML baseline → DB overrides**, validates the result, and caches it under `nowo_vault.runtime_config.merged`. The manage UI exposes a runtime settings page at `routes.runtime_config` (admin roles only).

### YAML-only (bootstrap — never stored in DB)

| Key | Reason |
|-----|--------|
| `user_class` | Required before ORM metadata |
| `table_prefix` | Names the settings table itself |
| `database.*` | Connection bootstrap |
| `config_storage.*` | Enables/disables DB storage |
| `security.access_checker` | DI service id |
| `team_membership_resolver` | DI service id |
| `routes`, `web_ui.*`, `dashboard_route`, `firewall` | Routing and UI bootstrap |
| `security.*_roles` | Role lists (not `access_checker`) |
| `client_api.*` | DI service ids, routes and tables |

When storing `encryption_key` in the database, install `nowo-tech/doctrine-encrypt-bundle` and configure a bootstrap Halite/Defuse key (`DOCTRINE_ENCRYPT_KEY` or secret file). The column `vault_settings.encryption_key` is encrypted at rest via `#[Encrypted]`. Without that bundle the key is **not** stored in the database: `VaultRuntimeConfigWriter` refuses it, the runtime config screen shows a warning, and `nowo:vault:reencrypt --persist-new-key` exits before re-encrypting.

The runtime config screen only stores a key when **no key exists yet** (neither YAML/env `nowo_vault.encryption_key` nor a DB key), and only a valid base64 32-byte libsodium key. Once a key encrypts items, rotate it with `nowo:vault:reencrypt --persist-new-key` (see [ENCRYPTION-KEY-ROTATION.md](ENCRYPTION-KEY-ROTATION.md)); generating or pasting a new key would make existing items undecryptable.

### DB-eligible (optional overrides in `{table_prefix}_settings`)

Only these keys are persisted when using `VaultRuntimeConfigWriter`:

| Key | Notes |
|-----|-------|
| `encryption_key` | Stored in dedicated encrypted column (DoctrineEncryptBundle) |
| `max_attachment_bytes` | Upload limit (`config_values` JSON) |
| `password_field.level` | Password strength only (`weak`, `medium`, `strong`) |

All other configuration remains YAML/env-only and is not editable through the runtime settings UI.

### Updating from your application

Inject `VaultRuntimeConfigWriter` and persist partial overrides:

```php
use Nowo\VaultBundle\Config\VaultRuntimeConfigWriter;

final readonly class VaultSettingsManager
{
    public function __construct(private VaultRuntimeConfigWriter $writer) {}

    public function tightenUploadLimit(): void
    {
        $this->writer->update(['max_attachment_bytes' => 256_000]);
    }

    public function revertToYamlDefaults(): void
    {
        $this->writer->reset();
    }
}
```

Each `update()` or `reset()` **invalidates the Symfony cache** so the next request reloads from the database.

After changing `routes` in the database, run `bin/console cache:clear` so Symfony rebuilds the route cache.

Read effective config at runtime via `VaultRuntimeConfigProvider::get()`.

## Browser extension

Optional Chrome/Firefox extension API (Bearer token auth, not session CSRF). See [Browser extension guide](BROWSER-EXTENSION.md).

| Option | Default | Description |
|--------|---------|-------------|
| `browser_extension.enabled` | `false` | Register extension API routes |
| `browser_extension.token_ttl` | `86400` | Bearer token lifetime (seconds, min 60) |
| `browser_extension.max_login_items` | `1000` | Upper bound of login items (own first, most recently updated first, then shared) decrypted per `/logins` lookup (REQ-PERF-001). A warning is logged when the limit truncates the scan |
| `browser_extension.authenticator` | null | Custom `VaultBrowserExtensionAuthenticatorInterface` service id |
| `browser_extension.user_provider` | null | User provider for the default password authenticator |
| `browser_extension.firewall` | null | Firewall whose user checker the default authenticator runs (`security.user_checker.<firewall>`: the firewall `user_checker`, or its chain incl. UserKit's account-status checker). Null = auto: the firewall named `main` if present, else the first firewall with security enabled. An unknown firewall fails at container compile time. Ignored when `user_checker` is set |
| `browser_extension.user_checker` | null | Explicit user checker service id run by the default authenticator (`checkPreAuth` before the password, `checkPostAuth` after); wins over `firewall`. Null resolves the firewall checker (see `firewall`); only without any secured firewall does it fall back to the `UserCheckerInterface` alias |
| `browser_extension.cors_allowed_origins` | `[]` | CORS whitelist; empty allows any `chrome-extension://` and `moz-extension://` origin; when set, only the listed origins (list your extension ID, e.g. `chrome-extension://<id>`); use `*` in dev only |
| `browser_extension.login_rate_limit.enabled` | `true` | Cache-backed brute-force protection on login |
| `browser_extension.login_rate_limit.max_attempts` | `5` | Failed logins per client IP + username before lockout |
| `browser_extension.login_rate_limit.max_attempts_per_ip` | `20` | Failed logins per client IP across **all** usernames before that IP is locked out (credential stuffing). A successful login does not clear this counter. `0` disables the per-IP bucket. Raise it when many users share one egress IP (NAT, proxy) |
| `browser_extension.login_rate_limit.interval_seconds` | `900` | Lockout window (seconds) |
| `browser_extension.login_rate_limit.cache_pool` | `cache.app` | Symfony cache pool for attempt counters |

Example:

```yaml
nowo_vault:
    browser_extension:
        enabled: true
        user_provider: security.user.provider.concrete.app_user_provider
        # firewall: main          # optional; defaults to "main" or the first secured firewall
        # user_checker: app.checker  # optional explicit override (wins over firewall)
        token_ttl: 86400
        cors_allowed_origins: []   # any extension origin; list chrome-extension://<id> to pin yours
        login_rate_limit:
            max_attempts: 5
            max_attempts_per_ip: 20
            interval_seconds: 900
```

### Purging expired tokens

Schedule hourly (or daily) cleanup of expired Bearer tokens:

```bash
php bin/console nowo:vault:extension-tokens:purge
```

See [Encryption key rotation](ENCRYPTION-KEY-ROTATION.md) for `nowo:vault:reencrypt`.

Example cron:

```cron
0 * * * * cd /var/www/app && php bin/console nowo:vault:extension-tokens:purge --no-interaction
```

## Scope vaults (`scopes`)

Since 1.16.0 items, folders and tags can be owned by a **scope** of your application (a project, an organization)
instead of a user. YAML only (never editable from the runtime-config screen).

| Option | Default | Description |
|--------|---------|-------------|
| `scopes.enabled` | `false` | Registers the scope routes and allows scope rows |
| `scopes.access_resolver` | `null` | Service id implementing `Nowo\VaultBundle\Security\VaultScopeAccessProviderInterface`. **Required** when enabled (the container fails to compile otherwise) |

```yaml
nowo_vault:
    scopes:
        enabled: true
        access_resolver: App\Vault\ProjectScopeAccessResolver
```

| `scopes.routes` | `[]` | 2.7.0: host mounts of the scope pages (see below). Requires `enabled` |
| `scopes.fallback_redirect` | `false` | 2.7.0: with `routes`, a GET of a `/scopes/{scope}` page whose scope a mount serves answers **301** to the mounted URL (query string kept). The redirect happens after the membership check and after the page's own permission check (create, catalogue, health), so a non-member or a member without that right gets the deny status, not the mount |

The resolver returns, for a user and a scope key, `null` (not a member: no access to anything in the scope, grants
included) or a `VaultScopeAccess` (`baseline` permission on every scope item or `null` for explicit grants only,
`catalogue`, `health`, `create`). It is called at most once per (user, scope) per request and never cached across
requests, so a user who leaves a scope loses access on the next request. Scope keys match
`^[a-z0-9][a-z0-9_-]{0,127}$`; a malformed key never reaches the resolver. See
[examples/AccessControl.md](examples/AccessControl.md#scope-vaults).

### Mounting the scope pages under a host URL (2.7.0)

`scopes.routes` mounts the scope pages again under a host prefix, so a project's vault lives at
`/projects/{id}/vault` next to the project's other tabs:

```yaml
nowo_vault:
    scopes:
        routes:
            - prefix: '/projects/{id}/vault'      # absolute, whole-segment placeholders, no {scope} / {type}
              name_prefix: project_vault          # project_vault_items, _item_new, _folder_create, _catalogue, _health
              resolver: App\Vault\ProjectScopeRoutes
              requirements: { id: '\d+' }
```

| Mounted route | Path | Methods |
| --- | --- | --- |
| `<name_prefix>_items` | `<prefix>` | GET |
| `<name_prefix>_item_new` | `<prefix>/items/new/{type}` | GET, POST |
| `<name_prefix>_folder_create` | `<prefix>/folders` | POST |
| `<name_prefix>_catalogue` | `<prefix>/catalogue` (with `catalogue.enabled`) | GET |
| `<name_prefix>_health` | `<prefix>/health` (with `health.enabled`) | GET |
| `<name_prefix>_item_view` | `<prefix>/items/{itemId}` | GET |
| `<name_prefix>_item_edit` | `<prefix>/items/{itemId}/edit` | GET, POST |

The item pages keep the scope context. The item must belong to the scope the mount resolved, otherwise the answer is
404 (the item of another scope, a personal item and an unknown id look the same). A scope is never read from the query
string. The item pages use `{itemId}` in the route, so the host prefix may keep `{id}` for its own parameter, and the
prefix must not use `{scope}`, `{type}` or `{itemId}`. Placeholders must start with a letter: `{_controller}`,
`{_format}` and the like are routing attributes and are refused. A `name_prefix` whose route names would replace a
route of the bundle (for example `nowo_vault`, which would give `nowo_vault_items`) is refused at compile time.

The import prefix of the `nowo_vault` routes applies to the mounts. `web_ui.path_prefix` does not.

The resolver implements `Nowo\VaultBundle\Routing\VaultScopeRouteResolverInterface`:

```php
final class ProjectScopeRoutes implements VaultScopeRouteResolverInterface
{
    public function scopeFor(array $parameters): ?string      // ['id' => '42'] => 'project-42', null => 404
    {
        return ctype_digit($parameters['id'] ?? '') ? 'project-' . $parameters['id'] : null;
    }

    public function parametersFor(string $scope): ?array       // 'project-42' => ['id' => 42], null = not this mount
    {
        return preg_match('/^project-(\d+)$/', $scope, $m) === 1 ? ['id' => (int) $m[1]] : null;
    }
}
```

It is a mapping, not an access check. On a mounted request the bundle maps the parameters to the scope key at
`kernel.controller` (after the firewall). A refused mapping or an invalid key is answered like a non-member: without a
signed-in user (or without vault access) the firewall entry point applies, otherwise the configured
`security.deny_status` (403 by default, 404 when set), so an unknown id and a project you do not belong to give the
same status. The scope controller then checks membership through `scopes.access_resolver`, exactly as on the
`/scopes/{scope}` routes.

**Keep resolvers pure mappings.** `scopeFor()` must not look the id up in the host's database to decide existence or
visibility, and must not throw for unknown ids: return `null` and let the bundle answer. Cover the mount prefix with
`access_control` in the host's `security.yaml` (for example `^/projects` with `ROLE_USER`), so anonymous requests are
sent to the login before any mapping runs. Every scope URL the
bundle generates goes to the first mount whose `parametersFor()` serves the scope: links, chips, form actions,
pagers, back links and the redirects after a save. In templates, use `nowo_vault_scope_path(routes, key, scope, params)`.
Keep both methods cheap and stateless: they run for every generated scope URL and must hold no per-request memo
(FrankenPHP worker mode).

## Temporary grants (`grants.temporary`)

| Option | Default | Description |
|--------|---------|-------------|
| `grants.temporary.min_ttl` | `PT5M` | Shortest lifetime accepted by `VaultGrantService::grantAs()` (ISO 8601 duration) |
| `grants.temporary.max_ttl` | `P30D` | Longest lifetime |
| `grants.temporary.max_permission` | `read` | `read` or `write`. `admin` is refused by the config tree: it includes Share, so a temporary grantee could mint grants that outlive its own |
| `grants.temporary.ui` | `false` | Adds an expiry choice (never, 1 hour, 1 day, 1 week, a date) to the share form |

A temporary grant stops working at `expiresAt` on every read (strict: active while `now < expiresAt`, using the
injected clock). Schedule the housekeeping command, which deletes expired rows and emits `GRANT_EXPIRED` once per row:

```bash
php bin/console nowo:vault:grants:purge-expired [--batch-size=500] [--limit=N] [--dry-run]
# {"expired":3,"dry_run":false}
```

## Catalogue (`catalogue`)

| Option | Default | Description |
|--------|---------|-------------|
| `catalogue.enabled` | `false` | Registers the `catalogue` route (`/tools/vault/scopes/{scope}/catalogue`). Needs `scopes.enabled` |
| `catalogue.per_page` | `50` | Entries per catalogue page (1–500) |

The catalogue shows, to scope members whose `VaultScopeAccess::$catalogue` is true (or whom a
`CATALOGUE_ACCESS_CHECK` listener grants), the id, title, type, scope tag names and the **date** of the last change of
every active item that is not *Hidden from the catalogue*. See [SECURITY](SECURITY.md#catalogue-leakage) for what this
discloses.

## SearchKit group (`search_kit`)

Since 1.21.0. **Opt-in**: nothing is registered unless you set `search_kit.enabled: true`, and only when
nowo-tech/search-kit-bundle 1.9 or later is installed (PHP 8.3 or later). See [USAGE](USAGE.md#header-search-searchkit).

| Option | Default | Description |
|--------|---------|-------------|
| `search_kit.enabled` | `false` | `true` registers the SearchKit group `vault_items` (item names only). Hosts switch it on explicitly |
| `search_kit.priority` | `0` | Tag priority of the group among the SearchKit providers (its position) |
| `search_kit.max_candidates` | `100` | Items read and access-checked per search (1–1000): bounds the checks, the visible total and the deepest results page |

```yaml
nowo_vault:
    search_kit:
        enabled: true
        priority: 10
        max_candidates: 100
```

With `scopes.enabled`, scope vaults are searched only when a `VaultEvents::SEARCH_SCOPES` listener names them. SearchKit's
own switch applies too (`nowo_search_kit.groups.vault_items: { enabled: false }` or a `priority`). The group is sensitive:
SearchKit leaves it out while `nowo_search_kit.recent.enabled` is true and `recent.revalidate` is false.

## Reveal (`reveal`)

| Option | Default | Description |
|--------|---------|-------------|
| `reveal.auto_hide_seconds` | `30` | Seconds a revealed value stays in its input (`vault.js`); `0` = until *Hide* |
| `reveal.revealable_fields` | `{}` | Payload keys the reveal route answers, per item type (`login: [password, note, username]`). Types not listed answer their secret fields. Secret fields are never rendered whatever this option says |
| `reveal.rate_limit.enabled` | `true` | Limits of the web reveal, copy and attachment routes (on top of `security.secret_access_rate_limit`) |
| `reveal.rate_limit.per_user_per_minute` | `30` | |
| `reveal.rate_limit.per_user_per_hour` | `300` | |
| `reveal.rate_limit.per_user_item_field_per_minute` | `10` | |
| `reveal.rate_limit.cache_pool` | `cache.app` | PSR-6 pool shared by all workers (not an array pool) |

Over a limit the route answers 429 with `Retry-After`, logs a warning and dispatches `REVEAL_THROTTLED`.

## Client API (`client_api`)

The API for native clients (2.10.0). Nothing is registered until `principal_resolver` is set. How to use it:
[USAGE](USAGE.md#client-api-2100).

```yaml
nowo_vault:
    client_api:
        principal_resolver: App\Vault\ClientPrincipals
        context_policy: App\Vault\ClientContexts
        context_header: X-Org-Id
        token_revoker: App\Vault\ClientTokens
        recent_check: App\Vault\ClientChecks
        reveal: true
```

| Option | Default | Description |
|--------|---------|-------------|
| `client_api.principal_resolver` | `null` | Service implementing `VaultClientPrincipalResolverInterface`: whose token is this. Turns the API on |
| `client_api.context_policy` | `null` | Service implementing `VaultClientContextPolicyInterface`: the vaults of a context. Required with the resolver |
| `client_api.context_header` | `X-Vault-Context` | Request header with the context key |
| `client_api.token_revoker` | `null` | Service implementing `VaultClientTokenRevokerInterface`, for `POST /logout`. It must end a session by its token alone: the principal can be null. Without it the token lives until it expires, and `/me` says so |
| `client_api.recent_check` | `null` | Service implementing `VaultClientRecentCheckInterface`: the proof behind a check secret. Required by `reveal` |
| `client_api.recent_check_max_age` | `600` | Seconds a proof is good for, 60 to 1800. Use never extends it |
| `client_api.reveal` | `false` | Clients can open values. With `true` you also state that your application audits reveals (`ITEM_REVEALED`, `ITEM_COPIED`); the vault cannot detect a missing listener |
| `client_api.item_limits.read.hour` / `.day` | `20` / `60` | Different items one person opens through clients. Exact. Can be changed, not turned off |
| `client_api.secret_access_rate_limit.enabled` | `false` | 2.11.0: requests of clients that open values count in a budget of their own, per person over all devices, and no longer in `security.secret_access_rate_limit` nor `reveal.rate_limit`, so a busy client never blocks the web pages. Budget rows of a person who stops using a client stay until the daily purge. Exact, in the database with the item limit. Off: they share the web budget |
| `client_api.secret_access_rate_limit.max_requests` / `.window_seconds` | `60` / `60` | That budget: requests (1 to 10,000) in a sliding window (1 to 3,600 seconds). Every request counts, the same item again too. Spent: `429 rate_limited` with `Retry-After`, `REVEAL_THROTTLED` (window `client_secret_access`) |
| `client_api.budgets.invalid_token` | `60` | Requests a minute without a valid token, per IPv4 address or IPv6 /64 network |
| `client_api.budgets.token` | `120` | Requests a minute per session |
| `client_api.budgets.cache_pool` | `cache.app` | PSR-6 pool shared by all workers (not an array pool) |

A missing service, one that does not implement its interface, or a switch without what it needs fails the build. The
limits of [`reveal.rate_limit`](#reveal-reveal) and `security.secret_access_rate_limit` count client reveals too, unless
`client_api.secret_access_rate_limit` is on: then clients spend neither.
Behind a proxy set `framework.trusted_proxies`, or every client has the address of the proxy.

`nowo:vault:client-api:purge` deletes the uses older than a day of people who stopped using a client. Run it once a day.

## Password health (`health`)

Since 1.16.0. YAML only.

| Option | Default | Description |
|--------|---------|-------------|
| `health.enabled` | `false` | Registers the `health` route (`/tools/vault/scopes/{scope}/health`). Needs `scopes.enabled`. `VaultHealthReportProviderInterface` works without it (e.g. `reportForPersonalVault()` from a host page) |
| `health.max_items` | `2000` | Login items above which a report is refused (`VaultHealthTooLargeException`, 413 on the route) |
| `health.cache_ttl` | `0` | Seconds a report is cached per viewer; `0` = never. Only the flags, titles and group numbers are cached, never a value or a fingerprint |
| `health.min_interval_seconds` | `10` | One **computed** report per viewer and owner per window (429 + `Retry-After` on the route, `VaultHealthThrottledException` for direct calls); `0` = no limit. Every computed report decrypts each examined password and may call the breach checker once per password |
| `health.breach_cache_ttl` | `86400` | Seconds a breach-checker answer is kept per item and secret change (keyed by the item id and `secret_changed_at`, never by the value; failures are not cached); `0` = never |
| `health.cache_pool` | `cache.app` | PSR-6 pool of the report cache, the throttle and the breach answers; share it between workers |
| `health.breach_checker` | `null` | Service id implementing `VaultBreachCheckerInterface` (`isBreached(#[SensitiveParameter] string): ?bool`). Use a k-anonymity range API: never send the password or its full hash |
| `health.policy_resolver` | `null` | Service id implementing `VaultPasswordPolicyResolverInterface` (`forOwner(VaultOwner): ?VaultPasswordPolicy`). Option null = `health.policy` for every owner. A resolver that answers null for an owner: `health.policy` in the health report, no rule on save |
| `health.policy.min_length` | `12` | Shorter passwords are weak |
| `health.policy.min_classes` | `3` | Character classes required (1–4: lowercase, uppercase, digits, symbols) |
| `health.policy.max_age_days` | `365` | A password whose secret last changed earlier is *old* |
| `health.policy.enforce_on_save` | `false` | Validate typed login passwords in the item form (create, and edit when a new value is typed) |

Scope reports need `VaultScopeAccess::$health` (host resolver) and a `HEALTH_ACCESS_CHECK` that is not denied. They
cover the scope's active login items **the viewer may View**; the others are counted as *without access* and never
compared, so a report cannot say that a password equals one the viewer cannot open.

## Decrypted personal export (`export`)

Since 1.16.0. YAML only. Off by default; when enabled the container fails to compile without `reauth_checker`.

| Option | Default | Description |
|--------|---------|-------------|
| `export.enabled` | `false` | Registers `personal_export` (`GET /tools/vault/export`) and `personal_export_download` (`POST`) |
| `export.reauth_checker` | `null` | Service id implementing `Nowo\VaultBundle\Security\VaultReauthenticationProviderInterface`. **Required** when enabled; there is no default implementation |
| `export.reauth_max_age` | `300` | Seconds a re-authentication stays fresh (1–900, checked against the bundle clock; 30 s of clock skew tolerated) |
| `export.accepted_primary_factors` | `[password]` | Primary factors accepted in the proof (add `sso_reauth` for SSO-only users re-authenticated with `prompt=login`) |
| `export.accepted_mfa_factors` | `[totp, webauthn]` | Required when the proof says MFA is enrolled. Recovery codes are not accepted by default |
| `export.formats` | `[json, csv]` | Offered formats; the first is preselected |
| `export.max_items` | `5000` | 413 above, before any byte |
| `export.max_bytes` | `52428800` | Estimated file size (`SUM(LENGTH(ciphertext))` + 512 bytes per item; attachments stay base64 in JSON); 413 above |
| `export.include_attachments` | `true` | Attachments (base64) in the JSON file; never in CSV |
| `export.cooldown_seconds` | `600` | One export per user per window (429 + `Retry-After`); `0` disables it |
| `export.cache_pool` | `cache.app` | PSR-6 pool of the cooldown and of the used proof ids; share it between workers |
| `export.lock_factory` | `lock.factory` | Symfony Lock factory service (`symfony/lock`, `framework.lock`): the proof check, consume and cooldown run under a per-user lock, so two parallel POSTs cannot both pass. The default is ignored when the service does not exist; any other id must exist (the container fails to compile otherwise, so a typo cannot silently drop the lock); `null` disables it. Use a store shared by all web nodes (Redis, a database); `flock` covers one host only |
| `export.csv_raw_values` | `false` | `false`: a CSV cell starting with `= + - @`, tab or CR gets a leading `'` (formula injection: people with Write access to an item can edit it). `true`: exact values (a migration file; open it in a spreadsheet at your own risk). JSON is always exact |

```yaml
nowo_vault:
    export:
        enabled: true
        reauth_checker: App\Vault\Security\ReauthChecker
```

See [USAGE](USAGE.md#decrypted-export) for the hook and [SECURITY](SECURITY.md#personal-data-and-decrypted-export-1160)
for the host obligations.

## Standard Symfony host

Zero configuration beyond `user_class` (your Doctrine user entity) and `encryption_key`: attribute mapping, Doctrine
relations to your users table, your security user as the vault user, and the vault's own private entity manager (it
never flushes yours):

```yaml
nowo_vault:
    user_class: App\Entity\User
    encryption_key: '%env(VAULT_ENCRYPTION_KEY)%'
```

The host services named by `security.access_checker`, `team_membership_resolver`, `scopes.access_resolver` and
`export.reauth_checker` implement the framework-free interfaces (`VaultAccessPolicyInterface`,
`VaultTeamMembershipProviderInterface`, `VaultScopeAccessProviderInterface`, `VaultReauthenticationProviderInterface`;
the 1.x interfaces taking `UserInterface` / `Request` were removed in 2.0, see
[UPGRADING](UPGRADING.md#ports)). You may alias an interface to your service instead of configuring it; the user
lookup and the health report are replaced that way (`VaultUserDirectoryInterface`,
`VaultHealthReportProviderInterface`). A service, alias or decorator that does not implement the interface fails the
build.

## DDD / hexagonal host

Opt-in: plain PHP users referenced by id, the shipped XML mapping, the vault's own unit of work and only
framework-free ports (see [USAGE](USAGE.md#ddd--hexagonal-host)).

```yaml
nowo_vault:
    user_class: App\Infrastructure\Security\SecurityUser
    user_mapping: id
    database:
        mapping_type: xml            # or register_mapping: false and map the XML yourself
    security:
        access_checker: App\Infrastructure\Vault\VaultAccess          # VaultAccessPolicyInterface
    team_membership_resolver: App\Infrastructure\Vault\VaultTeams     # VaultTeamMembershipProviderInterface
```

```yaml
# config/services.yaml
Nowo\VaultBundle\Support\VaultUserDirectoryInterface: '@App\Infrastructure\Vault\VaultUserDirectory'
```

