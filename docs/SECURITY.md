# Security

## Table of contents

- [Threat model](#threat-model)
- [Access control](#access-control)
- [Browser extension API](#browser-extension-api)
- [Secrets and CLI](#secrets-and-cli)
- [Secret fields](#secret-fields)
- [Scope vaults and temporary grants (1.16.0)](#scope-vaults-and-temporary-grants-1160)
- [Reveal, copy and attachments (1.16.0)](#reveal-copy-and-attachments-1160)
- [Password health (1.16.0)](#password-health-1160)
- [Personal data and decrypted export (1.16.0)](#personal-data-and-decrypted-export-1160)
- [Catalogue leakage](#catalogue-leakage)
- [Item limits and extension tokens (2.5.0)](#item-limits-and-extension-tokens-250)
- [Item form in a dialog (2.12.0)](#item-form-in-a-dialog-2120)
- [Client services (2.9.0)](#client-services-290)
- [Client API (2.10.0)](#client-api-2100)
- [Logging](#logging)
- [Accepted residuals (REQ-SEC-004)](#accepted-residuals-req-sec-004)
- [Release checklist (12.4.1)](#release-checklist-1241)

## Threat model

| Asset | Risk | Mitigation |
|-------|------|------------|
| Vault payloads | Disclosure at rest | libsodium secretbox (`encryption_key`); DB stores ciphertext only |
| Master key | Server compromise | Store `VAULT_ENCRYPTION_KEY` in secrets manager; [rotate with a re-encryption plan](ENCRYPTION-KEY-ROTATION.md) |
| Extension login | Brute force | `browser_extension.login_rate_limit` (cache-backed, enabled by default) |
| Extension tokens | DB growth / leaked tokens | Short `token_ttl`, cron `nowo:vault:extension-tokens:purge`, HTTPS |
| Manage routes | Unauthorized access | Symfony firewall + `VaultAccessPolicyInterface`. Keep `security.allow_unauthenticated: false` in production (demo-only AllowAll bypass). |
| Item/folder ACL | IDOR | Owner (user or scope membership) + active `VaultGrant` + events |
| Scope membership | A user who left a scope keeps access | Membership resolved on every request (`VaultScopeAccessProviderInterface`, memoized per request only); a non-member is denied everything, grants included |
| Temporary grants | Access after expiry, escalation | Expiry checked on every read against the clock (no purge lag); temporary grants capped at `write`; never replace a permanent grant |
| Secret fields | Disclosure in HTML / caches | Never rendered; per-field reveal (CSRF, View, rate limit, `ITEM_REVEALED`); `no-store` on every bundle response |
| Share form | Cross-tenant grants | Fail closed without a `GRANT_LIST_QUERY` listener |
| Attachments | Oversized uploads | `max_attachment_bytes` limit |
| Team grants | Wrong team access | Implement `VaultTeamMembershipProviderInterface` carefully |

## Access control

Default: **creator-only**. Extend via:

- `VaultGrant` (user/team + read/write/admin)
- `VaultEvents::ITEM_ACCESS_CHECK`, `FOLDER_ACCESS_CHECK`
- `VaultEvents::ITEM_READ_ONLY_RESOLVE` for view-only mode

## Browser extension API

- Extension endpoints use **Bearer tokens** (not cookie sessions). CSRF does not apply to Bearer API calls; protect tokens (HTTPS, short TTL, purge cron) and keep login rate limits enabled.
- `cors_allowed_origins`: empty allows any `chrome-extension://` / `moz-extension://` origin; a non-empty list allows only the listed origins (other extensions are rejected).
- Extension login runs the firewall user checker (`security.user_checker.<firewall>`, firewall from `browser_extension.firewall`, default `main` or the first secured firewall; `browser_extension.user_checker` overrides it) so disabled or locked users cannot obtain Bearer tokens. Before the Unreleased fix the default fell back to the no-op global `security.user_checker` (or no checker at all when a firewall set a custom `user_checker`): upgrade, or set `browser_extension.user_checker` explicitly. Wildcard `*` is ignored in `prod` (factory rejects it). Never rely on `*` outside local demos.

## Secrets and CLI

- The runtime config screen never replaces an existing master key (YAML/env or DB) and validates pasted keys (base64, 32 bytes). Rotation goes through `nowo:vault:reencrypt --persist-new-key`.
- The master key is stored in `vault_settings.encryption_key` only when `nowo-tech/doctrine-encrypt-bundle` is installed (encryption at rest); otherwise storage is refused.

- Never commit `VAULT_ENCRYPTION_KEY` or production `.env`
- Demo `.env.example` uses a placeholder key for local use only
- `nowo:vault:reencrypt --old-key=…` / `--new-key=…` may expose key material on the process argv — **prefer `--old-key-file` / `--new-key-file`** (file wins when both argv and file options are set). Rotate shell history after any argv use.

## Secret fields

Since 1.15.2 no decrypted secret reaches the item HTML. Secret fields per type: login `password`, `note`; secure note `content`, `note`; card `cardNumber`, `cvv`, `cardPin`, `note`; contact `note`; identity documents `documentNumber`, `note`. They render empty (placeholder "stored value hidden"); an empty submit keeps the stored value, **Clear stored values** empties it. A value is returned only by `POST <item_reveal>` (`/tools/vault/items/{id}/reveal/{field}`): CSRF token `vault_reveal_<item id>` in `X-CSRF-Token`, View access on the item, a secret field of the item type (anything else 404), `security.secret_access_rate_limit` per user, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`. Each reveal dispatches `VaultEvents::ITEM_REVEALED` (ids, field names, channel; never the value); the browser extension `/logins` dispatches it once per returned credential (channel `extension`) and shares the same per-user budget (one bucket for both channels; one `/logins` call is one unit, whatever the number of credentials it returns). The bucket is keyed by user id, or by user identifier when the user object has no id. The limit is best effort: it needs a cache pool shared by all workers and persistent, and concurrent requests can slightly exceed it. Every bundle response carries `Cache-Control: no-store, private`, `Pragma: no-cache` and `X-Content-Type-Options: nosniff`.

Browser autofill and password managers (2.12.0): the item form and its descriptive fields carry `autocomplete="off"`
(they describe someone else's account, not the signed-in user). `password`, `cvv` and `cardPin` carry
`autocomplete="new-password"`, because Chrome ignores `off` on password fields and would otherwise fill the user's own
login for this site into a stored item, or offer to save a stored item as this site's password. Every secret field and the
username carry `data-1p-ignore`, `data-lpignore="true"`, `data-bwignore` and `data-form-type="other"`. The secret text
fields (`secureNote`, `cardNumber`, `documentNumber`, `note`) carry `spellcheck="false"`, `autocapitalize="none"` and
`autocorrect="off"`, so an enhanced (cloud) spellchecker never receives a secret. These are hints: a browser or an
extension may still ignore them.

Sharing fails closed: without a `GRANT_LIST_QUERY` listener listing grantees nobody can be granted (`security.allow_unlisted_grantees: true` restores the unsafe free-text form). `security.deny_status: 404` hides whether an item or folder exists from users without access.

## Scope vaults and temporary grants (1.16.0)

| Area | Threat | Control |
| --- | --- | --- |
| Grants: escalation | A temporary grantee mints permanent grants that outlive its expiry | Temporary grants are capped at `write` by the config tree (`grants.temporary.max_permission`); Share needs `admin` |
| Grants: escalation | A `write` grantee moves an item into its own folder to inherit folder grants (GHSA-vq49-95v8-97mg) | Folder grants apply only when the folder has the item's owner; folder / tag changes need the personal owner or scope admin |
| Grants: escalation | Self-grant, or a temporary grant that downgrades or replaces a permanent one | `self_grant`; a covered temporary grant is `unchanged`, an upgrade is refused (`would_replace_permanent`) |
| Grants: escalation | A host approval acts with a stale approver | `grantAs()` re-checks Share at the call |
| Grants: escalation (residual R3) | A demoted scope admin keeps what they granted to their own team | Accepted. Veto in `GRANT_POLICY_CHECK`; the baseline still drops with the role |
| Grants: expiry | An expired grant works until the purge | Filtered in every query **and** re-checked with `VaultGrant::isActiveAt()` against `ClockInterface`; the purge only deletes rows and emits `GRANT_EXPIRED` |
| Grants: expiry | Clock skew between web nodes and the database | `now` comes from PHP (`ClockInterface`), never from the database; run NTP. Active while `now < expiresAt` |
| Grants: races | Double revoke, revoke vs purge, extend vs purge | Conditional `DELETE … WHERE id` (and `expires_at <= now` for the purge) with an affected-rows check: one event per deletion; an extended grant survives |
| Grants: races (residual R1) | A revoke lands while a request is between the access check and the response | Accepted: the window is one request |
| Grants: cross-tenant | Any typed grantee id is accepted | Fail closed without a `GRANT_LIST_QUERY` listener (1.15.2); a user grantee of a scope resource must be a scope member (`grantee_not_in_scope`) |
| Grants: cross-tenant | A user who left an organization keeps item grants | The membership gate runs before grants on every request |
| Grants: cross-tenant | Team ids collide across organizations | Host obligation: namespace team ids (e.g. `org-<uuid>:group-<uuid>`); the bundle compares them opaquely |
| Scopes | A forged `{scope}` in the URL | Route requirement `[a-z0-9][a-z0-9_-]{0,127}` + `resolve()` on every request; the scope key is never read from form data; a non-member gets the deny status |
| Scopes (SEC-004 FQ-L1) | A grants-only member (no baseline) learns the scope's folder and tag names from the scope page or the item page's folder select (FQ-L4, FQ-I12) | The page lists only the folders and tags of the items the member may View (folders with their ancestors) and the folders the member may Share; the item page shows only the current folder to members who cannot organise the item, and the same filtered list to Admin grantees; members with a baseline see all of them |
| Scope tags (SEC-004 FQ-I4) | A user with Admin on one scope item (a scope admin, or an Admin grant) creates scope tags by tagging it; the names then show to members and in the catalogue | Accepted: tagging is an item edit. Hosts that want tag creation restricted to `create` members veto Admin grants in `GRANT_POLICY_CHECK` or keep item grants at `read` / `write` |
| Ownership | Scope rows deleted with their creator | `creator_id` is NULL on scope rows; `created_by_id` is `ON DELETE SET NULL` (audit only, never used for access) |

Accepted residuals added in 1.16.0: **R1** the in-flight request at revoke time; **R2** plaintext in PHP memory while a value is decrypted (reveal, copy, attachment, `/logins`, and the health report and decrypted export of later blocks), inherent to server-side encryption; **R3** team self-grants after a demotion.

## Reveal, copy and attachments (1.16.0)

| Threat | Control |
| --- | --- |
| Field probing, or a field a read-only grantee should not see | Per-type allow-list (`reveal.revealable_fields`, default the secret fields; anything else 404 like an inaccessible item) and the `ITEM_FIELD_REVEAL_CHECK` veto |
| Cross-site POST, `<img>` or link prefetch triggers reveals | POST only, per-item CSRF token in a header, no GET route; no CORS on these routes |
| A compromised session dumps every secret | `security.secret_access_rate_limit` plus `reveal.rate_limit` (per minute, per hour, per item and field), `REVEAL_THROTTLED`, an audit event per reveal |
| Values in logs, events, exceptions, the profiler, flashes or caches | Events carry no value (reflection test); `VaultRevealedValue` never shows its value in a dump (`VarDumper` and `var_export()` since 2.9.0) and refuses serialization; `VaultDecryptionFailedException` has a generic message and no previous exception; `#[\SensitiveParameter]`; the profiler is disabled on these routes; `no-store` |
| The value stays in the DOM or the back/forward cache | Auto-hide, wipe on `pagehide` / hidden tab / dialog close, Copy without the DOM, `no-store` |
| Copy leaves the value in the system clipboard (SEC-004 FQ-I11) | Accepted: the bundle never reads or clears the clipboard (the Clipboard API cannot tell whether the user copied something else since, and clearing it would discard that). Users clear it themselves; hosts with OS clipboard history should tell users so |
| A host veto (`ITEM_FIELD_REVEAL_CHECK`) is bypassed through the extension `/logins` (SEC-004 FQ-L2) | `/logins` dispatches the same check for `password` (channel `extension`, purpose `autofill`); a vetoed password is sent empty and left out of the audit event's field list |
| The reveal succeeds although the audit write failed | A throwing audit listener refuses the reveal (503): no audit, no reveal |
| A downloaded file is rendered in the page origin or carries user data in its name | Always `application/octet-stream`, `nosniff`, `Content-Disposition: attachment` with a sanitised basename, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow` |
| Decrypt during a key rotation | Fails closed with a generic 503 |

## Password health (1.16.0)

| Threat | Control |
| --- | --- |
| Reuse side channel: the report says that a password equals one in an item the viewer cannot open (another user, another scope) | Reuse is computed only over the items the viewer may View, within one owner; the others are counted in `skipped` and never compared (oracle test) |
| Stored fingerprints become an offline guessing target | Fingerprints use a per-run random 32-byte HMAC key, wiped after the run; nothing is persisted or returned |
| Oracle by planting guesses | A scope report needs `health` (scope admin in the host application), who already has View on every compared item |
| A cache leaks values or fingerprints | Off by default; when on, only the report (flags, titles, group numbers) is cached, per viewer |
| The health page is reloaded to burn CPU or the breach API (SEC-004 FQ-I2) | Each computed report decrypts every examined password (up to `health.max_items`). `health.min_interval_seconds` (10 s) limits computed reports per viewer and owner; breach answers are cached per item and secret change (`health.breach_cache_ttl`), never keyed by the value |
| A breach lookup sends the password or its full hash | `VaultBreachCheckerInterface` is host code: use a k-anonymity range API (5-character SHA-1 prefix) and declare it in the privacy text. Failures count as unknown (`null`) |
| The policy violation echoes the password | The message names the missing rules only; the invalid value is blanked |

## Personal data and decrypted export (1.16.0)

| Threat | Control |
| --- | --- |
| An old login or remember-me counts as fresh | The bundle checks `authenticatedAt` against its own clock (`export.reauth_max_age`, default 300 s, at most 900 s; 30 s skew) |
| MFA bypass through the hook: login-time MFA, a recovery code, `mfaEnrolled: false` | Factor sets enforced by the bundle (`accepted_primary_factors`, `accepted_mfa_factors`; recovery codes excluded by default). Host obligations below. Residual **R4**: a dishonest hook cannot be detected |
| A proof is replayed, or comes from another session | Single use: the host's `consume()` before the first byte **and** the bundle's own list of used proof ids (cache pool); `sessionBinding` must equal `sha256(session id)`; purpose binding |
| A cross-site POST starts a download | CSRF token `vault_personal_export` plus a fresh proof the attacker cannot produce |
| Caching, sniffing, rendering in the page origin, user data in the file name | `Cache-Control: max-age=0, no-store, private`, `Pragma: no-cache`, `nosniff`, `Content-Disposition: attachment` with a fixed ASCII name, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox`, `Referrer-Policy: no-referrer`; the profiler is disabled |
| The file lands on disk | `StreamedResponse` written in batches with `echo` / `flush()`; no temporary file (static test plus a temp-dir listing); `X-Accel-Buffering: no` |
| Size / DoS | Pre-count and size estimate (413; `SUM(LENGTH(ciphertext))` + 512 bytes per item, SEC-004 FQ-I6), batches of 50 entities detached after use, cooldown (429) |
| Scope or shared items in the file | The query is `creator = user AND owner_scope IS NULL AND deleted_at IS NULL`; fixture test with markers |
| The export is not audited | `ITEMS_EXPORTED` before the first byte; a throwing listener refuses with 503 (no audit, no export) |
| Mid-stream decrypt failure (key rotation) | Pre-flight for exports up to 500 items (503 before any byte); otherwise the stream stops and the file is invalid by construction (no closing bracket, `#error` CSV trailer); logged as an error with the exception class |
| CSV formula injection (SEC-004 FQ-L3) | The Q-O7 premise ("only the user's own data, nobody can plant cells") does not hold: a **Write grantee** can edit the title, username, note and websites of the owner's items. By default every CSV cell starting with `=`, `+`, `-`, `@`, tab or CR gets a leading `'` (OWASP), and the page says so. `export.csv_raw_values: true` restores exact values for owners who accept the risk; JSON is always exact |
| The personal-data export leaks values or third-party titles | Scalar queries, metadata only; titles of received grants only when the user can View the resource now; scope item titles omitted |
| The exporter loads resources to decide the received-grant titles (SEC-004 FQ-I3) | Accepted deviation: for each received grant it loads the item or folder (ciphertext included, never decrypted or output) and asks the access guard, so the host's `ITEM_ACCESS_CHECK` / `FOLDER_ACCESS_CHECK` listeners run in whatever context calls the exporter (CLI, a queue worker for an access request): they must not depend on a request or a session there |
| Parallel POSTs with one proof (SEC-004 FQ-I1) | With `export.lock_factory` (default `lock.factory`) the proof check, consume, used-proof list and cooldown run under a per-user lock; without symfony/lock the window is two requests of the same session, and an atomic host `consume()` closes it |
| The eraser leaves orphans or relies on cascades | Explicit ordered deletes, one transaction per batch, tests over the six tables; grants given on scope resources are kept with `created_by_id = NULL` |
| An erasure step has no export (REQ-DATA-004, 2.5.0) | `VaultPersonalDataExporter::ERASURE_SECTIONS` maps every `VaultErasureResult` key to its section; a parity test fails when a step is added without one. `grants_on_personal` never names the creator of a grant another person made |
| UserKit erases half the account (2.5.0) | The `vault` eraser joins UserKit's transaction on the same connection: a later failing eraser rolls the vault rows back too; no savepoint, so a deadlock is never hidden behind a lost savepoint. On another connection the vault commits per chunk (idempotent; documented in CONCURRENCY.md) |
| Listeners told about an erasure that was rolled back (audit ZCM-L1) | Joined to UserKit's transaction, `GRANT_REVOKED` (reason `erasure`) and `PERSONAL_DATA_ERASED` are held until its outermost commit and dropped on rollback, whatever `events.after_host_commit` says (doctrine/dbal 4; on DBAL 3 the connection reports no commit) |
| The UserKit export section leaks values (2.5.0) | Same metadata as the exporter (no value, ciphertext, token or hash; test with markers); the user id key is dropped |

**Host obligations** for `VaultReauthenticationProviderInterface` (the bundle cannot verify them): list in `factors` only
the factors verified in the re-auth step (never at login, never through remember-me or an SSO session reuse); read
`mfaEnrolled` from the store, not from the session; protect the re-auth page against CSRF and rate-limit it; regenerate
the session id **before** recording `sessionBinding`; follow `returnTo` only when it is a same-origin path; return a
consumed proof never again.

## Catalogue leakage

The catalogue is metadata only by construction (scalar queries: no item, no ciphertext is loaded), but what it shows
is disclosed to every member with the `catalogue` flag:

1. **Titles.** Users put hosts, account emails or even passwords in titles. The item form of a scope item warns about
   it; the title stays searchable by design.
2. **Existence and inventory.** Members learn which services the scope uses and how many credentials exist per type
   (`item_type` reveals that a card, passport or ID document is stored). Use *Hide from the catalogue*
   (`catalogue_hidden`) per item; keep identity documents in personal vaults.
3. **Change timing.** The date (not the time) of the last change is shown.
4. **Tags** can name environments ("prod", "root").
5. **Enumeration.** Item ids are random UUIDs and every item route checks access; with `deny_status: 404` an id
   confirms nothing.
6. **No URL leak.** `websites` stays encrypted and never reaches the catalogue.

7. **Creator filter (2.5.0).** `?owner=<id>` tells a member which items a given person created (host application spec 185 shows
   the owner in the catalogue). It discloses nothing beyond the scope's catalogue; the entries still carry no creator,
   the page never shows another person's name or id, and an erased creator matches nothing. The id is compared exactly
   (binary collation with `user_mapping: id`; with the relation mapping it is resolved through the user directory
   first, so a malformed id never reaches an integer or UUID column).

Accepted residual **R5**: catalogue metadata is disclosed to scope members, by design.

## Item limits and extension tokens (2.5.0)

| Threat | Control |
| --- | --- |
| A limit listener sees secrets | `ITEM_CREATE_CHECK` carries the owner key, ids and the type only; it runs before the payload is encrypted and never receives it |
| Two creations race past a plan limit | `itemCount()` is serialised per owner inside the write unit: a PostgreSQL advisory lock on the owner key (first item included), or a double `FOR UPDATE` read elsewhere (two first creations deadlock: 409, retry) |
| A refusal reason is reflected into the page | The reason is a validated code (`[a-z0-9_.-]{1,64}`) for host logs; the page shows a fixed translated message |
| A user lists or revokes another user's extension tokens | The token port reads the user's tokens with an exact owner check (PHP `===` after the query) and deletes only those ids; another user's id, an unknown id and an id already gone all answer `false` |
| Token secrets leave through the port or its event | Views and `EXTENSION_TOKEN_REVOKED` hold ids and dates only; the hash is never selected |


## Item form in a dialog (2.12.0)

`web_ui.item_form_dialog` only changes markup; the item routes answer the fragment to a request with the dialog header
whatever the option says. The header is a custom request header: another site cannot send it without a CORS preflight,
and it only changes the layout, never access.

- **Same access, same data.** The fragment is the same Symfony form and view model as the page: the same access checks
  (`denyUnlessItemAccess`, 404 for an item of another scope on a host mount, the read-only fragment for a read grant and
  403 on its POST, 404 for a trashed item), the same `clearSecrets()` (secrets render empty with a placeholder and
  `data-vault-secret-field`; `PasswordType` fields are `always_empty`), and the same per-item reveal token. On a 422 the
  text secret fields echo what the user submitted, as the page does. A test pins that the fragment holds no stored secret
  and marks the same secret fields as the page.
- **CSRF unchanged.** The form's own token; an invalid token is a root error and 422, nothing is saved. No GET writes.
- **Headers.** Every answer (page, fragment, 204, 303, 409, 422) carries `Vary: <dialog header>`, and
  `Cache-Control: no-store, private`, `Pragma: no-cache`, `Expires: 0` and `X-Content-Type-Options: nosniff` from
  `VaultNoStoreResponseListener`; the 204 is `no-store` itself.
- **Redirects.** Only URLs generated by the router or the scope URL generator; no target is read from the request. The
  dialog gets UiKit's `RemoteDialogResponder::redirect()` with a same-origin path only: when the generated URL is absolute
  and another origin (a mount route with a host or scheme requirement the request does not meet), the dialog goes to the
  vault index instead (else `/`), never to that URL. The page keeps the redirect to the generated URL. The save is
  committed before, so this answer never fails. UiKit's client follows path-absolute targets only.
- **Nothing left after close.** On the dialog's `close` (capture, before UiKit empties the body) and on
  `nowo-ui:remote-form:closed`, vault.js wipes every revealed value (empty value, masked type, `aria-pressed=false`),
  clears the auto-hide timers and aborts the binding, which removes every listener (`visibilitychange`, `pagehide`,
  `close`, the buttons). A reveal answered after the close is dropped. The binding is scoped to the dialog content and
  idempotent, so re-renders after a 422 add no listeners. Nothing is kept in a cache, `sessionStorage` or history.
  **Limit:** JavaScript strings already fetched cannot be zeroed; they are only dropped for garbage collection.
- **Worker mode.** The fragment path keeps no state in services (the responder and the factory are stateless).

## Client services (2.9.0)

PHP services for a host application that offers its vault to API clients with routes of its own: authenticating the
client, its token and its rate limits are then the host's work. The bundle's own routes are the
[client API](#client-api-2100).

| Threat | Control |
| --- | --- |
| A listener decides with the context open in a web page, not with the client's | Every event of a client call carries its `VaultClientOrigin`; the call cannot be built without one |
| The origin of one request reaches the next (worker mode) | Each call removes its own origin when it ends, also after an exception, so the stack is empty when no call runs |
| A command or main request run inside a call changes its origin (a wrong channel in the audit, a veto fooled) | Nothing but the end of a call empties the stack: no boundary and no `kernel.reset` (2.9.0, audit ZOF-L3) |
| A token in an audit log | The origin has the **id** of the token. Never put the token itself in it |
| A client acts on a row of another vault | The expected owner key is compared byte for byte with the row, before and after the lock |
| A client learns that an item exists | One answer (`VaultAccessDeniedException`) for an unknown id, another owner, no View access and a trashed item. `VaultActionForbiddenException` only for a person who can see the row, or who is a member of the scope when creating |
| A grant is withdrawn while the call waits for the row | The grants are read again and every check runs again under the lock. Inside a transaction of the application, where MySQL and MariaDB may answer from an older snapshot, they are also read with a shared lock; when the two differ the call throws `TransientStorageFailure` (audit ZOF-L1) |
| A move shares an item without anybody noticing | `patch()`, `create()` and `restore()` refuse a folder with active grants unless the caller allows it |
| A grantee id the policy sees in one form and the database stores in another (a NUL byte on PostgreSQL) | Empty, over 128 characters, not UTF-8 or a control character: `grantee_not_allowed` before any other rule, also in `grantAs()` and on the share page (audit ZOF-L4) |
| A client overwrites what it did not see | Omitted fields stay, an empty value is refused, the edit token must match |
| Values in errors, events or dumps | Field names and codes only; `VaultItemPatch` hides its content from dumps and cannot be serialized |
| Values in a stack trace (`zend.exception_ignore_args=Off`) or a listener's backtrace | Titles, fields, tags and names are `#[\SensitiveParameter]`; the write units' closures capture an `Internal\HiddenInput` that hides them; a test throws from every event listener (audit ZOF-L2). Field values never appear. Titles, tag names and folder names still appear inside the stored rows (item, tag and folder entities) that Doctrine and the event frames carry |
| A file recognised by its exact size | The size is rounded up to 10,240 bytes; the file name is not in the view |

Rule for your listeners. Client routes always pass an origin; the kit's client code cannot call a command without one,
and a test proves it for each event. A host listener that finds no origin uses the web page's context only if there is a
signed-in web session, and refuses otherwise.

## Client API (2.10.0)

Off by default. The server encrypts and can decrypt, so whoever fully controls an unlocked computer sees what its owner
opens. The API makes a theft small, slow, visible and easy to stop; it cannot make it impossible.

| Threat | Control | What remains |
| --- | --- | --- |
| A copied token | No value without a check secret, which the person gets after a proof on your server and which works for one session only | Titles, folder names and tags can be read |
| A token without the vault, turned into one with it | Fixed scope names; the resolver is asked on every request | Your token service must not exchange tokens for the vault |
| Looking for ids | The order token, scope, context, access, feature, check, body, id; one 404 for everything that cannot be opened, one 403 for every bad check | Small time differences |
| An id of another organization of the same person | The vault of an item must belong to the context of the request, for filters too, and the owner key is compared again by the service that opens it | |
| A colleague who left | Scope membership and `mayOpenSharedFrom()` are asked on every request, by list and by id | The web asks only for the grant |
| A share of one organization shown in the context of another (2.11.0) | With `VaultClientSharedContextPolicyInterface` the question about a colleague carries the context of the request, so the application can require a common membership there | A policy that only implements `mayOpenSharedFrom()` answers without the context: keep `shared` off in your contexts until it has it |
| Opening everything at once | 20 different items an hour and 60 a day for a person, exact, in the database; a new session or an empty cache changes nothing | A thief picks the best 20 first |
| A busy client blocking the web pages, or the other way round (2.11.0) | `client_api.secret_access_rate_limit`: a budget of client requests that open values, per person, exact, apart from the web ones (`security.secret_access_rate_limit` and `reveal.rate_limit`, which clients then do not spend) | Off by default: clients and the web share both web budgets |
| Counting or searching what a listener refuses | Pages and `hasMore` are counted over visible rows only; folders and tags do not change with a refusal; a request looks at 10,000 rows at most | Response time still tells: a search that hits one refused row is measurably slower. The web list of a scope shows refused items too. A listener is not a way to keep a title secret from members with a baseline. A folder or tag name of a scope is shown to every member with a baseline, as on the web |
| Keeping the server busy with lists | 120 requests a minute for each session; a request looks at 10,000 rows at most, and has few of them in memory at once | Only the number of requests is limited, not their cost: a late page, or a search with many refused rows, reads everything before it (some tenths of a second for 1,000 rows, 2 to 6 seconds for 10,000) |
| A path written in another way (`/api/vault/%761/me`), an import with a prefix | Headers, profiler and error format follow the decoded path and the matched route | |
| A value in a cache, log, dump or trace | `no-store`; the profiler is off; values are kept out of dumps and arguments; errors are codes | Memory of the process |
| A failure half way | Limit, decryption or audit fails: 503 and no value. One of your listeners fails: 500 and no value. An item counted before the failure stays counted. Since 2.11.0 every 503 of a known person sends `CLIENT_DENIED` with the reason and the origin, and a reveal that passed every check sends `REVEAL_FAILED` (on the web too, channel `web`) | |
| Guessing tokens | 60 invalid tokens a minute per address. A valid token never spends or meets that budget, except to sign out where the vault is closed and nobody is named | |

There is no CORS header and no cookie: a page of another origin cannot use the API, and a session cookie changes nothing.

**What your application must do:**

1. Decide for the **person in the call** in every vault listener and port, with the context of the origin
   (`getClientOrigin()`). Refuse a client call without a person. Say in `vaultsIn()` where the vault is closed for the
   person: null. A token service that checks the module may do it for another context than the one of the request.
2. Never give the vault scopes through a token exchange. Every device needs an approval by the person, and on that page
   the vault is not ticked in advance. Recommended life of a session: 7 days without use, 30 in all.
3. Refuse the approval of a device, and the check, in a session where an administrator acts as somebody else.
4. Write the audit row of a reveal with the channel, and throw when you cannot: the value then does not leave.
5. End a session by its token alone (`VaultClientTokenRevokerInterface`): where the vault is closed for the person, you may
   get no principal.
6. Resolve tokens, sessions and proofs on the primary database at every call.
7. Offer a page "items this device opened": after a theft, those are the passwords to change.
8. Hide `Authorization` and `X-Vault-Check` in access logs, traces and error reports, and keep the bodies and query
   strings of `/api/vault/v1` out of them: a search text can be private.
9. A limit per address inside your resolver counts only refused tokens, or is far above the traffic of an office.
10. Give the client the code or secret of a check only by redirect to the app that asked. No polling, no device code.
11. Keep `zend.exception_ignore_args=On` in production.

The origin of a call is kept on a stack for the synchronous kernel. Two client calls interleaved in Fibers within one
request could take each other's origin off (audit ZOF-v-I5); do not run them so.

## Logging

The bundle logs through the injected `Psr\Log\LoggerInterface` (`logger` service; no-op when none is registered). Every record carries `bundle: nowo_vault` and an `action` key; context holds identifiers and counters only.

| Event | Level | Context |
|-------|-------|---------|
| Extension login rejected (bad credentials / account or Vault role denied) | notice | `reason` only — **never** the submitted username or password |
| Extension token issued / all tokens of a user revoked | info | `user_id`, `count` |
| `/logins` lookup truncated by `max_login_items` | warning | `user_id`, `available`, `scanned` |
| Grant created / updated / revoked | info | `resource_type`, `resource_id`, `grantee_type`, `grantee_id`, `permission`; since 1.16.0 also `expires_at` and `actor_id` when set |
| Grant refused (1.16.0) | notice | `code`, `actor_id`, `resource_type`, `resource_id` |
| Expired grants purged (1.16.0) | info | `count`, `dry_run` |
| Field revealed / copied / attachment downloaded (1.16.0) | info | `user_id`, `item_id`, `field`, `purpose`, `channel` |
| Reveal throttled (1.16.0) | warning | `user_id`, `item_id`, `window` |
| Reveal refused: audit listener failed (1.16.0) | error | `user_id`, `item_id`, exception **class** |
| A listener of a failed reveal failed (2.11.0) | error | `reason`, exception **class** |
| Health report generated (1.16.0) | info | `user_id`, `owner`, `examined`, `weak`, `reused`, `old`, `breached` |
| Export refused (1.16.0) | notice | `user_id`, `reason` code (`invalid_request`, `reauth_missing`, `reauth_stale`, `primary_factor_missing`, `mfa_missing`, `session_mismatch`, `reauth_replayed`, `too_large`, `cooldown`, `decrypt_failed`, `audit_failed`, `busy`) |
| Items exported (1.16.0) | info | `user_id`, `count`, `format` |
| Export stream failed (1.16.0) | error | `user_id`, exception **class** |
| Personal data erased (1.16.0) | info | `user_id`, counts per step |
| Client API request refused (2.10.0) | notice | `user_id`, `route`, `error`, `reason`, `request_id` |
| Client item limit reached / could not be counted (2.10.0) | warning / error | `user_id`, `kind`, `window` / exception **class** |
| Client budget spent (2.11.0, `client_api.secret_access_rate_limit`) | warning | `user_id`, `item_id`, `window` (`client_secret_access`) |
| Client recent check failed, or a listener of a client event failed (2.10.0) | error | `user_id` / exception **class** |
| Item / folder purged | info | `item_id` / `folder_id` |
| Runtime configuration updated / reset | notice | changed top-level **keys** and `encryption_key_change` (bool) — never the values |
| `nowo:vault:reencrypt` started / finished / rejected / failed; key persisted to DB | info / error / notice | `dry_run`, `include_deleted`, counters, error message (no key material) |
| `nowo:vault:extension-tokens:purge` | info | `count` |

Never logged: master keys (YAML, DB or CLI options), item payloads (passwords, notes, attachments, card data), item titles, Bearer tokens or their hashes, check secrets or their hashes, search texts of the client API, usernames typed in the extension, session ids; since 1.16.0 also revealed values, health fingerprints and their HMAC key, export contents, re-auth proof ids and session bindings, and the file names of attachments (they may contain personal data). Route your Monolog handlers so these records do not reach third parties you would not trust with resource ids.

## Accepted residuals (REQ-SEC-004)

Documented and accepted for **Pass (good)** / overall **Low** (re-audit **2026-08-20**):

1. **R2:** plaintext payloads exist in PHP memory briefly after decrypt (inherent).
2. Extension Bearer API has no CSRF (token auth by design; rate limit + TTL + purge cron).
3. Operator CLI key-on-argv risk when using `--old-key` / `--new-key` instead of `--*-key-file` (documented above; file-based options are the supported operator path).
4. Generated encryption keys are shown **one-time** via session (not flash); host must use HTTPS.

## Release checklist (12.4.1)

Before tagging a release, confirm:

| Item | Notes |
|------|--------|
| **SECURITY.md** | This document is current and linked from the README. |
| **`.gitignore` and `.env`** | `.env` and local env files are ignored; no committed secrets. |
| **No secrets in repo** | No `VAULT_ENCRYPTION_KEY` or production credentials in tracked files. |
| **Recipe / Flex** | Demo `.env.example` uses placeholder keys only. |
| **Input / output** | Encryption at rest via libsodium; runtime key shown one-time only in UI. |
| **Dependencies** | `composer audit` run; issues triaged. |
| **Logging** | Logs do not print encryption keys, tokens, or vault payloads. |
| **Cryptography** | Unique `VAULT_ENCRYPTION_KEY` per environment; rotation plan documented. |
| **Permissions / exposure** | `VaultAccessPolicyInterface` and grants configured for production roles. |
| **Limits / DoS** | `max_attachment_bytes`, extension login rate limit, token TTL and purge cron. |
| **AI security audit (REQ-SEC-004)** | **Pass (good)** / Low — re-audit 2026-08-20 (one-time session key, manage CSRF, Flex access_control, Bearer extension documented). |

See [examples/AccessControl.md](examples/AccessControl.md).
