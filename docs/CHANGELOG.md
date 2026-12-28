# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Table of contents

- [[Unreleased]](#unreleased)
- [[2.12.0] - 2026-12-28](#2120---2026-12-28)
- [[2.11.0] - 2026-12-23](#2110---2026-12-23)
- [[2.10.0] - 2026-12-21](#2100---2026-12-21)
- [[2.9.0] - 2026-12-21](#290---2026-12-21)
- [[2.8.0] - 2026-12-16](#280---2026-12-16)
- [[2.7.0] - 2026-12-15](#270---2026-12-15)
- [[2.6.1] - 2026-12-13](#261---2026-12-13)
- [[2.6.0] - 2026-11-27](#260---2026-11-27)
- [[2.5.1] - 2026-11-26](#251---2026-11-26)
- [[2.5.0] - 2026-11-26](#250---2026-11-26)
- [[2.4.0] - 2026-11-23](#240---2026-11-23)
- [[2.3.0] - 2026-11-23](#230---2026-11-23)
- [[2.2.1] - 2026-11-22](#221---2026-11-22)
- [[2.2.0] - 2026-11-22](#220---2026-11-22)
- [[2.1.1] - 2026-11-22](#211---2026-11-22)
- [[2.1.0] - 2026-11-21](#210---2026-11-21)
- [[2.0.0] - 2026-11-21](#200---2026-11-21)
- [[1.21.2] - 2026-11-20](#1212---2026-11-20)
- [[1.21.1] - 2026-11-20](#1211---2026-11-20)
- [[1.21.0] - 2026-11-19](#1210---2026-11-19)
- [[1.20.1] - 2026-11-19](#1201---2026-11-19)
- [[1.20.0] - 2026-11-19](#1200---2026-11-19)
- [[1.19.3] - 2026-11-13](#1193---2026-11-13)
- [[1.19.2] - 2026-11-12](#1192---2026-11-12)
- [[1.19.1] - 2026-11-12](#1191---2026-11-12)
- [[1.19.0] - 2026-11-12](#1190---2026-11-12)
- [[1.18.0] - 2026-11-12](#1180---2026-11-12)
- [[1.17.1] - 2026-11-11](#1171---2026-11-11)
- [[1.17.0] - 2026-11-11](#1170---2026-11-11)
- [[1.16.0] - 2026-11-05](#1160---2026-11-05)
- [[1.15.2] - 2026-11-05](#1152---2026-11-05)
- [[1.15.1] - 2026-10-30](#1151---2026-10-30)
- [[1.15.0] - 2026-10-30](#1150---2026-10-30)
- [[1.14.0] - 2026-10-29](#1140---2026-10-29)
- [[1.13.0] - 2026-10-28](#1130---2026-10-28)
- [[1.12.0] - 2026-10-28](#1120---2026-10-28)
- [[1.11.1] - 2026-10-28](#1111---2026-10-28)
- [[1.11.0] - 2026-10-28](#1110---2026-10-28)
- [[1.10.0] - 2026-10-28](#1100---2026-10-28)
- [[1.9.0] - 2026-10-26](#190---2026-10-26)
- [[1.8.2] - 2026-10-24](#182---2026-10-24)
- [[1.8.1] - 2026-10-18](#181---2026-10-18)
- [[1.8.0] - 2026-10-13](#180---2026-10-13)
- [[1.7.0] - 2026-10-13](#170---2026-10-13)
- [[1.6.0] - 2026-10-13](#160---2026-10-13)
- [[1.5.1] - 2026-10-13](#151---2026-10-13)
- [[1.5.0] - 2026-10-09](#150---2026-10-09)
- [[1.4.8] - 2026-09-27](#148---2026-09-27)
- [[1.4.7] - 2026-08-24](#147---2026-08-24)
- [[1.4.6] - 2026-08-20](#146---2026-08-20)
- [[1.4.5] - 2026-08-19](#145---2026-08-19)
- [[1.4.4] - 2026-08-19](#144---2026-08-19)
- [[1.4.3] - 2026-08-19](#143---2026-08-19)
- [[1.4.2] - 2026-08-19](#142---2026-08-19)
- [[1.4.1] - 2026-08-18](#141---2026-08-18)
- [[1.4.0] - 2026-08-04](#140---2026-08-04)
- [[1.3.0] - 2026-08-03](#130---2026-08-03)
- [[1.2.0] - 2026-07-30](#120---2026-07-30)
- [[1.1.5] - 2026-07-29](#115---2026-07-29)
- [[1.1.4] - 2026-07-22](#114---2026-07-22)
- [[1.1.3] - 2026-07-16](#113---2026-07-16)
- [[1.1.2] - 2026-07-13](#112---2026-07-13)
- [[1.1.1] - 2026-07-08](#111---2026-07-08)
- [[1.1.0] - 2026-07-05](#110---2026-07-05)
- [[1.0.0] - 2026-07-04](#100---2026-07-04)

## [Unreleased]

## [2.12.0] - 2026-12-28

### Added

- `web_ui.item_form_dialog` (`{enabled, view, size}`, `true` / `false` as shorthand; off by default): the item form in a
  UiKit remote dialog. The new-item links (header buttons, type chooser, home) and the rows' *Edit* open it in one
  shell per page (`vault-item-dialog`); with `view`, the rows' *View* and the health page's *View* too. The links keep
  their `href` (no-JS and modified clicks open the page). See [USAGE](USAGE.md#item-form-in-a-dialog-2120).
- The item routes (`item_new`, `scope_item_new` and its host mounts, `item_edit`, `item_view`) answer the fragment
  `web_ui.templates.item_form_dialog` (`_item_form_dialog.html.twig`) to a request with the dialog header (UiKit's
  configured name, e.g. `X-Beacon-Dialog`): 200 / 422 fragments, 204 + redirect header after a save (success flash on the
  next page), the edit conflict as 422 + root error + `X-Error-Code`. `Vary` on the dialog header on every answer.
- Templates `_item_form_fields.html.twig` (block `vault_item_form_fields`, shared by page and dialog, with
  `vault_item_form_type_fields` / `vault_item_form_organise_fields`), `_dialog_openers.html.twig` (macros),
  `_item_dialog_shell.html.twig`, `_item_dialog_assets.html.twig`; variables `dialog` / `dialogFormId` on the item
  templates and `nowo_vault_item_form_dialog` on every page; `VaultPages::ITEM_DIALOG`, `itemFormDialog()`,
  `itemFormDialogView()`, `itemFormDialogSize()`, `VaultPageFactory::itemDialogOpener()`.
- Translations `vault.item_dialog.new_title`, `edit_title`, `view_title`, `close` (7 locales).

### Changed

- `bindRevealButtons(root, signal?)` and `bindStrengthFeedback(root, signal?)` take any `ParentNode` and an optional
  `AbortSignal`: idempotent per root (`data-vault-reveal-bound`), every listener registered with the signal, aborting
  wipes the revealed values and clears the auto-hide timers. `bindRevealButtons(document)` keeps working.
- After a save the page answers `303 See Other` (was `302`) to the same list URL.
- `VaultScopeController` takes UiKit's `RemoteDialogResponder` (optional, autowired).

### Security

- Item form fields now carry autocomplete and password-manager hints. The form tag and the descriptive fields have
  `autocomplete="off"`; `password`, `cvv` and `cardPin` have `autocomplete="new-password"`; every secret field and the
  username carry the ignore attributes of the common password managers (`data-1p-ignore`, `data-lpignore`,
  `data-bwignore`, `data-form-type="other"`); the secret text fields (`secureNote`, `cardNumber`, `documentNumber`,
  `note`) have `spellcheck="false"`, `autocapitalize="none"` and `autocorrect="off"`. The constants live on
  `VaultItemFormType` (`HINT_OFF`, `HINT_NEW_PASSWORD`, `MANAGER_IGNORE`, `NO_TEXT_ASSIST`, `FORM_ATTRIBUTES`). See
  [SECURITY](SECURITY.md#secret-fields) and [UPGRADING](UPGRADING.md#to-2120).

[2.12.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.12.0

## [2.11.0] - 2026-12-23

### Added

- `VaultClientSharedContextPolicyInterface`: a context policy of the client API can answer about colleagues with the
  context of the request (`mayOpenSharedFromInContext()`), without keeping request state in the service. When the
  `client_api.context_policy` service implements it, the vault asks it instead of `mayOpenSharedFrom()`. See
  [USAGE](USAGE.md#client-api-2100).
- `client_api.secret_access_rate_limit` (off by default): requests of API clients that open values get a budget of their
  own, per person over all devices (60 a minute by default), and no longer spend `security.secret_access_rate_limit` nor
  `reveal.rate_limit`. The caller states it explicitly (`VaultFieldRevealer::reveal()` / `revealDetails()` argument
  `ownClientBudget`).
  Exact, counted in the database together with the item limit. A spent budget answers `429 rate_limited` and sends
  `REVEAL_THROTTLED` with the window `client_secret_access`.
- `REVEAL_FAILED` (`VaultRevealFailedEvent`): a reveal, copy, details or attachment download that passed every check and
  then could not be given out. It carries the person, the item, the field names, the purpose, the reason
  (`decryption_failed`, `audit_failed`, `limit_unavailable`), the channel (`web`, `extension` or the client's) and the
  client origin. Never a value.

- An optional token family on `VaultClientPrincipal` (`family`), passed on to `VaultClientOrigin::$family`,
  `VaultClientDeniedEvent::getFamily()` and `VaultRevealFailedEvent::getFamily()`. Null when the resolver gives none.

### Changed

- The client API now sends `CLIENT_DENIED` for every `503 unavailable` of a known person, with the error `unavailable`,
  a reason (`check_unavailable`, `decryption_failed`, `limit_unavailable`, `audit_failed`) and the origin of the call.
  The answer to the client is unchanged.

[2.11.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.11.0

## [2.10.0] - 2026-12-21

### Added

- Client API for native clients with a bearer token, version 1, at `/api/vault/v1`: `/me`, `/vaults`, `/items`,
  `/items/{id}`, `/folders`, `/tags`, `POST /items/{id}/reveal` and `POST /logout`. Off until
  `client_api.principal_resolver` is set. Your application resolves the token, decides which vaults belong to a context
  and proves that the person is there; the vault checks everything again for every id. See
  [USAGE](USAGE.md#client-api-2100), [CONFIGURATION](CONFIGURATION.md#client-api-client_api),
  [SECURITY](SECURITY.md#client-api-2100) and the [OpenAPI file](openapi/vault-client-v1.yaml).
- `VaultClientCheckSecret`: makes, hashes and compares the check secret a client needs to open a value.
- An exact limit of different items one person opens through clients: 20 an hour and 60 a day, over all devices, kept in
  the database. With the API on it also counts `VaultClientItemsInterface::reveal()`.
- Events `CLIENT_DENIED`, `CLIENT_LIMIT_REACHED` and `CLIENT_LOGGED_OUT`: ids and codes only.
- Command `nowo:vault:client-api:purge`, only when the API is on.
- Personal data: `client_item_uses` in the export, the erasure and `VaultErasureResult`.

### Changed

- `VaultBrowserExtensionAuthEvent` can no longer be serialized, because it holds a password.

### Fixed

- A temporary grant given with an expiry in another time zone than the server's ended early or late, by the difference
  between the two zones. The expiry is now converted to the server's zone before it is stored and compared. See
  [UPGRADING](UPGRADING.md#to-2100).
- A console command or a main request that a listener ran inside a vault write dropped the vault's entity manager, and the
  write failed. The manager now stays until the write has ended, and the notifications of the write are kept.
- An item, folder or tag id that is not valid UTF-8 or has a NUL byte gave a database error on PostgreSQL in the query port and the
  repositories. It is now answered like an unknown id.
- `VaultGrantService::grantAs()` accepted an item or folder id in other letter case on MySQL and MariaDB, and stored a grant
  with that spelling, which gave no access. It now refuses it (`actor_cannot_share`), as the grant ports already did. The
  other services that take a raw id still find the row there, with the access of that row; the client API and the web
  routes work with the exact id. `revokeAs()` still removes a grant stored like that.

### Security

- The password of a browser extension login is a sensitive parameter everywhere, and no dump of
  `VaultBrowserExtensionAuthEvent` shows it. It could appear in a stack trace with `zend.exception_ignore_args=Off`.

[2.10.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.10.0

## [2.9.0] - 2026-12-21

### Added

- Services for API clients: `VaultClientItemsInterface`, `VaultClientFoldersInterface` and `VaultClientGrantsInterface`.
  Every call has an origin and the owner key it expects, says "unknown" and "not allowed" apart only to a person who can
  see the row, checks access again on the locked row, and applies the item form's password policy. `patch()` changes only
  what it is given (`VaultItemPatch`); trash and restore can be repeated. No route, option or migration. See
  [USAGE](USAGE.md#client-services-290).
- `getClientOrigin()` on every event a client call can cause: the `VaultClientOrigin` of that call, or null.
- `VaultItemChangeEvent::getChangedFields()`: the names of the fields a save changed, never a value.
- The client services' `create()` and `restore()` take `allowSharedFolder` like `patch()`: an item created in a folder
  with active grants, or restored into a folder that got grants while it was in the trash, is refused with
  `VaultMoveSharesItemException` unless the caller allows it.

### Changed

- `FOLDER_CHANGED` (`renamed`, `trashed`, `restored`, `purged`) and `TAG_CHANGED` (`created`, scope tags) carry the id of
  the acting user; it was null before.
- `VaultItemCommandsInterface::move()` and the item edit page lock the target folder before the item, like the client
  services. Two moves that cross no longer wait for each other until one of them fails with a lock conflict.
- `DoctrineOrmVaultGrantRepository::findOne()` locks the grant's row (and a folder grant's folder) inside a transaction
  and reads the row again from the database. See [UPGRADING](UPGRADING.md#to-290).
- `TransientStorageFailure` is in the `@throws` of the client service interfaces.

### Fixed

- Granting the same permission to the same person or team twice failed with a unique constraint error on MySQL and
  MariaDB. It is now a success (`VaultGrantResult::Unchanged`) with no second row and no event, on every database. A
  grant that was revoked meanwhile is still created again.
- A grant on a folder waits for an item that is being moved into the folder by the new client services, and the move
  sees every grant given before it. The share page did not lock the folder.
- `VaultRevealedValue` hides its value from `VarDumper` and `var_export()` too; only `print_r()` and `var_dump()` hid it
  before. The bundle itself never dumped one. The object can no longer be cloned.
- The documentation of `VaultPasswordPolicyResolverInterface` did not cover saves: a null policy means no rule on
  save, and `health.policy` in the health report.
- An item, folder or grant id that is not valid UTF-8 gave a database error on PostgreSQL in the 2.1 command ports; it is
  now answered like an unknown id.

### Security

- Grantee ids are validated before the grant rules run: an id that is empty, longer than 128 characters, not valid
  UTF-8 or holds a control character is refused with `grantee_not_allowed`. Before, such an id could be compared by the
  rules in one form and stored by the database in another. Affects 1.16.0 to 2.8.x. Advisory: Low, after the 2.9.0
  release.
- Item titles, fields and tags, and folder names, are marked `#[\SensitiveParameter]` in the item and folder commands,
  the item creator and updater, the tag and folder services and the payload cryptographers, and the closures of the
  write units no longer capture them. With `zend.exception_ignore_args=Off`, the trace of an exception thrown by a
  listener during a write could hold them. Affects 2.1.0 to 2.8.x.

[2.9.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.9.0

## [2.8.0] - 2026-12-16

### Changed

- **Card primary action (UiKit 2.86).** The list card's copy of *New item* (`web_ui.header_actions: page_actions`) is now drawn by UiKit: the header entry is marked `cardPrimary` (only while the list has rows) and the items / scope items lists set `cardPrimaryAction: true`. Same routes, label, dialog and gates; the copy keeps the test id `vault-new-item-card` and sits at the top right of the table card, and it carries the header entry's variant (secondary).
- `nowo-tech/ui-kit-bundle` constraint `^2.86.1` (was `^2.68`).

### Removed

- The interim template `ui/_card_primary_action.html.twig`, the `nowo_vault_card_primary` template variable and the `.vault-card-primary` CSS.

### Deprecated

- `VaultPageFactory::cardPrimaryAction()` and `VaultPages::CARD_PRIMARY_ATTRIBUTE` (no longer used); removed in 3.0.

[2.8.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.8.0

## [2.7.0] - 2026-12-15

### Added

Beacon asks VA-SCOPE-LAYOUT and CARD-PRIMARY (item 3); every option is off by default, so a 2.6 host sees no change
unless it opts in.

- **Scope route mounting** (`scopes.routes`): mount the scope pages under a host prefix, e.g.
  `{prefix: '/projects/{id}/vault', name_prefix: project_vault, resolver: App\Vault\ProjectScopeRoutes}`. Each mount
  registers `<name_prefix>_items`, `_item_new`, `_folder_create`, `_catalogue` and `_health` (enabled features only).
  The resolver (`Nowo\VaultBundle\Routing\VaultScopeRouteResolverInterface`) maps the route parameters to a scope key
  (`null` = 404) and back. The bundle generates every scope URL (links, chips, form actions, pagers, redirects, back
  links) on the mount through `VaultScopeUrlGenerator` and the Twig function `nowo_vault_scope_path()`. The
  `/scopes/{scope}` routes stay as the fallback; with `scopes.fallback_redirect: true` a GET there answers 301 to the
  mount, but only after the membership check.
- **Owner context slot**: `web_ui.scope_context_template` is rendered above the scope list, the new scope item form,
  the catalogue and the health page (block `vault_scope_context`, variables `scope` and `page`).
  `web_ui.scope_page_header: false` hides the kit page header. The header actions stay in `page.header.actions` for
  the host's page-actions menu, and their dialogs stay on the page.
- **Scope list toolbar** (`web_ui.scope_list_toolbar: true`): one toolbar card holds the folder chips (only when
  folders exist), the search (which no longer folds on its own) and the tag chips. It replaces the Folders and Tags
  cards and the separate filter card. *Add folder* becomes a header action (`View\Action` with `dialogId`
  `vault-folder-dialog`) that opens a dialog with the folder form. No toolbar is drawn while the list is empty and
  unfiltered.
- **Empty state**: the scope list's `EmptyState` has the `lock` icon (the illustrated UiKit layout).
  `web_ui.empty_note_template` is rendered right under it (`scope`, `page`).
- **Password health** is a header action of the scope list (`vault-health-link`) for members with `health`, when
  `health.enabled` is on.
- **CARD-PRIMARY (interim)**: with `web_ui.header_actions: page_actions`, *New item* is drawn again at the top right
  of the list card (`data-testid="vault-new-item-card"`, primary, same type-chooser dialog) on the personal items
  list and the scope list. The empty state keeps its own action. The header entry carries the
  `data-vault-card-primary` mark, which stands in for UiKit's coming `View\Action::$cardPrimary`.
- **Item pages on the mount** (spec item 3): `<name_prefix>_item_view` (`<prefix>/items/{itemId}`) and
  `<name_prefix>_item_edit` are mounted next to the scope pages; the scope list, catalogue and health links, the edit
  redirect and the back link of a scope item stay on the mount. An item that is not in the resolved scope answers 404
  (no cross-scope access, no scope from the query string). A scope item's page now carries its scope, so the owner
  context slot is drawn on it too and its back link goes to the scope list.
- **`web_ui.share_secret_route`**: a *Share secret* header action of the scope list that links to a host route, for
  members who may create items.
- **Security (ZKK-L1)**: a refused or invalid mount mapping answered a fixed 404 before the user gate. It now answers like
  a non-member: `AccessDeniedException` (firewall entry point) without a user or vault access, else `security.deny_status`.
  An unknown id can no longer be told from a project the user does not belong to. Keep resolvers as pure mappings and cover
  the prefix with `access_control` (see CONFIGURATION).
- Configuration now refuses mount placeholders that start with `_` (`{_controller}`, `{_format}`…), `{itemId}`, and a
  `name_prefix` whose route names collide with the bundle's own routes.
- The fallback 301 of the catalogue, health and new item pages follows the page's own permission check.
- Demo: a project vault at `/projects/1/vault` with every option on, and a Playwright spec (`scope-vault.spec.ts`).

[2.7.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.7.0

## [2.6.1] - 2026-12-13

### Changed

- Dependency updates (2026-12) and the code/test fixes the new tool versions require; no runtime change.
- PHP 8.6: `composer.json` allows PHP below 8.7 (was below 8.6). CI adds a forward-compatibility workflow with a
  PHP 8.6 cell and a Symfony 8.2 cell (both stable, no allowed failures).
- Demo: Symfony 8.2.

[2.6.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.6.1

## [2.6.0] - 2026-11-27

### Changed

- **The password generator loads when it opens** (owner rule 2026-11-23, every dialog loads its content on demand). The vault
  home prints one empty remote dialog (`vault-password-generator`) and an opener; the generator is now also the GET of the
  `password_generate` route (`/tools/vault/password/generate`, same `access` feature as the POST): a fragment for
  `X-Nowo-Dialog: 1` with a first password already generated, a redirect to the vault home otherwise. `vault.js` binds its
  generator actions by delegation (no listener per element, none before the dialog opens). `generatorForm` is no longer passed to
  `home.html.twig`; the route now answers `GET` and `POST`.

[2.6.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.6.0

## [2.5.1] - 2026-11-26

### Fixed

- The `📦 [name] script loaded` console banner now prints once per page, even when the script is loaded twice: per-name once-guard (a `Set` on `globalThis`) in `logger.ts`, with a Vitest test and rebuilt assets (REQ-ASSETS-005).
- **Item limit under REPEATABLE READ** (audit ZCM-v-I1, documented): the PostgreSQL plan-limit count after the advisory lock assumes READ COMMITTED; a host that runs item creation inside a REPEATABLE READ (or SERIALIZABLE) transaction reads its snapshot from before the lock and can exceed the limit. `docs/CONCURRENCY.md` now states the requirement.

[2.5.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.5.1

## [2.5.0] - 2026-11-26

### Added

- **UserKit GDPR bridges** (Beacon spec 185 FR-023): with nowo-tech/user-kit-bundle installed, the eraser `vault`
  (priority 180, before host identity erasers) and the export section `vault` (priority -50) are registered
  automatically and call `VaultPersonalDataEraserInterface` / `VaultPersonalDataExporterInterface` with the string form
  of the user's `getId()`. New option `personal_data.user_kit` (default `true`; `false` registers nothing) and
  `personal_data.batch_size` (default 500). Nothing is registered without UserKit.
- **Export parity** (REQ-DATA-004): every erasure step now has its export section. `VaultPersonalDataExporter::export()`
  adds `grants_on_personal` (every grant on the user's personal items and folders, without the creator of a grant made
  by someone else) and `scope_folders_created`; `VaultPersonalDataExporter::ERASURE_SECTIONS` maps each
  `VaultErasureResult` key to its section.
- **Catalogue creator filter** (FR-011): `VaultCatalogueQuery::$ownerId` (exact id, at most 128 characters; a blank,
  unknown or malformed id gives an empty page) and *Everyone* / *Created by me* chips on the catalogue page, which also
  accepts `?owner=<id>`. Entries still carry no creator.
- **Item limits** (FR-020): `VaultEvents::ITEM_CREATE_CHECK` (`VaultItemCreateCheckEvent`) before every new item (pages
  and `VaultItemCommandsInterface::create()` / `createInScope()`): ids and type only, `deny(<code>)`, and a lazy
  `itemCount()` serialised per owner (PostgreSQL: a transaction advisory lock on the owner key, which also covers an
  owner's first item; other platforms: a double `SELECT … FOR UPDATE`), so two creations racing for the last place
  never both pass. A refusal
  re-renders the form (422, generic message) or throws `VaultItemCreateDeniedException` to host code. No listener: no
  limit.
- **Extension tokens per user** (FR-022): `VaultExtensionTokenCommandsInterface` (`listForUser()`, `revoke()`,
  `revokeAll()`) with `VaultExtensionTokenView` (id and dates, never the hash) and `EXTENSION_TOKEN_REVOKED`
  (`VaultExtensionTokenRevokedEvent`) after the commit. Another user's token id answers like an unknown one.
- The item form shows errors of the whole form (a refused creation, an invalid CSRF token) above its first field.

### Changed

- **Personal data erasure inside an open transaction** joins it: no transaction or savepoint of its own per chunk, so
  the caller's (UserKit's) commit or rollback decides for the whole erasure. Outside a transaction it still commits per
  chunk. Joined, `PERSONAL_DATA_ERASED` and the erasure's `GRANT_REVOKED` always wait for the outermost commit and are
  dropped on rollback, whatever `events.after_host_commit` says (doctrine/dbal 4: the connection hook is now wired
  whenever DBAL offers it; on DBAL 3 they leave at once).
- The personal-data eraser and exporter, and the catalogue creator filter, bind the user reference the user reference
  resolver builds (`getReference(user_class, id)`) instead of the user directory's stand-in object, so a directory that
  answers references without user objects works with the relation mapping.
- Dev: nowo-tech/user-kit-bundle ^1.24 in require-dev (suggested for the GDPR bridges); dependency refresh.

### Fixed

- **Lost savepoint** (REQ-RUNTIME-003): a vault statement that failed inside your transaction after the server had
  already dropped its savepoint (MySQL / MariaDB deadlock) reported "SAVEPOINT … does not exist" instead of the deadlock,
  so the conflict was not recognised as retryable. The original failure is now rethrown.

[2.5.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.5.0

## [2.4.0] - 2026-11-23

### Changed

- **Console**: `vault.js` now logs one line on load, `📦 [vault] script loaded, build: 2026-11-23 14:05 UTC` (a readable UTC build time; the line never had a build value before). The time comes from the committed `build-info.json` (`{sourceHash, builtAt}`): the source hash stays the change detector, `builtAt` is reused while the sources are unchanged and renewed only when they change, so rebuilding unchanged sources never rewrites the committed assets (no wall-clock stamp, no git date).

### Added

- **Console**: quiet switch for the script-loaded line: `<html data-nowo-console="quiet">` or `globalThis.NOWO_CONSOLE = 'quiet'` prints nothing. The default is unchanged.

[2.4.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.4.0

## [2.3.0] - 2026-11-23

### Changed

- Lazy dialogs (symfony-beacon rule 2026-11-23, "every dialog loads its content on demand"): the vault lists no longer print one confirm `<dialog>` (title, message, POST form + CSRF) per row. Every vault table (items, shared, trash, scope items, grants of the share page) now prints ONE shared confirm dialog (UiKit 2.68 `confirm_shared`, id `nowo-ui-table-confirm`) filled from the row toggle when it opens, and the folder / tag chips of the items list share one more (`vault-chips-confirm`). Each row keeps its own hidden POST form, target and CSRF token; CSRF checks, access checks and the REQ-RUNTIME-003 transactions are unchanged, and no secret value reaches the page (the toggles carry the same title / message texts the per-row dialogs showed). Items list with 50 rows, 3 folders and 2 tags: 55 confirm dialogs → 2, 288,782 → 246,759 bytes. New bundle `table` partial `@NowoVaultBundle/ui/_table.html.twig` (`VaultPages::TABLE_PARTIAL`, prepended as `nowo_ui_kit.theme.bundles.NowoVaultBundle.partials.table`; it extends the host / kit `table` partial with `confirm_shared` on, a host value wins); the vault `row_actions` partial forwards `confirm_shared` to its kebab menu. Requires `nowo-tech/ui-kit-bundle` `^2.68`.

- Rector (`make rector-dry` passes again): `VaultSearchScopesEvent::valid()` (private) is a regular method; two test helpers were tidied. `rector.php` skips `ArrayToFirstClassCallableRector` for `src/Doctrine/ExactCollation.php` (the `is_callable([$connection, 'getServerVersion'])` probe targets a method doctrine/dbal 3 keeps private). No behaviour change.
- CI: new `release-gates` job runs the four release gates (`make rector-dry`, `validate-phpdoc`, `validate-translations`, `check-twig-extra`) in full mode, so a gate failure shows on the PR instead of at release time (CI only, no change to shipped code).

[2.3.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.3.0

## [2.2.1] - 2026-11-22

### Fixed

- Translations: `vault.form.email` is now "Correo electrónico" (es) and "E-mail" (it) instead of the English "Email". `TranslationCatalogueTest` also fails now on a non-es value identical to the Spanish one (longer than 12 characters) unless allow-listed per locale as genuinely shared, and on stale entries of that allow-list. 

[2.2.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.2.1

## [2.2.0] - 2026-11-22

### Added

- `web_ui.header_actions` (`buttons` | `page_actions`, default `buttons`): with `page_actions` the items list (and the scope items list) has one *New item* entry (a UiKit `View\Action` in the page-actions menu, UiKit split header, never a filled button) instead of one *+ type* button per item type. The entry opens a UiKit dialog (`vault-new-item-dialog`) that lists one create link per type, with the same `data-testid` hooks (`vault-new-<type>`, `vault-scope-new-<type>`) and the active folder kept. The empty items list offers the same entry as its action. With the UiKit compact header and `compact_actions: bar` the host reads `page.header.actions` (the one entry) for its top-bar menu and no second menu is rendered; the dialog stays in the page. Needs UiKit 2.21+; the dialog needs UiKit's dialog script (loaded by the UiKit layouts). Behind an option because it replaces eight links with a dialog that needs JavaScript to open, which is more than a presentation change. New: `VaultPages::headerActionsInPageMenu()`, `VaultPageFactory::itemTypeActions()` / `newItemAction()` / `newItemChoices()`, `vault/_new_item_dialog.html.twig`, translation keys `vault.action.new_item`, `vault.new_item.title`, `vault.new_item.description` in the seven shipped locales.

### Changed

- The *Share* page's empty grants list renders through UiKit's `empty` partial (one sentence) instead of a bordered paragraph. The other lists (items, shared, trash, catalogue, health) already used `empty` with a single sentence. Texts are unchanged.

### Fixed

- A new `TranslationCatalogueTest` fails on missing keys and on non-en values identical to English of any length unless allow-listed per locale (acronyms, protocols, loanwords, true cognates), and on stale allow-list entries.

[2.2.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.2.0

## [2.1.1] - 2026-11-22

### Changed

- **Query port pages in SQL where SQL is already exact** (audit YF-D1): `VaultItemQueryInterface::find()` and
  `count()` read one page with SQL `LIMIT`/`OFFSET` and the total with SQL `COUNT` instead of one scalar row per
  candidate of the owner (O(owner size), about 100k rows for a large scope). Only where the database compares the
  owner byte for byte and there is no exact-title filter: a scope owner, or the id mapping when the live `creator_id`
  column has the binary NO PAD collation (MySQL `utf8mb4_0900_bin`, MariaDB `utf8mb4_nopad_bin`, read from
  `information_schema` on every call, `varchar` only), a deterministic collation on a `varchar` / `text` column
  (PostgreSQL, outside a transaction: a failed catalog read would abort it) or is on SQLite. Any other platform and a
  failing catalog read keep the exact path (audit YL-L1, YL-L2). The page and the total are two statements. The page's owners are
  still re-checked with `===` in PHP, and a row that fails the re-check answers through the exact path. The relation
  mapping, an exact title, SQL Server and a column without its binary collation keep the exact path; both paths return
  the same items, pages and totals (tests with look-alike rows on MySQL, MariaDB and PostgreSQL).

### Fixed

- **Grant command refusals are logged** (audit YF-D4): the `actor_cannot_share` refusals `VaultGrantCommandsInterface`
  decides itself (an inexact resource id in `grant()`, an unknown or empty grant id in `revoke()`) now write the same
  `Vault grant refused.` notice as every other grant refusal (ids only; a revoke of an unknown grant logs its
  `grant_id` and no resource). The caller's answer is unchanged.

[2.1.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.1.1

## [2.1.0] - 2026-11-21

Target: **2.1.0** (minor, additive: DDD-host checklist B1, B4, B7, B8; REQ-ARCH-001 rules 1, 3 and 7). Nothing is
removed, no signature or default behaviour changes; see [UPGRADING](UPGRADING.md#to-210).

### Added

- **Id-based command ports** (B1): `Service\VaultItemCommandsInterface` (`create`, `createInScope`, `update` with an
  optional edit token, `move`, `retag`, `moveToTrash`, `restore`, `purge`), `Service\VaultFolderCommandsInterface`
  (`create`, `createInScope`, `rename`, `moveToTrash`, `restore`, `purge`), `Service\VaultGrantCommandsInterface`
  (`grant`, `revoke`, `listForResource`) and `Service\VaultTagCommandsInterface` (`delete`). They take a `VaultUserRef`
  (a reference by id is looked up again through the user directory) and ids, re-check access at the call with the
  rules of the vault pages, run in one vault write unit and return read models.
- **Read models** `View\VaultItemView` (metadata and the edit token, never a payload value or the ciphertext),
  `View\VaultFolderView`, `View\VaultGrantView` and `View\VaultItemPage`.
- **Item query port** (B7): `Service\VaultItemQueryInterface` (`find`, `count`, `findById`, `findByIds`) over
  `Dto\VaultItemCriteria` (owner by user id, scope key or owner key; type, folder or no folder, tag, exact title,
  title fragment, trash state via `Enum\VaultTrashFilter`, sort via `Enum\VaultItemSort`, page of at most 500). A
  system read on the vault's private manager: no access check, ids and exact titles compared byte for byte.
- **Access checks by id** (B8): `Service\VaultAccessCheckInterface` (`canAccessItem`, `canAccessFolder`,
  `isItemReadOnly`, `itemPermissions`, `scopeAccess`) for a `VaultUserRef` and resource ids, with the decisions of
  `VaultAccessGuard`.
- `VaultItemUpdater::move()` (internal to the item command port).
- Pre-release audit YF, applied in the ports before the tag: the commands lock their row with `SELECT … FOR UPDATE`
  and refuse a row deleted meanwhile; `grant()` refuses a resource id that is not byte-exact; `move()` of a scope item
  needs a folder the actor may use; folder `rename()` needs the owner; the item query pages and counts by byte-exact
  ids (canonical integer keys with the relation mapping); unknown, trashed and denied resources answer alike.
- **Opt-in `events.after_host_commit`** (B4, REQ-ARCH-001 rule 7; default `false`, the 2.0 timing; the default becomes
  `true` in 3.0): when on, the change events (`ITEM_CHANGED`, `FOLDER_CHANGED`, `TAG_CHANGED`, `GRANT_*`) written
  inside a transaction your code opened on the vault's connection (the vault's unit is then a savepoint) wait for your
  outermost commit instead of firing when the vault's unit ends; a rollback (or a rolled-back savepoint around the
  write) drops them. Committed events are dispatched at the next idle point (the next vault change outside a
  transaction, or the end of the request, message or command), never inside the commit call. doctrine/dbal 4 only;
  with DBAL 3 the option has no effect. Worker mode: what is held is released or dropped at every boundary and emptied
  at the next main request.

### Deprecated

- For host code, the entity / `UserInterface` signatures of `VaultItemCreator::create()` / `createInScope()`,
  `VaultItemUpdater::update()`, `VaultFolderService::create()` / `createInScope()` / `rename()`,
  `VaultTagService::syncItemTags()` / `deleteForCreator()`, the `VaultTrashService` methods,
  `VaultGrantService::grantAs()` / `revokeAs()` and `VaultAccessGuard::canAccessItem()` / `canAccessFolder()` /
  `isItemReadOnly()` / `resolvePermissionMap()` / `resolveScopeAccess()`: use the id-based ports above. They keep working
  and become internal to the bundle in 3.0.

[2.1.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.1.0

## [2.0.0] - 2026-11-21

Target: **2.0.0** (major, REQ-ARCH-001 rules 1, 3 and 6). Only what 1.x deprecated is removed; see
[UPGRADING](UPGRADING.md#to-200). Encryption, key rotation, re-authentication, reveal limits and every access
decision are unchanged.

### Removed

- **`database.private_entity_manager: false` and the 1.18 wiring** (deprecated since 1.19.0): the vault no longer reads
  and writes its rows through the application's manager named by `database.entity_manager`, never flushes the
  application's pending changes and never resets that manager after a failed write. `false` fails the container build.
  The container parameter `nowo_vault.private_entity_manager` is removed. `VaultWriteUnit` (internal) runs on the
  private manager only.
- **The six deprecated host ports and their service aliases** (deprecated since 1.19.0):
  `Security\VaultAccessCheckerInterface`, `Security\VaultTeamMembershipResolverInterface`,
  `Security\VaultScopeAccessResolverInterface`, `Security\VaultReauthenticationCheckerInterface`,
  `Support\VaultUserLocatorInterface`, `Service\VaultHealthReporterInterface`. The internal gates ask only the
  framework-free twins; the "both are asked, the weaker answer wins" bridge for decorators of the deprecated access
  ports, the legacy gate modes (`Port\VaultPortMode`) and their three build notices are removed. The built-ins
  implement only the twins (their `canAccess()` / `getTeamIdsForUser()` / `resolve()` / `find()` / `forScope()` /
  `forPersonalVault()` methods are gone).
- **The `UserInterface` members of the hook events** (deprecated since 1.19.0): `getUser()` of the item, folder,
  read-only, field-reveal, catalogue and health events; `getViewer()`, `getListSubject()`, `setListSubject()` of
  `VaultItemListQueryEvent`; `getViewer()` of `VaultItemListResultEvent`; `getActor()` of `VaultGrantPolicyCheckEvent`;
  `getGrantedBy()` of `VaultGrantListQueryEvent`; `VaultBrowserExtensionAuthResult::success()` and `getUser()`.
- **`VaultItem::getCreator()`, `VaultFolder::getCreator()`, `VaultTag::getCreator()`, `VaultGrantService::grant()` and
  `revoke()`** (deprecated since 1.16.0, owner answer Q1).
- **The 1.15 configuration keys** `route_prefix`, `templates.*` and `css_framework` (each fails the build with the key
  to set instead), **the Twig global `nowo_vault_css_framework`** (class `Twig\VaultExtension`), the container
  parameter `nowo_vault.css_framework`, the copy of `css_framework` to `nowo_ui_kit`, **the 1.x layout bridge**
  `vault/_legacy_layout.html.twig` and the page variables `nowo_vault_legacy_layout` / `nowo_vault_legacy_blocks`.

### Changed

- **The private entity manager is the only mode** (REQ-ARCH-001 rule 6). `database.private_entity_manager: true` is
  accepted as a no-op with a deprecation (removed in 3.0, owner answer Q4); unset no longer raises a notice.
- **A removed host-facing path fails the container build** with a message naming what to do: a service behind a port
  whose class does not implement the framework-free interface or still implements a removed one (it cannot be loaded),
  a decorator of a removed port id, a service registered under a removed port id, an alias of a removed port id whose
  class does not implement the twin, an application class registered by resource discovery (`#[AsAlias]`, `#[AsDecorator]`) that
  still implements a removed port (`RemovedPortsPass`), and a decorator of a port without its interface.
- **Your alias of a removed port id keeps working when its class implements the twin** (audit VT200-M1; the 1.17 way
  to replace the user lookup): the twin is aliased to that service with a build-time deprecation (removed in 3.0). An
  alias of the twin to another service fails the build. A service registered under a removed id fails the build
  (audit VT200-M2): 1.21 never used it (its own alias of the id replaced it and the built-in served the port), so
  adopting it would change access; alias the twin to it, or remove it.
- **A layout without the UiKit canonical blocks** (`web_ui.layout_template`) fails the page with a `LogicException`
  that says what to do, instead of being wrapped by the removed bridge.
- CI runs on the `1.x` maintenance branch too.
- Demo: runs in UiKit's demo platform shell (`nowo-tech/ui-kit-bundle` ^2.60; shared top bar, aside, page header and section cards; no demo stylesheet or `<style>`). Demo only, no bundle change.

### Security

- 1.x receives security fixes for 6 months after 2.0.0: fixes rated Moderate and above are backported to the last
  1.x minor; Low ones are fixed in 2.x only (SECURITY.md).

[2.0.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v2.0.0

## [1.21.2] - 2026-11-20

### Fixed

- No more Twig deprecation: the legacy-layout probes of `VaultPages` called `Twig\Environment::mergeGlobals()` (deprecated since twig/twig 3.14); they read the globals with `getGlobals()`, which gives the same context for the empty array they passed, on every Twig version the constraint allows. A test asserts that probing a layout raises only the bundle's own bridge deprecation.

[1.21.2]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.21.2

## [1.21.1] - 2026-11-20

### Changed

- Requires `nowo-tech/transaction-doctrine` ^1.8.1 (fixes GHSA-9wh3-m3m5-jffx and GHSA-65w2-9r4h-848g).

### Fixed

- Configuration tree split so the bundle compiles on PHP 8.3+ thread stacks of 512 KiB (FrankenPHP Alpine images): `Configuration::getConfigTreeBuilder()` was one fluent chain that needed more than 512 KiB of stack to compile ("Maximum call stack size ... reached during compilation"). It is now built by one private method per section, with the same builder calls in the same order, so the tree, its defaults, validation and reference dumps are unchanged. A test compiles the sources and builds the tree under a 512 KiB stack.

[1.21.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.21.1

## [1.21.0] - 2026-11-19

### Added

- **SearchKit group `vault_items`, opt-in** (`nowo_vault.search_kit.enabled: true`; off by default). With
  nowo-tech/search-kit-bundle `^1.9` installed (PHP 8.3 or later; optional, in `suggest`), the header search lists the
  vault items the viewer may open, matched on their **name only**. A row shows the name, the item type and the folder
  name when the viewer may see that folder; there is no "see all" link. Secret values, notes, URLs, attachments, custom
  fields, tags and history are never matched, shown or decrypted.
  - Every row Vault itself refuses is filtered in SQL, so it never takes a slot of the candidate window: candidates are
    own items, items shared by an active item grant or by a grant on a folder with the item's owner (user or team),
    and items of member scope vaults named by `SEARCH_SCOPES`; never the trash. Rows denied only by host listeners
    (`ITEM_ACCESS_CHECK`, SearchKit's `item_visibility`) are filtered in PHP: never shown or counted, but they can
    still take window slots.
  - Vault's own `VaultAccessGuard` then checks the window in one batch (`ITEM_ACCESS_CHECK` listeners included),
    followed by SearchKit's visibility event.
  - Sensitive group: off while SearchKit keeps recents in the browser without revalidation. Two queries per search.
    Built on SearchKit's `EntitySearchDefinition`; worker-safe.
  - New options `search_kit.enabled` (default `false`), `search_kit.priority`, `search_kit.max_candidates`; new
    translation key `vault.search_kit.group` (7 locales).
- **`VaultEvents::SEARCH_SCOPES`** (`VaultSearchScopesEvent`): host listeners name the scope vaults the group searches for
  a viewer (`limitTo()`, `exclude()`, `excludeAll()`). Fail closed: without a listener no scope vault is searched, and the
  scope access resolver is asked about the named scopes only.

### Changed

- **`vault_grants.grantee_id` gets the binary NO PAD collation with `user_mapping: relation` too** (MySQL / MariaDB:
  `utf8mb4_0900_bin` or `utf8mb4_nopad_bin`, as with the id mapping since 1.19.3). The column holds team ids, which the
  search's SQL compares: team `Ops`, `Öps` or `ops ` never matches `ops`. Access was already exact (the guard compares
  grantee ids in PHP). A relation-mapping host whose database platform is unknown at cache warmup still builds its
  metadata: the column stays as it was and a warning is logged. Needs a schema migration (see UPGRADING).

[1.21.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.21.0

## [1.20.1] - 2026-11-19

### Changed

- **nowo-tech/transaction-doctrine `^1.7.1`** (was `^1.6`; the demo lock follows). The vault's conflict listener now
  detects a lock conflict through transaction-doctrine's bounded walk (`TransientFailureClassifier::findConflict()`,
  `ThrowableWalk`: `getPrevious()` and Messenger's wrapped exceptions, each throwable once, at most 256) instead of
  walking `getPrevious()` by hand. A write unit's uncommitted `ConcurrencyConflict` reaching a vault route now answers
  409 + `CONFLICT_001` (it was a 500 unless a deadlock sat in its chain). Unique violations and lost connections are
  still never conflicts.
- **`forManagers()` is not used, on purpose.** The vault's write unit is a one-attempt `DoctrineTransactionRunner`
  (no replay), not transaction-doctrine's replaying `WriteUnit`: it never repairs any manager but the one it runs on.
  The UI2-1 check holds and is now covered by a kernel test: with the private entity manager a failed unit (domain
  refusal or storage error) writes only through the vault's manager and leaves the application's manager open, with
  its entities managed and nothing pending.

### Fixed

- **Commit tracking follows every manager that maps the vault (audit UE3-CF-1).** With
  `conflict_response.commit_tracking: bundle` the vault's commit-tracking middleware wrapped only the connection of
  `database.entity_manager`. It now also wraps the connection of every entity manager whose mapping covers
  `Nowo\VaultBundle\Entity`, so a commit on such a manager is never missed (CONFLICT_002). The host's other connections
  are still left alone.
- **A stray `CommitLedger` service no longer silences CONFLICT_002 (audit UE3-CF-2).** The vault dropped its own
  middleware and ledger as soon as a `Nowo\TransactionDoctrine\WriteUnit\CommitLedger` service existed. It now does so
  only when transaction-doctrine's `nowo_transaction_doctrine.commit_tracking_middleware` exists too (its bundle with
  `commit_detection` on); otherwise nothing fed that ledger and every conflict answered `CONFLICT_001`.

[1.20.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.20.1

## [1.20.0] - 2026-11-19

### Added

- **Conflict answers (REQ-RUNTIME-003 rule 6).** A deadlock, lock wait timeout or serialization failure on a vault route answers **409** (configurable to 503) instead of a 500: `X-Conflict-Code: CONFLICT_001` with `Retry-After` when nothing of the request was committed, `CONFLICT_002` without `Retry-After` after a commit earlier in the request (nowo-tech/transaction-doctrine 1.6 request mark and commit ledger). The browser-extension API and the JSON actions answer their `{"error"}` shape with `"code"` added (and expose the two headers to an allowed extension origin); HTML pages go through your error page with the headers. Unique violations (except a tag created at the same moment: domain 409 `X-Error-Code: VAULT_DUPLICATE_KEY`) and lost connections are not mapped. Your own routes are untouched.
- **`conflict_response` options**: `status` (409 or 503), `retry_after`, `commit_tracking` (`bundle`, `all`, `off`). With transaction-doctrine's `commit_detection` its ledger is reused and the vault adds no middleware.
- **Edit token on the item edit page** (hidden field `editToken`, `VaultItemEditToken`, form option `edit_token`).
- `docs/CONCURRENCY.md`: write paths, codes, host options, residual risks.
- Two-connection race tests on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 (private entity manager and 1.18 mode); the CI job "Databases on … - DBAL 3 / 4" replaces "Id mapping on …" (PostgreSQL 16 instead of 17) and is required, with the new "Dependency floor" job (lowest nowo-tech/transaction-* versions, demo lock check `.scripts/check-demo-lock.py`). `make test-with-db DB=mysql|mariadb|postgres`.

### Changed

- Requires `nowo-tech/transaction-contract` `^1.0` and `nowo-tech/transaction-doctrine` `^1.6`.
- **One transaction per page action (rule 1).** Item create (manage and scope: the item, its catalogue flag and its tags), item edit and folder trash (the detached items and the folder) run in one transaction through the vault's write unit (`DoctrineTransactionRunner`): a failure leaves nothing half-saved. With the private entity manager the unit runs on the vault's manager; in the deprecated 1.18 mode on `database.entity_manager` through `forHostEntityManager()`, which never clears or resets your open manager and **throws LogicException when it holds unflushed changes** (see UPGRADING).
- The change events (`ITEM_CHANGED`, `FOLDER_CHANGED`, `TAG_CHANGED`, `GRANT_*`) dispatched during such a unit are dispatched after its commit, and not at all when it fails. Check and veto events are unchanged.

### Fixed

- **Lost updates when two people edit one item.** A save could silently overwrite another person's save: a page opened before that save wrote back its older fields, and two saves at the same moment could put back the old stored password. The save now locks the item row (`SELECT … FOR UPDATE`), keeps the stored secrets from that locked row, and refuses a page opened before another save with 409 `X-Error-Code: VAULT_ITEM_CHANGED` (nothing saved, the current item shown with a message).
- A lock conflict on a vault page answered a 500 (now 409 + `CONFLICT_*`).
- Two requests creating the same new tag: the second one answered a 500 (now a domain 409 `VAULT_DUPLICATE_KEY`, nothing saved; saving again reuses the tag).

### Documentation

- `VaultUnitOfWorkSubscriber::getSubscribedEvents()` gets its PHPDoc: every public method of `src/` now has a docblock (REQ-CS-001).

### Demo

- The demo is built on UiKit and FormKit (REQ-DEMO-014 / REQ-DEMO-015): `templates/base.html.twig` is UiKit's admin layout with its default theme and a masthead (the Tabler CDN shell, the Tabler Icons CDN stylesheet, the bridge `layouts/admin.html.twig` and `demo.css` are gone), `nowo_ui_kit` uses `css_framework: custom` with `icon_set: svg_inline`, the Twig and TagInput form themes follow UiKit's `nowo_ui_layout` (`nowo_form_kit.css_framework: none`), and the demo requires `nowo-tech/ui-kit-bundle` `^2.52` and `form-kit-bundle` `^2.23`. A new demo migration brings the demo schema up to the current bundle entities (a fresh database failed on `secret_changed_at`). The README screenshots were recaptured for the new shell. No bundle runtime change.

[1.20.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.20.0

## [1.19.3] - 2026-11-13

### Security

- **User id columns are binary NO PAD on MySQL / MariaDB (`user_mapping: id`, REQ-SEC-006, patch 1.19.3):** the
  `utf8mb4_bin` collation of 1.17.0–1.19.2 is PAD SPACE (`usera ` = `usera`). The columns now get `utf8mb4_0900_bin`
  (MySQL 8.0.17+) or `utf8mb4_nopad_bin` (MariaDB). MySQL 5.7, or a `server_version` without its patch number, keeps
  `utf8mb4_bin`, and a warning is logged. The strict id rules and the `===` re-checks are unchanged, so no row was
  reachable by a padded id. Existing tables: detection queries and `ALTER TABLE` in UPGRADING.

### Fixed

- **SQL filter mirroring (audit NZ-I6):** the private manager registers the class of each enabled source filter
  *instance* (not the class named in the source configuration), so the mirror is exact, also when a filter is
  registered again under the same name with another class.

[1.19.3]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.19.3

## [1.19.2] - 2026-11-12

### Fixed

- **Private manager repository factory (audit NX, NZ-M1):** `VaultEntityManager` no longer builds its private entity manager on
  DoctrineBundle's shared `ContainerRepositoryFactory`, which keeps one repository per manager instance for the life
  of the process: every replaced private manager (closed, stale, on another connection, or dropped at a worker
  boundary) stayed in memory, about 58 KB each, in FrankenPHP worker mode (kernel reset false). It uses a
  bundle-owned `PrivateManagerRepositoryFactory` on a clone of the source configuration: service repositories
  (`ServiceEntityRepositoryInterface`, for example the ones a host listener on the shared event manager loads) still
  come from the source factory (the container service, not keyed by manager), every other repository is built and
  kept per manager. Regression test `PrivateManagerRepositoryFactoryTest`.
- **SQL filter mirroring (audit NZ-L1):** a filter registered on the source configuration after the private manager
  exists, or registered again under the same name with another class, is now registered on the private manager too.

[1.19.2]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.19.2

## [1.19.1] - 2026-11-12

### Fixed

- **Console boundary tracking (audit NM, B7):** `VaultUnitOfWorkSubscriber` counted console depth with `++` / `--`
  at priorities +-4096, so a listener that threw or stopped the propagation could leave the counter behind in a
  long-running process, and the outermost command then no longer cleared the bundle's private entity manager (or a
  nested command cleared the outer unit mid-run). Each run is now a frame (command + input) pushed and popped at
  `PHP_INT_MAX`, restoring the message / request state it saved; a frame whose `console.error` listener threw is
  dropped at the next unit boundary; main requests are counted (decremented at `kernel.finish_request`, healed at a
  top-level `kernel.terminate`); `WorkerMessageSkipEvent` (from `messenger:failed:retry`) ends the message unit; the
  subscriber implements `ResetInterface`. Precondition of the leak: a long-running process without the services
  resetter between units. Patch release, no configuration change.

[1.19.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.19.1

## [1.19.0] - 2026-11-12

Target: **1.19.0** (minor). REQ-ARCH-001 batch B7: framework-free twins of the six host ports that took a Symfony
`UserInterface` / `Request` (rule 3), id and reference accessors on the events plus folder and tag change events
(rules 1 and 4), an opt-in private entity manager for the vault rows (rule 6) and an XML mapping of the six entities.
With an unchanged configuration every access decision is the one of 1.18.0 (equivalence matrices against literal
1.18.0 copies, mutation-checked; same HTTP answers for every host shape) and the vault still writes through
`database.entity_manager`; new deprecations appear when the container is built. See
[UPGRADING](UPGRADING.md#to-1190).

### Added

- **Framework-free ports (REQ-ARCH-001 rule 3).** `ValueObject\VaultUserRef` (user id as given, identifier, role
  names; the user object is reachable through `user()` but kept out of every dump, cast, JSON and serialized copy by
  an internal `WeakMap`) and `ValueObject\VaultReauthContext` (purpose, user, method, route; path and session binding
  hidden the same way). New interfaces, each the twin of a now deprecated one:
  `Security\VaultAccessPolicyInterface` (`allowsAccess/Create/List/Revoke(?VaultUserRef)`),
  `Security\VaultTeamMembershipProviderInterface` (`teamIdsOf(VaultUserRef)`),
  `Security\VaultScopeAccessProviderInterface` (`scopeAccessOf(VaultUserRef, string)`),
  `Security\VaultReauthenticationProviderInterface` (`proofFor` / `consumeProof` / `reauthenticationUrl` with a
  `VaultReauthContext`), `Support\VaultUserDirectoryInterface` (`findUser(string): ?VaultUserRef`) and
  `Service\VaultHealthReportProviderInterface` (`reportForScope` / `reportForPersonalVault` with a `VaultUserRef`).
  The built-ins implement both interfaces of their port. The existing config keys (`security.access_checker`,
  `team_membership_resolver`, `scopes.access_resolver`, `export.reauth_checker`) accept a service implementing either
  interface; you can also alias the 1.19 interface yourself. A reference built by your code with `VaultUserRef::ofId()`
  is only a pointer: the vault resolves its id again through the user locator port and uses that answer's identity
  and roles, never the reference's (audit NJ-1). Only a directory answer for exactly the requested id becomes the
  vault's internal stand-in user (the strict id-mapping rules apply to it); the built-in role checker denies a
  reference without a user object. Only the user-locator gate can build the stand-in user (audit NJV-5).
- **Port selection at build time** (`VaultPortsPass`): the 1.19 interface is asked when the service implements it; a
  service implementing only the deprecated interface is asked exactly as in 1.18 (deprecation); a service implementing
  neither fails the build; a decorator of a deprecated interface keeps it asked: for the access checker, team
  membership and scope access together with the 1.19 interface (the weaker answer wins: both must allow, team ids both
  return, the lower standing), for the user locator, the re-authentication hook and the health reporter alone (the
  build fails when the 1.19 interface is served by another service). The deprecated alias is registered only when the
  service implements the deprecated interface. The chosen mode is in `nowo_vault.port.<name>.mode`.
- **Events (rules 1 and 4).** Every hook event with a user gives `get…Ref()` / `get…Id()` (`getUserRef()`,
  `getViewerRef()`, `getActorRef()`, `getGrantedByRef()`, `getListSubjectRef()`, …) and the ids of its resources
  (`getItemId()`, `getFolderId()`, `getOwnerKey()`, `VaultItemListResultEvent::getItemIds()`);
  `VaultItemListQueryEvent::setListSubjectRef()`. New `FOLDER_CHANGED` (`VaultFolderChangeEvent`: created, renamed,
  trashed, restored, purged) and `TAG_CHANGED` (`VaultTagChangeEvent`: created, deleted), ids only, after the vault's
  write. `VaultBrowserExtensionAuthResult::authenticated(VaultUserRef)` and `getUserRef()`.
- **GDPR ports (rule 1).** `Service\VaultPersonalDataEraserInterface` and `Service\VaultPersonalDataExporterInterface`
  (string user ids), aliased to the existing services.
- **Private entity manager (rule 6, opt-in): `database.private_entity_manager: true`.** The repositories and the
  services that read or write vault rows use a bundle-owned entity manager created on the connection, mapping
  configuration and event manager of `database.entity_manager`: a vault write never flushes, clears, closes or resets
  an application manager (1.18 flushed `database.entity_manager`, so your pending changes were committed with the
  vault's, and reset it after a failed write). It is replaced when closed, after a rollback on its connection (DBAL 4
  middleware attached only to that connection) and at every unit-of-work boundary (start and end of the main request,
  of a Messenger message and of the outermost console command); vault changes still pending at a boundary are dropped
  and logged as a warning (entity classes and counts). A host transaction includes the vault rows. The item form reads
  the folder choices through it.
- **XML mapping.** `src/Resources/config/doctrine/*.orm.xml` for the six entities (same tables, columns, indexes and
  constraints as the attributes; parity tested in both user mappings). `database.mapping_type: xml` registers it;
  `database.register_mapping: false` lets you map `Nowo\VaultBundle\Entity` yourself. `database.conditional_mapping`
  works with both.
- Tests: equivalence matrices against literal v1.18.0 copies (`tests/Support/Legacy`) with a source mutation check
  (`scripts/mutation-check-access-matrix.php`, 20 of 20 mutations killed), every host shape through `lint:container`
  and the same HTTP request matrix as the 1.18 wiring, database state equivalence of the 1.18 and private persistence
  (SQLite, MySQL 8.0, MariaDB 11.4, PostgreSQL 17), a DDD host kernel (id mapping, XML mapping, plain PHP users, only
  the 1.19 ports) and a worker test (600 requests, alternating users, services resetter bypassed, flat memory).

### Changed

- The private entity manager is replaced after a rollback only when the rollback undid rows it wrote (tracked per
  transaction nesting level; a rollback of the application's own nested transaction or of a vault savepoint leaves it
  alone, audit NJ-2). With doctrine/dbal 3 there is no rollback middleware (replaced at the next boundary).
- A decorator of the configured service id itself (not of the interface) that lacks the 1.19 interface keeps the
  deprecated interface asked, as in 1.18 (audit NJ-3); so does such a decorator of a decorator, a decorator of the 1.19
  interface that lacks it, or a decorator whose class is unknown at build time (factory; audit NJV-2).
- The private manager also records the transaction level of its bulk DQL / DBAL writes, `refresh()` and loads, so a
  rollback of that level makes it start over (audit NJV-1).
- Users looked up by id through the user locator gate must have exactly the requested id (byte for byte): a
  non-canonical id (`05`, an upper-case UUID) finds nobody.
- Vault bulk DQL and DBAL writes (grant expiry / revoke / update, token purge, the raw token table) run inside a
  savepoint when your code already opened a transaction on the connection: a failing vault statement no longer leaves
  a PostgreSQL transaction aborted.
- With the relation mapping, a `user_class` instance managed by another entity manager than the one that persists the
  vault row becomes a reference of the same id of that manager (Doctrine refused it before: *new entity found through
  the relationship*).
- `VaultFolderService`, `VaultTagService` and `VaultItemFormType` take new optional constructor arguments (event
  dispatcher and clock; the folder entity manager).

### Deprecated (removed in 2.0)

- `VaultAccessCheckerInterface`, `VaultTeamMembershipResolverInterface`, `VaultScopeAccessResolverInterface`,
  `VaultReauthenticationCheckerInterface`, `VaultUserLocatorInterface`, `VaultHealthReporterInterface` (and their
  service aliases when served by a built-in): use the 1.19 twins.
- The `UserInterface` getters of the events (`getUser()`, `getViewer()`, `getActor()`, `getGrantedBy()`,
  `getListSubject()` / `setListSubject()`) and `VaultBrowserExtensionAuthResult::success()` / `getUser()`.
- Not setting `database.private_entity_manager`, and setting it to `false`: the private entity manager is the only
  mode in 2.0.

[1.19.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.19.0

## [1.18.0] - 2026-11-12

Target: **1.18.0** (minor). Closes the seven gaps the Symfony Beacon app found while adopting the personal vault
(A1–A7). Every option that changes what users see is off by default; the defaults keep the 1.17 behaviour except for
the fixes listed under *Fixed* and *Changed*. See [UPGRADING](UPGRADING.md#to-1180).

### Added

- **Host note slot (A1).** `web_ui.host_note_template` (default `null`): a Twig template included under the page
  header of the vault home and of the items list (with `page` and `routes`), inside the new `vault_host_note` block. A
  host can add a line such as a *Share a secret* link without overriding `web_ui.templates.home` / `.items`.
- **`sharing.enabled` (A5, default `true`).** With `false`, every share UI is left out (item and folder *Share*
  actions, the *Shared* badge) and the share and revoke routes (`item_share`, `item_grant_revoke`, `folder_share`,
  `folder_grant_revoke`) are not registered, so they answer 404. The controller actions also answer 404 when a host
  route reaches them. Existing grants and grants created through `VaultGrantService` keep giving access, and the
  *Shared with me* list and its home card stay (the receiving side). Revoke unwanted grants before turning sharing
  off: owners cannot revoke them from the UI afterwards.
- **`web_ui.destructive_actions_in_menu` (A4, default `false`).** Draws *Move to trash* of the item rows (items,
  shared and scope lists) as the last item of a UiKit kebab menu (danger style), after the inline View / Share / Edit
  actions that follow `nowo_ui_kit.row_actions_display`. The confirm dialog and the POST + CSRF form are unchanged. The
  bundle registers its `row_actions` partial for `NowoVaultBundle` only when the option is on (a host value for that
  partial wins).
- **`database.conditional_mapping` (A7, default `false`).** With `true`, `VaultSettings` (`{table_prefix}_settings`)
  is mapped only with `config_storage.enabled` and `VaultExtensionToken` (`{table_prefix}_extension_tokens`) only with
  `browser_extension.enabled`: the schema tool, `doctrine:schema:validate` and `doctrine:migrations:diff` no longer see
  them. The tables of a disabled feature are hidden from the schema tools of the vault connection (DBAL schema asset
  filter), so an existing table is never dropped automatically. While the token entity is not mapped, the
  personal data exporter / eraser and `nowo:vault:extension-tokens:purge` read, erase and purge the rows an earlier
  release left in the token table with plain SQL on the vault connection (byte-exact user id with the id mapping, a
  string comparison of the converted id with the relation mapping; the table's existence is checked first with a
  catalogue query that cannot fail, so a missing table never aborts the host's transaction).
- `VaultItemFormType` option `strength_meter` (default `true`).
- Translation key `vault.action.share` in every catalogue.

### Changed

- **Show / Copy are UiKit icon buttons (A2).** The reveal buttons of the item page are `btn_secondary` + `btn_icon`
  buttons with the kind icons `view` / `hide` / `copy` (they follow `nowo_ui_kit.icon_set` and `action_icons`), a
  visually hidden label, `aria-label` and a tooltip; Hide swaps the eye icon. They sit in a row under the input
  (`.vault-secret-actions`), so on a 390 px phone the password input keeps its width; the PasswordStrength generate
  button wraps under the input below that width too. Pages without the new `<template data-vault-reveal-template>`
  elements (an overridden `item_form` template) keep the 1.16 text buttons.
- **Share label (A5).** The row action reads *Share* in every language (es *Compartir*, de *Teilen*, fr *Partager*,
  it *Condividi*, nl *Delen*, pt *Partilhar*) instead of *Access* / *Acceso* / *Zugriff* / *Accès* / *Accesso* /
  *Toegang* / *Acesso*. It uses the new key `vault.action.share`; `vault.action.access` is kept with the same values.
- **"Vault" translated (A6).** es *Bóveda*, de *Tresor*, fr *Coffre-fort*, it *Cassaforte*, nl *Kluis*, pt *Cofre*
  in the titles, navigation and descriptions (`vault.title`, `vault.nav.vault`, `vault.home.*`, runtime settings
  texts; fr *coffre* became *coffre-fort* in the scope and export texts). Configuration keys, table names and console
  commands quoted in the texts are unchanged.

### Fixed

- **Strength rules on a stored password (A3).** The view page (and an item opened with a read grant) renders a plain
  password field without the PasswordStrength meter. On the edit page the rules are hidden while the input is empty
  (the stored value is never in the page) and evaluated on the value in the input: typed, or revealed with Show (the
  reveal script fires `input` so the meter re-evaluates it in the browser; the value is sent nowhere new).
- **Developer text on the *Shared* page (A6).** `vault.shared.hint` no longer mentions `VaultGrantService` and
  `ITEM_LIST_QUERY`; it is user-facing copy in every catalogue.

[1.18.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.18.0

## [1.17.1] - 2026-11-11

Target: **1.17.1** (patch).

### Security

- **Revoked scope membership kept granting access where the services resetter does not run (pre-existing, affects
  1.16.0 to 1.17.0).** `Security\RequestScopedScopeAccessCache` memoizes the host resolver's answer per (user, scope)
  and was cleared only by `kernel.reset` (`services_resetter`). With the stock Symfony kernel this is not reachable in
  FrankenPHP worker mode: even with `FRANKENPHP_RESET_KERNEL=false`, `Kernel::handle()` → `boot()` runs
  `services_resetter` before every request after the first. It is reachable only where the resetter does not run: a
  host that removes or bypasses `services_resetter` or drives `http_kernel` directly, a long-running console command,
  or a Messenger consumer started with `messenger:consume --no-reset` (Vault ships no Messenger handlers; a host
  handler that calls the vault would be affected). There, a team or scope membership revoked later kept granting the
  member's previous standing until the process restarted (scope pages, catalogue, health report, export and item
  checks). The new `EventListener\VaultRequestBoundaryListener` (registered by the bundle) clears the memo on the main
  `kernel.request` (before the firewall), `kernel.terminate`, `console.terminate` and Messenger
  `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent` (REQ-RUNTIME-002 rule 1); `kernel.reset` still clears it
  too. Sub-requests keep their main request's memo. The listener only clears a memo that was already built (it never
  instantiates the memo or the host resolver). Tests: `VaultScopeWorkerRevocationTest` (one kernel, services resetter
  disabled: a membership deleted with SQL is refused on the next request; two users alternating for 100 rounds with
  the second one's membership toggled every round, memory margin 4 MiB) and `VaultRequestBoundaryListenerTest`.
  No configuration change.

[1.17.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.17.1

## [1.17.0] - 2026-11-11

DDD host path: user ids instead of entity relations and accepted user classes; owner and grantee ids compared exactly (binary collation); fixes cross-class owner confusion (security). See [UPGRADING](https://github.com/nowo-tech/VaultBundle/blob/v1.17.0/docs/UPGRADING.md#to-1170).

### Added

- **`user_mapping: relation|id`** (default `relation`). With `id`, the vault rows store the host user id in a string
  column (`creator_id`, `created_by_id`, `user_id`, length 128): no relation and no foreign key to the host users
  table, `user_class` need not be a Doctrine entity (plain PHP security users, XML-mapped users in another entity
  manager, UUID / ULID / int ids). The entities then return a `VaultUserId` value object (`getId()`) for the creator,
  the audit creator and the token user, so ownership checks, owner keys and events work the same in both mappings.
- **`accepted_user_classes`** (default `[]`): security-user classes other than `user_class` that map to a vault user by
  `getId()` (a security user that is no Doctrine entity, a wrapper, a read model). With the relation mapping they are
  stored as `getReference(user_class, id)`; previously such a user could not create anything (Doctrine refused the
  object). A user id given as a string to an entity constructor also becomes that reference.
- Ports `VaultUserReferenceResolverInterface` (default `DoctrineVaultUserReferenceResolver`) and
  `VaultUserLocatorInterface` (default `VaultUserLocator`, now reading through the entity manager that maps
  `user_class`). With the id mapping, browser extension tokens resolve their user through the locator: alias it when
  your users are no Doctrine entities.
- Id accessors next to the user accessors (rule 1): `VaultItem::getCreatorId()` / `getCreatedById()`,
  `VaultFolder::getCreatorId()` / `getCreatedById()`, `VaultTag::getCreatorId()`, `VaultGrant::getCreatedById()`,
  `VaultExtensionToken::getUserId()`.
- Tests on both host kinds: the standard attribute host (relation), a relation host with a non-entity security user
  (`accepted_user_classes`) and a strict DDD host (id mapping, plain-PHP users with UUID ids, no host entity mapped,
  locator aliased by the host): pages, folders, tags, grants, export, erasure and extension tokens.

### Security

- **Cross-class owner confusion (pre-existing, affects 1.0.0 to 1.16.x; a security advisory follows this release).**
  Ownership was compared by the string form of `getId()` only, ignoring the user's class. So before 1.17.0 a signed-in
  user of another class with a colliding id (an `Admin#5` next to a `Customer#5`, typically in the same entity manager,
  which is what lets the lists enumerate the other user's items; the per-item checks matched any user object with that
  `getId()` on the vault firewall) was treated as the owner of the other user's personal vault: list, open, reveal,
  edit, delete, share and, since 1.16.0, export. Now a signed-in user that is neither a `user_class` instance nor
  listed in `accepted_user_classes` (with a usable `getId()`) fails closed: refused on the vault pages (403), by the
  repositories, the access guard (`VaultAccessGuard`: no ownership, grant or scope membership), the field revealer
  (`VaultAccessDeniedException`), grants (`grantAs()`), the personal export and the browser extension login, also when
  host code calls those services directly. Standard hosts whose only security user is the `user_class` entity are not
  affected.

- **Id mapping compares ids byte for byte (LQ-V-M1, LQ-V-P2-M1).** The user id columns and the grant grantee id
  (users and teams) get a binary collation where the platform defaults to a case- or accent-insensitive one
  (`utf8mb4_bin` on MySQL / MariaDB, `Latin1_General_100_BIN2` on SQL Server; PostgreSQL, SQLite and Oracle already
  compare byte-exact), so `usera` never matches `UserA`, neither as an owner nor as a grantee. Whatever the column
  collation, the grant reads behind access decisions (`findActiveForGrantees()`, `findByGrantee()`, `findOne()`,
  "shared with me"), the decrypted personal export (per item), the GDPR export and erasure (grants received
  included) and the token revocation keep only the rows whose stored id is identical (`===`). In id mapping, ids
  longer than 128 bytes, with leading / trailing whitespace, or with control, format (zero-width, bidi), separator or
  other default-ignorable characters, and invalid UTF-8 are refused (never trimmed, normalised or truncated); the
  default relation mapping keeps the 1.16 id rules. On a schema whose `grantee_id` still folds case, a grant upsert
  that hits another grantee's unique key is refused (`VaultGrantRefusedException`, `grantee_not_allowed`) instead of
  a 500. The id columns
  are indexed (`<table>_<column>_idx`). In id mapping the bundle needs the database platform when it builds its
  metadata: set `doctrine.dbal.server_version` if the database is not reachable at `cache:warmup` (it now fails loudly
  instead of caching metadata without the collation). CI runs these checks on MySQL 8.0, MariaDB 11.4 and
  PostgreSQL 17.
- In id mapping, a user returned by the `VaultUserLocatorInterface` for an extension token must be a vault user too.
- `VaultFieldRevealer` refuses non-vault users but does not check ownership or grants: callers check
  `VaultAccessGuard::canAccessItem(…, View)` first, as the bundle's routes do (documented).

### Changed

- New vault rows normalise their user columns at `prePersist` (`VaultUserColumnsListener`): a `user_class` instance
  is left as is; an accepted user becomes a reference (relation) or its id (id mapping); any other user is refused.
- `DoctrineOrmVaultExtensionTokenRepository::findByUser()` compares the token's user column directly (no join to the
  users table).

[1.17.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.17.0

## [1.16.0] - 2026-11-05

Scope-owned vaults, temporary grants, metadata catalogue, reveal / copy / attachment download, password health and
policies, personal-data exporter / eraser and the decrypted personal export (1.16.0 contract, gaps 1 to 7). Requires a schema migration, see [UPGRADING](UPGRADING.md#unreleased).

### Added

- **Scope-owned vaults (gap 1):** items, folders and tags can be owned by a host scope (`owner_scope`, e.g.
  `project-<uuid>`) instead of a user. New `VaultOwner` value object (`user()` / `scope()`, `key()`, `equals()`),
  `VaultItem::forScope()`, `VaultFolder::forScope()`, `VaultTag::forScope()`, `getOwner()`, `getOwnerScope()`,
  `getCreatedBy()` (audit only, `ON DELETE SET NULL`). The host decides membership through
  `VaultScopeAccessResolverInterface::resolve($user, $scope)` → `VaultScopeAccess` (baseline permission, `catalogue`,
  `health`, `create`) or `null` for a non-member; the answer is memoized per request only
  (`RequestScopedScopeAccessCache`, `kernel.reset`). Config `scopes.enabled` / `scopes.access_resolver` (compile error
  when enabled without a resolver). Effective permission = owner (personal) or the scope baseline, plus active grants on
  the item and on its folder when the folder has the same owner; a non-member is denied everything, grants included.
- **Scope pages** (registered only with `scopes.enabled`): `scope_items` (`GET /tools/vault/scopes/{scope}`),
  `scope_item_new` (`/tools/vault/scopes/{scope}/items/new/{type}`), `scope_folder_create` (`POST …/folders`). The scope
  key comes from the route (`[a-z0-9][a-z0-9_-]{0,127}`), is re-validated on every request and answers the deny status
  for a non-member. Services for hosts that render their own pages: `VaultScopeItemLister`,
  `VaultItemCreator::createInScope()`, `VaultFolderService::createInScope()`, scope tags in `VaultTagService`. New
  template `vault/scope_items.html.twig`; the item form shows a catalogue warning on the title of scope items and a
  *Hide from the catalogue* choice for scope admins.
- **Temporary grants (gap 2):** `vault_grants.expires_at`; a grant is active while `now < expiresAt`, checked on every
  read path (guard, repository queries, *Shared with me*, extension `/logins`, field reveal) against the injected clock,
  with no purge lag. `VaultGrantService::grantAs($actor, …, ?$expiresAt)` re-checks Share at the call, refuses self
  grants, unlisted grantees (fail closed), non-member user grantees of scope resources, expiries outside
  `grants.temporary.min_ttl` / `max_ttl` and permissions above `grants.temporary.max_permission` (`read` by default,
  `admin` refused by the config tree), then dispatches the vetoable `GRANT_POLICY_CHECK`; a temporary grant never
  replaces or upgrades a permanent one (`unchanged` / `would_replace_permanent`). Race-safe writes (unique-violation
  retry, conditional `UPDATE` / `DELETE` with affected-row checks). `revokeAs($actor, $grant)`. Optional expiry choice in
  the share form (`grants.temporary.ui`), expiry and *Expired* badge on the share page.
- **`nowo:vault:grants:purge-expired`** (`--batch-size`, `--limit`, `--dry-run`; prints `{"expired":n,"dry_run":b}`):
  deletes expired grants with a conditional delete and emits `GRANT_EXPIRED` once per row (concurrent purgers and
  extensions are safe). `VaultGrantExpiryService`.
- **`nowo:vault:schema:check-downgrade`:** read-only counts of the rows that block a rollback to 1.15.x.
- **Events (ids only, after the flush):** `GRANT_POLICY_CHECK` (`VaultGrantPolicyCheckEvent`, vetoable with a code),
  `GRANT_CREATED`, `GRANT_UPDATED` (previous permission / expiry), `GRANT_REVOKED` (reason `manual`, `resource_purged`),
  `GRANT_EXPIRED` (`VaultGrantChangeEvent`), `ITEM_CHANGED` (`VaultItemChangeEvent`: created, updated, trashed, restored,
  purged, moved; `secretChanged`).
- **`vault_items.secret_changed_at`:** set on create and when a secret field (or the attachment) changes; title, tag,
  folder and rotation changes leave it alone.
- **Metadata-only catalogue (gap 3):** `VaultCatalogue::page($viewer, $scope, VaultCatalogueQuery)` →
  `VaultCataloguePage` of `VaultCatalogueEntry` (id, title, type, scope tag names, owner scope, `updatedOn` date only
  at 00:00 UTC, `viewerHasAccess`). Scalar DQL only: no `VaultItem` (and no ciphertext) is hydrated; constant number of
  queries per page. Members need `VaultScopeAccess::$catalogue`; `CATALOGUE_ACCESS_CHECK`
  (`VaultCatalogueAccessCheckEvent`) can grant or deny. Hidden (`catalogue_hidden`) and trashed items are left out.
  Search (2 to 100 characters, wildcards literal), type and tag filters. Route `catalogue`
  (`/tools/vault/scopes/{scope}/catalogue`, with `scopes.enabled` and `catalogue.enabled`), template
  `vault/catalogue.html.twig` with the host block `vault_catalogue_row_actions` (receives `entry` only) for *Request
  access*.
- **Reveal additions (gap 4, on top of the 1.15.2 `item_reveal` route):** `purpose=copy` (audited as `ITEM_COPIED`);
  the JSON is the ZK-ready envelope `{"item","field","purpose","encoding":"plain","value"}`; `ITEM_FIELD_REVEAL_CHECK`
  (`VaultFieldRevealCheckEvent`) vetoes a field (answered 404); a throwing audit listener refuses the reveal with 503
  (no audit, no reveal); `reveal.revealable_fields` (per type; default the secret fields); `reveal.rate_limit` (30 per
  user per minute, 300 per hour, 10 per user, item and field per minute; 429 + `Retry-After` + `REVEAL_THROTTLED`);
  `reveal.auto_hide_seconds` (30). The reveal, copy and attachment responses carry `Referrer-Policy: no-referrer`,
  `X-Robots-Tag: noindex, nofollow` and `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox`,
  and disable the profiler. `VaultFieldRevealer` service; `VaultRevealedValue` (dumps `***`, refuses serialization);
  `VaultDecryptionFailedException` (generic message, no previous exception; 503).
- **Attachment download:** `item_attachment` (`POST /tools/vault/items/{id}/attachment`, CSRF `vault_reveal_<id>`,
  View, field veto `attachment`, rate limited, `ITEM_ATTACHMENT_DOWNLOADED`), always `application/octet-stream` with a
  sanitised `Content-Disposition` file name (basename, no control characters or `"\/`, 100 characters,
  `attachment.bin` fallback, RFC 5987 `filename*`). Before 1.16.0 an attachment could be uploaded but never retrieved.
- **`vault.js`:** Copy button (clipboard, the value never enters the page), auto-hide of a revealed value, wipe when
  the tab is hidden or a dialog closes, attachment download, refuses an `encoding` other than `plain`.
- **Password health (gap 5):** `VaultHealthReporterInterface` (`forScope($viewer, $scope, ?$policy)`,
  `forPersonalVault($owner, ?$policy)`; server strategy `VaultHealthReporter`) → `VaultHealthReport` of
  `VaultHealthItemResult` (item id, title, `weak` + `weakReasons` codes, `reuseGroup` local to the report, `old` +
  `ageDays`, `breached`). Computed on demand in the request's process, over the owner's active login items the viewer
  may View (the others are counted in `skipped` and never compared); reuse uses a per-run random HMAC key that is wiped
  and never leaves the method; nothing is persisted. Weak uses `nowo-tech/password-strength-bundle`'s evaluator when
  installed (plus the class count), else a built-in length / character-class check; old uses `secret_changed_at`
  (falling back to `created_at`). Optional host `VaultBreachCheckerInterface` (`health.breach_checker`, null on failure).
  `health.max_items` (2 000; `VaultHealthTooLargeException`, 413), optional per-viewer cache of the flags only
  (`health.cache_ttl`, off). Scope access needs `VaultScopeAccess::$health` and the vetoable `HEALTH_ACCESS_CHECK`
  (`VaultHealthAccessCheckEvent`); `HEALTH_REPORT_GENERATED` (`VaultHealthReportGeneratedEvent`, counts only). Route
  `health` (`GET /tools/vault/scopes/{scope}/health`, with `scopes.enabled` and `health.enabled`), template
  `vault/health.html.twig`.
- **Password policies:** `VaultPasswordPolicy` (`minLength`, `minClasses`, `maxAgeDays`, `enforceOnSave`),
  `VaultPasswordPolicyResolverInterface::forOwner(VaultOwner)` (default `ConfigVaultPasswordPolicyResolver` reads
  `health.policy`; `health.policy_resolver` for a per-owner host resolver). With `enforceOnSave` the item form validates
  a typed login password (`VaultPasswordPolicyConstraint`; an empty value keeps the stored one and is not re-validated;
  the message names the missing rules, never the value).
- **Personal data (gap 6):** `VaultPersonalDataExporter::export(string $userId)` (metadata only: personal items with
  folder and tag names and timestamps, folders, tags, grants received (resource title only when the user can View it
  now), grants given, scope items created (id, scope, date), extension token dates; never a value, a ciphertext or a
  hash) and `VaultPersonalDataEraser::erase(string $userId, int $batchSize = 500)` → `VaultErasureResult`: in order,
  grants to the user and grants on the user's personal items and folders are deleted (`GRANT_REVOKED`, reason
  `erasure`), the remaining grants the user created are kept with `created_by_id = NULL`, then tag links, personal items
  (trash included), personal folders (children first) and tags are deleted, scope rows the user created get
  `created_by_id = NULL`, and extension tokens are deleted; one transaction per batch, no reliance on `ON DELETE
  CASCADE`, idempotent. `PERSONAL_DATA_ERASED` (`VaultPersonalDataErasedEvent`: user id, counts).
- **Decrypted personal export (gap 7):** `personal_export` (`GET /tools/vault/export`, warning page) and
  `personal_export_download` (`POST`, CSRF `vault_personal_export`), registered with `export.enabled`. The host
  implements `VaultReauthenticationCheckerInterface` (`getProof()`, `consume()`, `getReauthenticationUrl()`; required,
  compile error otherwise); `VaultReauthProofValidator` checks the `VaultReauthProof` against the bundle clock (user,
  purpose, `export.reauth_max_age` ≤ 900 s, 30 s skew, `export.accepted_primary_factors`, an
  `export.accepted_mfa_factors` factor when MFA is enrolled, the session binding) and keeps its own list of used proof
  ids (single use even with a buggy host). Then `export.max_items` / `export.max_bytes` (413), `export.cooldown_seconds`
  (429 + `Retry-After`), a decrypt pre-flight up to 500 items (503), the proof consumed, `ITEMS_EXPORTED`
  (`VaultItemsExportedEvent`; a throwing listener refuses with 503) and a `StreamedResponse` written in batches of 50
  with no temporary file: JSON (`nowo-vault-export` v1, attachments with `export.include_attachments`) or CSV (fixed
  header, every field quoted, cells starting with `= + - @`, tab or CR prefixed with `'` unless
  `export.csv_raw_values`). Personal items only (never shared-with-me or scope items). Headers:
  `Cache-Control: max-age=0, no-store, private`, `nosniff`, `Referrer-Policy: no-referrer`, the sandbox CSP,
  `X-Accel-Buffering: no`, a fixed `attachment; filename="vault-export-<date>.<format>"`; the profiler is disabled.
  Template `vault/export.html.twig`, form `VaultPersonalExportType`.
- `VaultItemRevealedEvent` gains `getPurpose()` (`reveal`, `copy`, `autofill`, `attachment`), `getOwnerKey()` and
  `getOccurredAt()`; the extension `/logins` events use purpose `autofill`.
- `VaultAccessGuard::resolvePermissionMap($user, $items)` (constant number of queries per list) and
  `resolveScopeAccess()`; `VaultGrantExpiryRepositoryInterface` (implemented by the Doctrine grant repository).

### Changed

- The guard loads the user's and teams' active grants on an item and its folder in **one** query (the redundant third
  lookup is gone with the Doctrine repository); folder grants apply when the folder has the item's owner (SEC-004 M1,
  generalised to scopes).
- Purging an item or folder deletes its grants in the same transaction (`GRANT_REVOKED`, reason `resource_purged`);
  1.15 left orphan grants.
- The share and revoke pages use `grantAs()` / `revokeAs()`; a refused grant shows a flash instead of saving.
- Grant log entries also carry `expires_at` and `actor_id` when set; refusals are logged at `notice` with the code.
- Every bundle response also gets `Expires: 0`.

### Deprecated

- `VaultItem::getCreator()`, `VaultFolder::getCreator()`, `VaultTag::getCreator()` (use `getOwner()`; they throw
  `VaultOwnerException` for scope rows).
- `VaultGrantService::grant()` and `revoke()` (use `grantAs()` / `revokeAs()`).

### Fixed

- **SEC-004 FQ-L3 (CSV formula injection):** the CSV export kept values exact on the premise that only the owner's data
  is in it, but a Write grantee can edit the owner's items (title, username, note, websites, …). Cells starting with
  `=`, `+`, `-`, `@`, tab or CR now get a leading `'` (OWASP); `export.csv_raw_values: true` keeps exact values. JSON is
  unchanged (exact).
- **SEC-004 FQ-I1:** the proof check, `consume()`, the bundle's used-proof list and the cooldown are one critical section
  per user when a Symfony Lock factory exists (`export.lock_factory`, default `lock.factory`; a busy lock answers 429
  `Retry-After: 1`). `symfony/lock` is suggested (and a dev dependency for the tests).
- **SEC-004 FQ-I13:** an explicit `export.lock_factory` that names no service now fails the container compile
  (`ExportLockFactoryPass`); only the default `lock.factory` may be absent (then the export runs without the lock).
- **SEC-004 FQ-I6:** `export.max_bytes` is checked against `SUM(LENGTH(ciphertext))` plus 512 bytes per item (the JSON
  keeps attachments as base64); it was `× 0.75`, which under-counted.
- **SEC-004 FQ-I2:** the health route had no throttle and every load decrypted every examined password and called the
  breach checker once per password. New `health.min_interval_seconds` (10: one computed report per viewer and owner per
  window, 429 + `Retry-After`, `VaultHealthThrottledException`) and `health.breach_cache_ttl` (86 400: breach answers
  cached per item id and secret change, never keyed by the value).
- **SEC-004 FQ-L2:** the browser extension `/logins` lookup returned the password without dispatching
  `ITEM_FIELD_REVEAL_CHECK`, so a host veto enforced on the web reveal was bypassed. It now dispatches the check for
  `password` (channel `extension`, purpose `autofill`); a vetoed password is sent as an empty string, flagged
  `VaultBrowserExtensionLoginMatch::$passwordWithheld` (and `"passwordWithheld": true` in the `/logins` JSON, FQ-I14)
  and left out of the `ITEM_REVEALED` field list. See [BROWSER-EXTENSION](BROWSER-EXTENSION.md#logins-response).
- **SEC-004 FQ-I5:** the `/logins` audit events (`ITEM_REVEALED`, purpose `autofill`) now carry the owner key.
- **SEC-004 FQ-I7:** the catalogue date is computed in UTC (it could be one day off on hosts whose PHP timezone is not
  UTC).
- **SEC-004 FQ-L1:** on the scope items page, a member without a baseline (explicit grants only) saw the names of every
  scope folder and tag. The page now lists only the folders (with their ancestors) and tags of the items the member may
  View, plus the folders they may Share. `VaultScopeItemLister::list()` also returns `visible` (null with a baseline).
- **SEC-004 FQ-L4 / FQ-I12:** the item page's folder select listed every scope folder, in view mode too. A member who
  cannot organise the item now gets only its current folder; one who can (Admin on the item) gets the folders they may
  use (all with a baseline, else those of their visible items with ancestors and those they may Share), plus the
  current one. New `VaultScopeItemLister::visibleFolders()`.

- Key rotation (`nowo:vault:reencrypt`) touched `updated_at` of every item, which reordered every list; it now uses
  `VaultItem::replaceCiphertextForRotation()`.

### Accepted deviations from contract vault-next v1.0

Accepted by the owner on 2026-11-05. The contract is the 1.16.0 design for symfony-beacon; where the code differs:

- **Reveal (gap 4):** the 1.15.2 route `/tools/vault/items/{id}/reveal/{field}` is kept, and `VaultItemRevealedEvent`
  is extended (`purpose`, `ownerKey`, `occurredAt`) instead of a new `VaultItemRevealEvent` class.
  `reveal.secret_fields` is not configurable (it would reopen the 1.15.2 HTML leak); `reveal.revealable_fields` defaults
  to the secret fields. There is no `browser_extension.logins_rate_limit` (the 1.15.2 shared secret-access budget covers
  `/logins`) and no `grants.require_grantee_list` (1.15.2 already fails closed).
- **Routes:** the new routes (scope pages, catalogue, health, attachment, export) are optional route keys enabled by
  the extension, so a loader built without the list keeps the 1.15 route set. The attachment download lives in
  `VaultRevealController`.
- **Tests:** two 1.15.2 assertions changed on purpose (the exact reveal JSON, now the envelope, and the
  `VaultItemRevealedEvent` property list).
- **Health (gap 5):** the scope page has no link to the health report (hosts link to the `health` route, as for the
  catalogue); unknown weak-reason codes are shown as is.
- **Personal data (gap 6):** to include a received grant's title only when the user can View the resource now, the
  exporter loads those resources and asks the access guard (it outputs the title only; every other section uses scalar
  queries). The eraser emits `GRANT_REVOKED` (reason `erasure`) through `VaultGrantService::dispatchChange()` after a
  conditional delete per row (no `revokeForSystem()` method) and writes with DQL / DBAL only (it never flushes the
  host's unit of work). The exporter and eraser services are private (inject them).
- **Decrypted export (gap 7):**
  - besides the host's `consume()`, the bundle keeps its own list of used proof ids in `export.cache_pool`, so a proof
    is single use even with a host that ignores `consume()`;
  - extra refusal reason codes: `primary_factor_missing`, `reauth_replayed`, `invalid_request`, `decrypt_failed`,
    `audit_failed`, `busy` (another export of the same user holds the lock, 429);
  - the GET page also redirects to the re-authentication when any proof check fails, and showing it does not consume
    the proof;
  - the stream detaches the entities of each batch instead of calling `EntityManager::clear()` (the host's user and
    pending entities stay managed);
  - the CSP is the shared sensitive set `default-src 'none'; frame-ancestors 'none'; sandbox` (stricter than the
    contract's); `Cache-Control: max-age=0, no-store, private` comes from the bundle response listener;
  - refusals answer an empty body with the status code (403, 413, 429, 503);
  - CSV joins `websites` with newlines and tags with `, `; `export.cooldown_seconds: 0` disables the cooldown;
  - Q-O7 (exact CSV values) was reversed after the SEC-004 audit (FQ-L3): CSV cells are neutralised by default, exact
    values are an opt-in (`export.csv_raw_values`).

[1.16.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.16.0

## [1.15.2] - 2026-11-05

Security hardening: no decrypted secret in the item HTML, `no-store` on every bundle response, fail-closed sharing without a grantee listener, `security.deny_status`, audited and rate-limited secret access. See [UPGRADING](UPGRADING.md#to-1152).

### Security

- **Decrypted secrets were rendered into the view and edit pages:** the item page decrypted the whole payload and filled every field, including passwords (`always_empty: false`), CVV, card PIN, card number, document number, secure note content and notes, so the values sat in the HTML source, the browser cache and any page capture. Secret fields now always render empty (`always_empty: true`, and the form data is cleared before rendering), with a "stored value hidden" placeholder; an empty submit keeps the stored value, and a **Clear stored values** choice empties it explicitly. Each value is fetched on demand by a new `POST /tools/vault/items/{id}/reveal/{field}` route (route key `item_reveal`; CSRF token `vault_reveal_<id>` in `X-CSRF-Token`; View access; secret fields of the item type only, anything else 404) through a Show / Hide button (`vault.js`), and wiped on `pagehide`.
- **No cache directives on vault responses:** every response of a bundle controller (manage pages, reveal JSON, runtime configuration, browser extension API) now carries `Cache-Control: no-store, private`, `Pragma: no-cache` and `X-Content-Type-Options: nosniff` (`VaultNoStoreResponseListener`, after the session listener).
- **Sharing failed open without a grantee listener:** `VaultGrantListQueryEvent::isGranteeAllowed()` accepted **any** user or team id typed in the share form when no `GRANT_LIST_QUERY` listener listed grantees, which allowed sharing with users of other tenants. It now fails closed (nobody can be granted) and the share page says sharing is not configured. `security.allow_unlisted_grantees: true` restores the old behaviour and is documented as unsafe.
- **Item existence leaked through 403:** new `security.deny_status` (`403` default, or `404`) applies to every permission denial on an item or folder, its grants and its field reveal, so an id never confirms that a resource exists.
- **Secret access was neither audited nor throttled:** new `VaultEvents::ITEM_REVEALED` (`VaultItemRevealedEvent`: user id, item id, item type, field names, channel `web` / `extension`; never a value), dispatched for each revealed field and for each credential returned by the browser extension `/logins` lookup. Both share **one** per-user budget, `security.secret_access_rate_limit` (default 60 requests per 60 s, cache-backed; 429 with `Retry-After`): a reveal and a `/logins` call each cost one unit, whatever the number of credentials `/logins` returns. The bucket is keyed by the user id, or by the user identifier for user objects without an id. Use a shared, persistent cache pool; the limit is best effort under concurrent requests.

### Changed

- **`vault_grants.created_by_id`** is `ON DELETE SET NULL` (was `CASCADE`): deleting the user who granted access no longer deletes the grants they made. `VaultGrant::getCreatedBy()` returns `?object`. Needs a schema migration (UPGRADING).

[1.15.2]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.15.2

## [1.15.1] - 2026-10-30

Security: Bundle routes are opt-in again: controllers are no longer autoconfigured, so a host's routing.controllers import does not expose them (REQ-SF-004 rule 7). See [UPGRADING](UPGRADING.md#to-1151).

### Security

- **Vault routes registered without the route loader (REQ-SF-004 rule 7):** on Symfony >= 7.3 `#[AsController]` and the `#[Route]` attributes autoconfigured the vault controllers with the `routing.controller` tag, so a host whose `config/routes.yaml` has the default `controllers: { resource: routing.controllers }` got the default `/tools/vault/...` pages and the browser extension API (`/api/vault/extension/login`, unauthenticated by design) even without importing the `nowo_vault` loader, bypassing the configured routes, `web_ui.enabled` and `browser_extension.enabled: false` (the default). The controllers are registered explicitly (`autoconfigure: false`, `controller.service_arguments`, plus `container.service_subscriber` for the `AbstractController` ones; no `#[AsController]`); the routes exist only where the host imports `type: nowo_vault`. Regression test with a kernel that only loads `routing.controllers`.

[1.15.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.15.1

## [1.15.0] - 2026-10-30

Vault: UiKit page contract for every page (scaffolds, confirm dialogs, no inline JS/CDN), fail-closed CSRF and role checks, item form 422 instead of 500 See [UPGRADING](UPGRADING.md#to-1150).

### Added

- **UiKit page contract (REQ-UI-003)** — every manage page extends a UiKit scaffold and gets its view model from the
  new `Nowo\VaultBundle\Ui\VaultPageFactory` (`VaultPages` resolves the layout): home → `page/dashboard`, items /
  shared / trash → `page/list`, item create / edit / view and share → `page/form`, runtime configuration →
  `page/settings`. Chrome (page header, flashes, filters frame, table, row actions, confirm dialogs, pagination, empty
  states) comes from UiKit and follows `nowo_ui_kit` (layouts, `css_framework`, `icon_set`, `row_actions_display`,
  `theme`, per-bundle exceptions `theme.bundles.NowoVaultBundle`). `docs/TEMPLATES.md` documents pages, data blocks and
  view models.
- **Canonical `web_ui` keys:** `web_ui.enabled` (false keeps only the browser-extension API), `web_ui.path_prefix`,
  `web_ui.layout_template` (default `null` = `nowo_ui_kit.layouts.admin`), `web_ui.templates.<page>` (unknown page ids
  rejected).
- **CSRF fail-closed (cross-bundle pattern P2):** `CsrfProtectionPass` refuses to compile the container when the manage
  UI is enabled without `security.csrf.token_manager` / the form CSRF extension, or with
  `framework.form.csrf_protection: false`. `symfony/security-csrf` is now a hard dependency.
- **Empty role lists (cross-bundle pattern P1):** the container refuses to compile when every role list is empty,
  `allow_unauthenticated` is false and no `access_checker` is set (an empty list already denied; this turns a silent
  lock-out into an error).
- `PageContractTest` (UiKit `PageContractTestCase`, strict missing-translation rule) renders every page in 21 states;
  `LegacyLayoutBridgeTest` locks the 1.x layout bridge; new translation keys in the 7 locales (`vault.action.open`,
  `vault.search.clear`, `vault.list.title`, `vault.confirm.trash_title`, `vault.confirm.trash_folder_title`, `vault.confirm.purge_title`,
  `vault.form.website_placeholder`).

### Changed

- **Destructive actions use the UiKit confirm `<dialog>`** (move an item / folder to the trash, delete a tag, purge,
  remove access): POST + the same CSRF token ids, no inline `confirm()` / `onclick` / `onsubmit` any more.
- **Password generator** is the UiKit `dialog` partial (`<dialog id="vault-password-generator">`); its endpoint and CSRF
  token are data attributes of the dialog instead of inline `<script>` globals (`window.VAULT_PASSWORD_URL` /
  `VAULT_PASSWORD_CSRF_TOKEN` removed). `vault.js` opens it when the host layout does not load the UiKit scripts.
- Pagination uses the UiKit `Pagination` view model (info line "Showing x–y of n", numbered pages); `?page=N` is
  unchanged.
- Share form: grantee type and permission choices are translated (`vault.grantee_type.*`, `vault.permission.*`) instead
  of the enum case names; grantee picker labels are printed as given.
- FormKit profile `vault` and the form types carry no framework classes (`nowo-ui-input` only); the host form theme
  styles the fields. The item form no longer forces `bootstrap_5_layout.html.twig`.
- Requires `nowo-tech/ui-kit-bundle` `^2.17.3` and `nowo-tech/form-kit-bundle` `^2.16`.

### Deprecated

- `route_prefix` → `web_ui.path_prefix`; `templates.layout` → `web_ui.layout_template`; `templates.<page>` →
  `web_ui.templates.<page>` (`templates.index` → `home`); `css_framework` → `nowo_ui_kit.css_framework` (copied there
  when set); Twig global `nowo_vault_css_framework`. A layout without the UiKit canonical blocks is wrapped in the
  deprecated bridge `vault/_legacy_layout.html.twig`. All removed in 2.0.

### Removed

- Template contract: `layout.html.twig` (Tabler CDN demo layout), `vault/base.html.twig`, `vault/_flashes.html.twig`,
  `vault/_page_header.html.twig`, `vault/_pagination.html.twig`, `vault/_item_row_actions.html.twig`,
  `vault/_grants_table.html.twig`, `vault/_share_form_fields.html.twig` (replaced by UiKit scaffolds / partials) and the
  `vault.pagination.*` translation keys. See UPGRADING.

### Fixed

- Submitting the item form with an empty title answered 500 (null on the string title); it now shows the NotBlank
  error with 422.

[1.15.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.15.0

## [1.14.0] - 2026-10-29

Vault: paginated lists, PSR-3 logging of sensitive operations, attribute routes, 100% coverage gates See [UPGRADING](UPGRADING.md#to-1140).

Paginated manage lists, logging of sensitive operations, injectable clock, attribute-declared routes and full
coverage of `src/`. See [UPGRADING](UPGRADING.md#unreleased).

### Added

- **Pagination (REQ-PERF-001).** The items, shared and trash pages show `nowo_vault.pagination.per_page` items
  (default **50**) with a `?page=N` pager (`vault/_pagination.html.twig`, translated in the 7 locales). Own / folder /
  tag / trash lists page in the database through the new optional `VaultItemPaginatorInterface` (implemented by the
  Doctrine repository with Doctrine's `Paginator`, tags fetch-joined); custom repositories without it are sliced in
  PHP. `VaultItemLister::list()` gains optional `page` / `perPage` arguments (null = full list, as before).
- **`browser_extension.max_login_items`** (default 1000): upper bound of login items decrypted per `/logins`
  lookup; a warning is logged when it truncates the scan.
- **Logging (REQ-OBS-001).** Optional `Psr\Log\LoggerInterface` in the extension auth service, grant service, trash
  service, runtime config writer, login resolver and both commands: rejected / successful extension logins, token
  revocation, grant changes, purges, runtime config changes (keys only), re-encryption runs. No credentials, keys,
  payloads or titles are logged; policy in `docs/SECURITY.md#logging`.
- **Clock (REQ-DI-001).** Extension token expiry and last-use touch read an injected `Psr\Clock\ClockInterface`
  (system clock fallback); `VaultExtensionToken::isExpired()` / `touch()` accept an optional `$now`.
- Demo Makefile: `restart`, `setup`, `test-coverage`, `verify` and a standalone `update-deps`; root `update-deps`
  fallback for standalone checkouts (REQ-MAKE-003 / REQ-MAKE-008).

### Changed

- **Routes are declared with `#[Route]` attributes on the controllers (REQ-SF-004)** (`#[AsController]` too). The
  `nowo_vault` loader now reads those attributes and still applies `routes.*` / `browser_extension.routes.*` paths,
  names and `route_prefix`; the generated collection (names, paths, methods, requirements, controllers) is unchanged
  (locked by `VaultRouteLoaderAttributesTest`). Routes are added in controller declaration order.
- New runtime requirements: `psr/clock`, `psr/log`, `symfony/clock` (already installed transitively by Symfony).
- PHP coverage gate measures **all of `src/`** (only `src/Resources` excluded): the controller, repository, form,
  Doctrine, routing, command and DI exclusions were removed and the missing tests added; CI now fails below 100%
  (`scripts/check-coverage.php`). Vitest measures every TypeScript source (99.69% lines) with thresholds in
  `vitest.config.ts`, run by a new CI job (REQ-TEST-003).
- `make help` lists targets in the canonical block order (REQ-MAKE-001); every public class and method in `src/`
  has a PHPDoc description (REQ-CS-001).

### Documentation

- USAGE: lists and pagination; Twig overrides with the freeze rule, upgrade-safe depths, procedure, recovery and the
  table of every overridable `<subpath>` (REQ-TWIG-001). CONFIGURATION: routes, pagination, clock and logger.
  README: numeric PHP / TS coverage (REQ-TEST-007).

[1.14.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.14.0

## [1.13.0] - 2026-10-28

Vault: no raw translation keys in item forms, password widget copy or generator labels. See [UPGRADING](UPGRADING.md#to-1130).

### Fixed

- **Raw translation keys in the item forms.** FormKit's convention keys (`vault_item_form.<field>.help` /
  `.placeholder`, `vault_share.grantee_id.placeholder`) were printed as is; the `vault` FormKit profile now sets
  `convention_requires_translation: true`, so only translated conventions are applied (requires FormKit ^2.13).
- **Password widget copy.** With PasswordStrengthBundle >= 2.8 the requirements list and generator button use the
  `NowoPasswordStrengthBundle` catalogue (`ui_translation_domain`) instead of showing `requirement.*` /
  `generator.button` keys; the strength constraint is built with named arguments there.
- **Password generator labels.** The modal forces `form_div_layout.html.twig` with `only`: a host Bootstrap form theme
  rendered the checkbox / radio labels empty.

### Changed

- `nowo-tech/form-kit-bundle` constraint raised to `^2.13`; `composer-runtime-api ^2.0` required (installed-version
  check). Demo: PasswordStrengthBundle `^2.10`.

[1.13.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.13.0

## [1.12.0] - 2026-10-28

Vault: the browser extension API applies the Vault role gate and re-validates tokens on every request. See [UPGRADING](UPGRADING.md#to-1120).

### Security

- **Browser extension API honours the Vault role gate.** The Bearer API never called `VaultAccessCheckerInterface`, so a
  user without `security.access_roles` still obtained a token and their login passwords. Login and every Bearer request
  now require `canAccess()` for the token's user; `ConfigurableVaultAccessChecker` evaluates an explicit user with
  `Security::isGrantedForUser()` (role hierarchy included) because extension requests have no security token.
- **Extension tokens are re-validated on every request.** The firewall user checker (disabled, locked, expired
  accounts) also runs when a token is used, not only at login. A user who fails it or lost the Vault roles gets 401 and
  all their tokens are revoked. New `VaultBrowserExtensionAuthService::revokeAllFor($user)` for hosts that want to
  revoke on password change.

[1.12.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.12.0

## [1.11.1] - 2026-10-28

Security: trashed items and folders answer 404 except for restore, purge and grant revocation. See [UPGRADING](UPGRADING.md#to-1111).

### Security

- **Trashed items and folders answer 404.** A trashed item or folder stayed viewable, editable and shareable by id
  (only the lists hid it). Only restore, purge and grant revocation act on trashed resources now.

[1.11.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.11.1

## [1.11.0] - 2026-10-28

Security: browser-extension autofill can no longer be triggered by the page; Write grantees cannot escalate through folders. See [UPGRADING](UPGRADING.md#to-1110).

### Security

- **Browser extension: the page could trigger the autofill and read the password (High).** The autofill panel was
  plain page DOM with a fixed id and its buttons did not check `event.isTrusted`, and the content script received
  every matching password before any click: page JavaScript (an XSS, a subdomain owner, or a network attacker serving
  the plain-HTTP twin of a stored https site) could `click()` the panel and read the filled field. Now:
  - the panel lives in a closed shadow root, clicks are honoured only when trusted, and the content script receives
    id / title / username only; the password is released by the background after the trusted click;
  - the background takes the page host and scheme from the sender tab (not from the message) and only answers its
    own extension;
  - on `http:` pages only logins whose website is stored explicitly as `http://…` are offered (new `scheme` query
    parameter of `/api/vault/extension/logins`; older extensions keep the previous behaviour);
  - DOM rescans are debounced; the options page requires an `https://` vault URL (http only for localhost).
  **Reinstall / update the extension** from `extension/chrome` or `extension/firefox`.
- **Write grantee could escalate to Admin (Medium).** The edit form saved the folder the editor chose from their own
  folders, and folder grants applied to every item in the folder: a grantee with Write could move the owner's item
  into a folder they own and share that folder as Admin (re-share, delete, purge). Folder grants now cover only items
  created by the folder's creator, and grantees can no longer change an item's folder or tags (which also stopped
  non-owner edits from moving the item to "no folder" and replacing the owner's tags). Sharing with yourself is
  refused.
- `security.allow_unauthenticated: true` refuses to compile in the `prod` environment.
- The extension API no longer sends `Access-Control-Allow-Credentials` (Bearer tokens, no cookies).

[1.11.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.11.0

## [1.10.0] - 2026-10-28

Performance: items page folder counts in one query and item tags fetch-joined. See [UPGRADING](UPGRADING.md#to-1100).

### Performance

- **Items page without per-folder and per-item queries.** The folder list ran one `COUNT` per folder and the item
  table loaded `item.tags` lazily per row. Folder counts now come from one `GROUP BY` (new optional
  `VaultItemFolderCounterInterface`, implemented by `DoctrineOrmVaultItemRepository`; custom item repositories without
  it keep the per-folder count), and `findByCreator()` / `findByCreatorAndItemType()` / `findByCreatorAndFolder()`
  fetch-join the tags.

[1.10.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.10.0

## [1.9.0] - 2026-10-26

Forms in the bundle views are Symfony Form Types rendered with form_start / child loop / form_end, no raw form controls (REQ-TWIG-005). See [UPGRADING](UPGRADING.md#to-190).

### Changed

- Manage views render every control through Symfony Form Types (REQ-TWIG-005): trash / restore / purge / revoke grant / trash folder / delete tag use `VaultActionType` (flat `_token`, same token ids, still validated by `VaultCsrfTrait` so header / JSON clients keep working), the item search uses `VaultItemSearchType` (GET, same query names), folder creation `VaultFolderCreateType`, the runtime configuration page `VaultRuntimeConfigType`, the password generator modal the browser-only `VaultPasswordGeneratorType`, and the identity-card attachment is an unmapped `attachment` child of `VaultItemFormType` (still posted as `attachment`; the item form is now multipart, so the upload reaches the controller). Template overrides must render the new form variables (see UPGRADING).

### Added

- `make check-no-raw-html-form` (REQ-TWIG-005) fails on raw `<form>` / `<input>` / `<textarea>` / `<select>` in bundle and demo Twig; it runs in `release-check`.

### Changed

- Developer tooling: `make release-check` runs the full REQ-MAKE-002 chain in order (`ensure-up` first, then `check-no-cursor-coauthor`, `check-open-prs`, `check-twig-extra`, `composer-sync`, `cs-fix`, `cs-check`, `rector-dry`, `phpstan`, `igor`, `validate-translations`, `coverage-check`, demo release-check, `test-ts`). `check-no-raw-html-form` (REQ-TWIG-005) is wired once the remaining raw form markup is migrated.
- Internal: applied the pending Rector suggestions (`VaultMetadataListener` private static helper made non-static, `readonly` on the final `VaultAccessGuard`, early return in `VaultTagService` name normalisation, redundant `@var` dropped in `VaultItemFormData`); no behaviour change. `make rector-dry` is clean again.

[1.9.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.9.0

## [1.8.2] - 2026-10-24

Bundle views render form bodies through the child loop (REQ-TWIG-003). See [UPGRADING](UPGRADING.md#to-182).

### Changed

- Dependencies refreshed (Composer and pnpm/npm lock files of the bundle and its demos, campaign 2026-10-19).
- `.php-cs-fixer.dist.php`: `new ParallelConfig(2)` (REQ-CS-001).
- Views: `vault/share.html.twig` / `_share_form_fields.html.twig` render the share form through the child loop
  (`{% for child in form %}` + `not child.rendered` + `form_row(child)`, grid column per child) and
  `vault/item_form.html.twig` keeps its per-item-type layout (rule 3) and ends with the same loop instead of a
  hand-placed `_token` widget, per REQ-TWIG-003. The item loop skips the type-specific fields that the current item
  type does not show, so the rendered fields are unchanged.

### Documentation

- Documentation: wave-1 REQ compliance — README Coverage badge, Symfony badge lists 8.1, stars badge uses the package name, documentation list order (extras under Additional documentation), canonical issue templates, CONTRIBUTING Code of Conduct link and Cursor Agent queue settings (REQ-IDE-006), SDD functional scope / non-goals and Engram relationship, demo `.env.test` / `.gitignore` cleanup, tables of contents on long docs, Spec Kit inventory refresh (123/123).

[1.8.2]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.8.2

## [1.8.1] - 2026-10-18

Allows nowo-tech/ui-kit-bundle 2.x (^1.4 || ^2.2) so hosts can move to UiKit 2.2. See [UPGRADING](UPGRADING.md#to-181).

### Changed

- Allows nowo-tech/ui-kit-bundle 2.x (`^1.4 || ^2.2`); the dev lock and the demo lock use 2.2.0. Templates are unchanged (compatibility release). With UiKit 2.x `nowo-ui.css` ships in `@layer nowo-ui`, so unlayered host/framework CSS wins equal-specificity conflicts with kit rules in the vault pages; to keep the 1.x cascade, override the `vault/base.html.twig` stylesheets block and link `css/nowo-ui.unlayered.css` (UiKit 2.x only).

[1.8.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.8.1

## [1.8.0] - 2026-10-13

### Security

- Browser-extension login now runs the **firewall** user checker by default, so disabled/locked users really are refused Bearer tokens (the 1.6.0 fix did not hold by default). The default used the global `UserCheckerInterface` alias, which is the no-op `security.user_checker` for entity users and is not registered at all once any firewall sets a custom `user_checker` (no checker ran). It now resolves `security.user_checker.<firewall>` (the firewall's checker or chain, incl. UserKit's account-status checker) in a compiler pass.
- New option `browser_extension.firewall` (default null = the firewall named `main`, else the first firewall with security enabled) selects whose user checker the extension login runs. `browser_extension.user_checker` still wins when set; an unknown firewall fails at compile time.

### Fixed

- `browser_extension.user_provider` / `browser_extension.user_checker` were silently ignored: the bundle's resource scan re-registered `DefaultVaultBrowserExtensionAuthenticator` (and `VaultBrowserExtensionResponseFactory`) as plain autowired services after the extension had configured them. Explicit definitions are now applied after the scan, so the configured services are used and the response factory receives `kernel.environment` (CORS wildcard `*` honoured in non-`prod` environments as documented, still rejected in `prod`).

[1.8.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.8.0

## [1.7.0] - 2026-10-13

### Security

- Browser extension login: new per-IP rate-limit bucket `browser_extension.login_rate_limit.max_attempts_per_ip` (default `20`, `0` disables) blocks credential stuffing across many usernames from one IP. The existing IP + username bucket (`max_attempts`) is unchanged; a successful login clears only that bucket.

### Fixed

- `nowo:vault:reencrypt` / `VaultPayloadReencryptionService` can be re-run after an interruption: items that already decrypt with the new key are skipped (reported as skipped, `VaultPayloadReencryptionResult::$skippedItems`) instead of aborting on the first migrated item. Batches with only skipped items are not saved.

### Changed

- Docs: `password_field.generator_mode` and `password_field.use_password_toggle` are documented in `docs/CONFIGURATION.md`.
- Development: `vitest` and `@vitest/coverage-v8` upgraded from `^3.0.0` to `^4.1.11` (test tooling only; shipped assets unchanged). The config needed no changes; vitest 4's AST-based V8 coverage reports slightly different percentages for the same files.

[1.7.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.7.0

## [1.6.0] - 2026-10-13

### Security

- Runtime config screen: a YAML/env `nowo_vault.encryption_key` now counts as an existing key, so "Generate" or a pasted key can no longer silently switch the master key and make every item undecryptable. Rotate with `nowo:vault:reencrypt --persist-new-key`.
- Pasted encryption keys are validated (base64, 32-byte libsodium key) before saving; `VaultRuntimeConfigWriter::update()` rejects invalid keys.
- The master key is no longer stored in `vault_settings` unless `nowo-tech/doctrine-encrypt-bundle` is installed (encryption at rest). The runtime config screen shows a warning and `nowo:vault:reencrypt --persist-new-key` exits before re-encrypting.
- Browser extension login runs the Symfony user checker (`checkPreAuth` / `checkPostAuth`): disabled or locked users no longer receive Bearer tokens. New option `browser_extension.user_checker` (defaults to the `UserCheckerInterface` alias).
- Browser extension CORS: when `cors_allowed_origins` is set, only the listed origins are allowed; the "any `chrome-extension://` / `moz-extension://`" fallback now applies only when the list is empty.

[1.6.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.6.0

## [1.5.1] - 2026-10-13

### Changed

- Development: `composer.json` pins `config.platform.php` to 8.2.0 so the committed lock stays installable on the minimum PHP; CI overrides the platform per matrix cell.
- Repository: `.twig-cs-fixer.cache` is now git-ignored.

### Dependencies

- `nowo-tech/form-kit-bundle` 2.6.1 → 2.7.1 (development lock; #77).
- `nowo-tech/ui-kit-bundle` 1.9.2 → 1.11.0 (development lock; #78).
- `@types/chrome` 0.3.4 → 0.3.5 (frontend tooling; #79).
- `doctrine/orm` 3.7.4 → 3.7.5 (development lock; #80).
- `nowo-tech/doctrine-encrypt-bundle` 2.4.3 → 2.5.0 (development lock; #81).
- `vite` 8.3.2 → 8.3.4 (frontend tooling; #82).
- `jsdom` 30.1.1 → 30.1.2 (frontend tooling; #83).

[1.5.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.5.1

## [1.5.0] - 2026-10-09

### Changed

- **Doctrine ORM SortDirection:** replace string `'ASC'`/`'DESC'` in `#[ORM\OrderBy]` and QueryBuilder `orderBy`/`addOrderBy` with `SortDirection::Ascending`/`Descending` (doctrine/orm deprecation, https://github.com/doctrine/orm/issues/11313); `doctrine/orm` requirement raised to `^3.7` (was `^2.15 || ^3.0`).

### Dependencies

- `igor-php/igor-php` require-dev constraint bumped to `^0.10.0`; Dependabot bumps for `doctrine/orm`, `nowo-tech/form-kit-bundle`, `nowo-tech/ui-kit-bundle`, PHPStan, PHP CS Fixer and npm (`vite` 8.3.2, `jsdom` 30.1.1, `@types/chrome` 0.3.4).
- Lock refreshed: `doctrine/orm` 3.7.4, `nowo-tech/form-kit-bundle` 2.6.1, `nowo-tech/ui-kit-bundle` 1.9.2, Symfony 7.4.20, PHPStan 2.3.1, Rector 2.7.0.
- Demo `symfony8`: Symfony 8.1.8, `doctrine/orm` 3.7.4, `doctrine/dbal` 4.5.0, Twig 3.30.0, latest nowo-tech form widget bundles.

[1.5.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.5.0

## [1.4.8] - 2026-09-27

### Added

- **REQ-CS-008:** `igor-php/igor-php` (require-dev only), root `igor.json`, Composer/`Makefile` `igor` target, and `release-check` wiring for FrankenPHP worker-state audit.

### Changed

- **Worker safety (Igor):** justified `// @igor-ignore` annotations and/or `ResetInterface` / request-scoped fixes so `make igor` passes on package `src/`.

### Fixed

- **FrankenPHP worker mode (no kernel reset):** `VaultRuntimeConfigProvider` no longer memoizes the DB-merged runtime config (including `encryption_key`) in the service; it reads the shared cache pool on every call, so a config change or key rotation from another worker or the CLI is seen on the next request (W-01).
- **FrankenPHP worker mode:** `VaultAccessGuard` no longer caches `ITEM_READ_ONLY_RESOLVE` decisions across requests (stale authorization, unbounded memory) (W-02).
- **FrankenPHP worker mode:** Doctrine repositories resolve the EntityManager from `ManagerRegistry` per call and reset it when a previous flush closed it; `DoctrineOrmVaultSettingsRepository::findByScope()` always refreshes the settings row from the database (W-03).
- **Routing:** `VaultRouteLoader` can be loaded more than once in the same process (W-04).
- **Doctrine:** entities no longer declare `repositoryClass` pointing to the standalone `DoctrineOrm*Repository` services, so `EntityManager::getRepository(VaultItem::class)` (and the other vault entities) returns a default `EntityRepository` instead of throwing a `TypeError`.
- **Doctrine ORM 2:** `VaultMetadataListener` also remaps array association mappings, so the user association target and the item/tag join table name are applied on ORM 2 as well (user associations now use `UserInterface` as the placeholder target until remapped to `user_class`).
- Fixed PHPStan findings (0 errors at level 8); `src/Entity` and `src/Doctrine` are analysed again.

[1.4.8]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.4.8

## [1.4.7] - 2026-08-24

### Changed

- **Demos:** MySQL env policy in FrankenPHP stack (REQ-DEMO-011).
- **Docs:** PHP-FIG PSR evaluation (REQ-CS-007).

### Notes

- **No API or configuration changes** for integrators unless noted above.

[1.4.7]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.4.7

## [1.4.6] - 2026-08-20

### Security

- **Flex recipe:** `when@prod` forces `allow_unauthenticated: false`; document extension `PUBLIC_ACCESS` path; REQ-SEC-004 re-audit **Pass (good)**. Prefer **`^1.4.6`**.

## [1.4.5] - 2026-08-19

### Security

- **Dependencies:** bump `paragonie/sodium_compat` to **v2.5.2** (PKSA-32g2-byr9-drtw / Ed25519 validation) so `composer audit --locked` passes in CI.

## [1.4.4] - 2026-08-19

### Security

- **Flex recipe:** ship `security_nowo_vault.yaml` access rules (REQ-SEC-004). Prefer **`^1.4.4`** over `v1.4.3`.

## [1.4.3] - 2026-08-19

### Security

- **Flex recipe:** `security.access_control` for `^/tools/vault` (REQ-SEC-004).

## [1.4.2] - 2026-08-19

### Security

- **CI:** run `composer audit --locked` after dependency install (REQ-SEC / P3).

## [1.4.1] - 2026-08-18

### Changed

- **Demos:** pin `nowo-tech/hot-reload-bundle` to `^1.4` with FrankenPHP Mercure/`hot_reload` (`dev`/`test` only).

[1.4.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.4.1

## [1.4.0] - 2026-08-04

### Changed

- **FormKitBundle:** depend on [`nowo-tech/form-kit-bundle`](https://github.com/nowo-tech/FormKitBundle) ^2.0. Admin form types use `FormOptionsTrait` + profile `vault` (`#[FormKitConfig]`), including full `VaultItemFormType` field helpers (`withBuilder` / `add*Field` / `addTypedField` for TagInput, PasswordStrength, and folder EntityType). Extension prepends that profile when missing; form types are tagged `form.type` so `FormOptionsMerger` is injected. Test kernel registers `NowoUiKitBundle`, `NowoFormKitBundle`, and `TwigExtraBundle`.

### Added
- **REQ-TWIG-004:** require `twig/extra-bundle` + `twig/string-extra`; `make check-twig-extra` in `release-check`; demos register `TwigExtraBundle`.
- **Twig-CS-Fixer:** `vincentlanglet/twig-cs-fixer`, `.twig-cs-fixer.php`, `composer twig:lint` / `twig:fix`.

### Changed

- **REQ-UI-001-kit:** Require **[UiKitBundle](https://github.com/nowo-tech/UiKitBundle)** (`nowo-tech/ui-kit-bundle` `^1.4`). Vault base loads kit CSS; flashes and row actions compose kit macros. `VaultExtension` seeds `nowo_ui_kit` from root `css_framework` (raw config — avoids required `encryption_key` during prepend) when the host has not configured UiKit. Demo registers UiKit and ships `nowo_ui_kit.yaml` (`tabler` / `tabler-icons`).

[1.4.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.4.0

## [1.3.0] - 2026-08-03

### Added

- **REQ-UI-002:** `security.allow_unauthenticated` (default `false`) with `AllowAllVaultAccessChecker`, compile-time SecurityBundle guard, and controller early-return when the flag is enabled.
- Controllers inject `%nowo_vault.security.allow_unauthenticated%` (manage + runtime config); soft gate replaces hard `#[IsGranted('IS_AUTHENTICATED')]`.

### Changed

- Docs: CONFIGURATION / SECURITY; Flex recipe comments for `access_roles` / `allow_unauthenticated`.
- Dev deps (Dependabot): php-cs-fixer 3.95.18, rector 2.5.9→2.6.0, phpstan group, `phpstan-frankenphp` 1.0.2→1.0.3, vite 8.2.0, jsdom 30.0.1, `actions/stale` v11, doctrine-encrypt-bundle, Symfony 7.4.15 lock refresh.

### Compatibility

- PHP `>=8.2 <8.6`; Symfony `^7.4 || ^8.0`.
- Manage UI with default security settings requires **SecurityBundle** (or set `allow_unauthenticated: true` for trusted local demos only).

## [1.2.0] - 2026-07-30

### Added

- **REQ-UI-001 `css_framework`** — root enum (`tabler` default; also `bootstrap5` / `bootstrap` / `bootstrap4` / `tailwind` / `foundation` / `custom` / `none`). Parameter `nowo_vault.css_framework` and Twig global **`nowo_vault_css_framework`**. Demo layout CDN gated for Tabler/Bootstrap-compatible values.
- Intermediate shell **`vault/base.html.twig`**: manage pages extend it; stacks `vault.css` / `vault.js` with **`{{ parent() }}`** so host layouts keep their assets.

### Changed

- Manage templates (`home`, `items`, `item_form`, `trash`, `shared`, `share`, `runtime_config`) extend **`vault/base.html.twig`** instead of `layout` directly.
- Default **`layout.html.twig`**: `nowo-ui-css-*` / `data-css-framework` on `<html>`; package assets moved into `base` (demo chrome remains Tabler CDN when applicable).

### Documentation

- **[CONFIGURATION](CONFIGURATION.md)** / **[USAGE](USAGE.md):** look-and-feel, host layout, freeze rule for Twig overrides.
- **[UPGRADING](UPGRADING.md)** section **1.2.0**.

## [1.1.5] - 2026-07-29

### Added

- `make check-open-prs`, `coverage-check`, `demo-smoke`, `down-dev` (REQ-MAKE-002 / 007).
- `SYMFONY_DEPRECATIONS_HELPER=max[direct]=0` (REQ-SF-005).
- FrankenPHP Friendly banner (`docs/images/frankenphp-friendly.png`) — REQ-DOCS-017.
- `docs/SECURITY.md` residuals + SEC-004 Pass (conditional) row in 12.4.1.
- Unit tests closing measured PHP coverage gaps for the 100% gate.

### Changed

- Demo Symfony 8 image `dunglas/frankenphp:1-php8.5-bookworm` (REQ-DEMO-010).
- Packagist homepage + GitHub About topics (REQ-DOCS-018).
- CI Symfony matrix drops 7.0 (align with `^7.4`); coverage job on 8.2/7.4.
- `release-check` no longer runs `cs-fix`; includes `check-open-prs` + `coverage-check`.
- PHPStan: `ignoreErrors: []`; Entity/Doctrine paths excluded; FrankenPHP rulesets (REQ-CS-005/006).

## [1.1.4] - 2026-07-22

### Added

- **Demo** — `FRANKENPHP_MODE` (`classic` | `worker`) in `.env` / Compose to switch FrankenPHP Caddyfile without rebuilding the image; documented in [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md)

### Changed

- **CS Fixer** — `fully_qualified_strict_types.import_symbols` enabled; source and tests use imported symbols instead of leading-backslash FQCNs
- **Dev / CI deps** — `nowo-tech/doctrine-encrypt-bundle` ^2.3, Vite 8.1.5, Rector 2.5.7, PHP-CS-Fixer 3.95.15, `actions/checkout@v7`

## [1.1.3] - 2026-07-16

### Added

- **Code of Conduct** — Contributor Covenant (`CODE_OF_CONDUCT.md`); linked from README and [CONTRIBUTING](CONTRIBUTING.md)
- **Git hooks (REQ-GIT-001)** — `.githooks/commit-msg` rejects Cursor `Co-authored-by` trailers; `make setup-hooks`, `make check-no-cursor-coauthor`, `make strip-cursor-coauthor-from-history`
- **Docs** — [GITHUB_CI.md](GITHUB_CI.md) for CI history checks and contributor setup

### Changed

- **CI** — enforces no Cursor co-author trailers on push/PR history
- **release-check** — runs `check-no-cursor-coauthor` before the rest of the QA pipeline

## [1.1.2] - 2026-07-13

### Fixed

- **CI** — PHP 8.4/8.5 × Symfony 8.0/8.1 matrix: test kernel compatible with Doctrine Bundle 3 (`entity_managers.default` config, no deprecated `auto_generate_proxy_classes`, native lazy objects on PHP 8.4+)
- **CI** — Doctrine lazy proxies on PHP 8.2–8.3 via `symfony/var-exporter` in `require-dev`
- **Tests** — E2E and integration suites call `ensureKernelShutdown()` in `tearDown()` to avoid double-boot failures

### Changed

- **Dev** — `nowo-tech/doctrine-encrypt-bundle` bumped to `^2.2` in `require-dev`
- **CI** — workflow installs `symfony/var-exporter`, `browser-kit`, `asset`, and `dom-crawler` per Symfony matrix version

## [1.1.1] - 2026-07-08

### Added

- **GitHub Spec Kit baseline** — `specs/001-baseline/` (product spec + 100% `src/` code inventory), `.specify/` scaffolding, Cursor Agent `speckit-*` skills
- **Docs** — [GitHub Spec Kit](SPEC-KIT.md); expanded [Spec-driven development](SPEC-DRIVEN-DEVELOPMENT.md) (three-layer model, contributor workflow, US-06)

### Changed

- Demo Symfony 8: `doctrine-encrypt-bundle` and `tag-input-bundle` installed from Packagist (`^2.0`, `^1.0`) instead of sibling path repositories; removed extra Docker volume mounts for those bundles

## [1.1.0] - 2026-07-05

### Added

- **Browser extension API** — Bearer-token auth (`/api/vault/extension/login`, `/me`, `/logins`, `/logout`); optional Chrome/Firefox extension under `extension/` with build/sync scripts
- **Item tags** — assign, filter, and search by tag; `{table_prefix}_tags` and `{table_prefix}_item_tag` tables; optional `nowo-tech/tag-input-bundle` integration
- **Database-backed runtime configuration** — optional `config_storage.enabled` with `{table_prefix}_settings`, admin UI, cache invalidation via `VaultRuntimeConfigWriter`; optional `nowo-tech/doctrine-encrypt-bundle` for encrypted key at rest
- **Encryption key rotation** — console command `nowo:vault:reencrypt` (`--old-key`, `--new-key`, `--dry-run`, `--persist-new-key`, `--force`); demo Make targets and `scripts/vault-key-rotation-demo.sh`
- **CSRF protection** — `VaultCsrfTrait` on all manage UI state-changing POST actions (token via `_token`, `X-CSRF-Token`, or JSON body)
- **Extension login rate limiting** — cache-backed `browser_extension.login_rate_limit` (HTTP 429)
- **Token maintenance** — console command `nowo:vault:extension-tokens:purge` for expired Bearer tokens
- **Translations** — German, French, Italian, Dutch, and Portuguese (`NowoVaultBundle.*.yaml`)
- **Events** — `VaultBrowserExtensionAuthEvent` for custom extension authentication
- **Docs** — [Browser extension](BROWSER-EXTENSION.md), [Encryption key rotation](ENCRYPTION-KEY-ROTATION.md); expanded CONFIGURATION, SECURITY, INSTALLATION, USAGE
- **Tests** — E2E for manage CSRF and extension API; unit tests for CORS, auth service, rate limiter, reencrypt, purge command, runtime config

### Changed

- Manage UI templates and `vault.js` include CSRF tokens on POST forms and fetch calls
- Item list row actions extracted to `_item_row_actions.html.twig` (replaces `_item_access.html.twig`)
- `VaultSharedItemResolver` and item repository optimized for extension login resolution
- Extension token `last_used_at` updates debounced (5 minutes)
- Demo Symfony 8: FrankenPHP, browser-extension fixtures, rotation demo commands, integration tests

### Security

- Manage routes require valid CSRF token on mutating POST requests
- Extension login protected by configurable rate limit; session CSRF does not apply to Bearer API (documented)

## [1.0.0] - 2026-07-04

First stable release of **VaultBundle** — password and secrets vault for Symfony.

### Added

- Password and secrets vault: items, folders, grants, trash, password generator
- Item types: login, secure note, credit card, contact, identity documents, document attachments
- Sharing UI for items and folders (user/team grants with read, write, admin)
- `VaultTeamMembershipResolverInterface` for team membership
- Shared items list via `VaultGrant`
- Search by title in vault index
- Read-only mode via `VaultEvents::ITEM_READ_ONLY_RESOLVE`
- Document file attachments (encrypted in payload)
- Server-side libsodium payload encryption
- Symfony events for list queries, access checks, and grant picker (`VaultGrantListQueryEvent`)
- Symfony Flex recipe `.symfony/recipes/nowo-tech/vault-bundle/1.0.0`
- Demo Symfony 8 + FrankenPHP on port **8023**
- Docs: INSTALLATION, CONFIGURATION, USAGE, CONTRIBUTING, CHANGELOG, UPGRADING, RELEASE, SECURITY, ENGRAM, DEMO-FRANKENPHP, SPEC-DRIVEN-DEVELOPMENT, Access control examples

### Changed

- Replaced Yopass share/E2E scaffolding with vault domain model
- Documentation rewritten for vault use cases

[Unreleased]: https://github.com/nowo-tech/VaultBundle/compare/v2.12.0...HEAD
[1.3.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.3.0
[1.2.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.2.0
[1.1.5]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.1.5
[1.1.4]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.1.4
[1.1.3]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.1.3
[1.1.2]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.1.2
[1.1.1]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.1.1
[1.1.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.1.0
[1.0.0]: https://github.com/nowo-tech/VaultBundle/releases/tag/v1.0.0
