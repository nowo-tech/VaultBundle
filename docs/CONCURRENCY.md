# Concurrency

How the vault stays correct when several people, workers or retried requests write the same rows at the same time
(nowo-tech REQ-RUNTIME-003). This page lists the write paths, the conflict answers and codes, the host options and the
residual risks.

## Table of contents

- [Rules the vault follows](#rules-the-vault-follows)
- [Write paths](#write-paths)
  - [Lock order](#lock-order)
  - [Scope membership in a client call](#scope-membership-in-a-client-call)
- [Two people editing one item](#two-people-editing-one-item)
- [Conflict answers and codes](#conflict-answers-and-codes)
- [What is not a conflict](#what-is-not-a-conflict)
- [Host options](#host-options)
- [Retries](#retries)
- [Item limits](#item-limits)
- [Items opened through clients](#items-opened-through-clients)
- [Tests and CI](#tests-and-ci)
- [Residual risks](#residual-risks)

## Rules the vault follows

- **One transaction per user action.** The page actions that write several rows run in one transaction through the
  vault's write unit (`VaultWriteUnit`, built on nowo-tech/transaction-doctrine's `DoctrineTransactionRunner`): an
  item and its tags (create and edit), a scope item with its catalogue flag and tags, and a folder trash with the items
  it detaches. The other writes are one `flush()` or one SQL statement each, which the database runs in one
  transaction (see the table). Grant revocations and purges already ran in `wrapInTransaction()`.
- **Your entity manager is never flushed, cleared or reset.** The vault writes only through its own private entity
  manager (the only mode since 2.0), and a failed unit clears or recreates only that one. Changes your application left
  pending in its own manager stay pending.
- **Nested units repair themselves.** Inside an application transaction a unit is a savepoint: after a failure the
  runner rolls back to it and repairs the nesting level (savepoint-aware; a lost savepoint after a MySQL deadlock is
  never treated as success). The vault's DBAL and bulk DQL writes inside an application transaction already used their
  own savepoint (`VaultSavepoint`, 1.19).
- **Notifications after the commit.** The change events of the vault (`ITEM_CHANGED`, `FOLDER_CHANGED`,
  `TAG_CHANGED`, `GRANT_*`) dispatched during a unit are held until the unit has committed, and dropped when it fails
  (`DeferredVaultEventDispatcher`). With `events.after_host_commit: true` (2.1.0 opt-in, default from 3.0), inside an application transaction (where the unit is a savepoint)
  they wait for the application's outermost commit, follow its released and rolled-back savepoints, are dropped when
  it rolls back, and are dispatched at the next idle point (never inside the commit call). doctrine/dbal 4 only (the
  private manager's connection hook); with the option off, or DBAL 3, they are released when the unit ends. A listener exception of a released event is logged,
  not rethrown (the data is committed); held events wait in a long loop until it goes idle; the next main request
  starts empty. The check and veto events
  (access checks, list queries, grant policy) are dispatched at once, since their listeners answer the vault.
- **Exact keys.** Owner, creator, grantee and scope ids compare byte for byte (binary collation with
  `user_mapping: id`, post-filters on the secret, GDPR and token paths; REQ-SEC-006 / LQ rule since 1.17 and 1.19.3).
- **Host commands lock their row.** The 2.1 command ports read the item or folder with `SELECT … FOR UPDATE` inside
  their unit: a concurrent change waits, and a row purged meanwhile is refused (`VaultAccessDeniedException`), never
  written as zero rows nor announced by an event (audit YF-L1; two-connection tests on MySQL, MariaDB, PostgreSQL).
- **No I/O under a lock.** The only lock the vault takes is the item row lock of an edit (`SELECT … FOR UPDATE`),
  held while the payload is decrypted, encrypted and written; no HTTP call, mail or file is involved (an uploaded
  attachment is already in memory).
- **FrankenPHP worker mode with kernel reset off.** The write unit is stateless; the deferred dispatcher's queue lives
  only for one unit, and what it holds for an application transaction is released or dropped at the end of every
  request, message and command and emptied at the start of the next main request (and at `kernel.reset`); the commit ledger of the conflict answer is a monotonic counter
  of the process, read by difference only.

## Write paths

| Write path | Transaction | Control | Conflict answer |
| --- | --- | --- | --- |
| Item create (`VaultManageController::newItem`, `VaultScopeController::newItem`) | One unit: the item, its catalogue flag (scope) and its tags | Insert; tags are found or created per owner under the unique keys `(creator_id, name)` / `(owner_scope, name)` | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002`. A tag created at the same time by another request: 409 `VAULT_DUPLICATE_KEY` (domain), nothing saved |
| Item edit (`VaultManageController::editItem` POST) | One unit with the item row locked (`SELECT … FOR UPDATE`); a new folder's row first (2.9.0) | Row lock (folder, then item), then the edit token of the page compared with the row ([below](#two-people-editing-one-item)); the stored secrets kept are read from the locked row | Stale page: 409 `VAULT_ITEM_CHANGED` (domain), nothing saved, the current item shown. Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002`. Duplicate new tag: 409 `VAULT_DUPLICATE_KEY` |
| Client services (`VaultClientItemsInterface`, `…FoldersInterface`, `…GrantsInterface`, 2.9.0) | One unit per call, after a first access check without a lock | Row lock (a folder always before an item, also for `create()` and `restore()` into a folder), the grants read again, every access check again, then the edit token (patch). Inside an application transaction the grants are also read with a shared lock and compared (2.9.0, audit ZOF-L1). Not read again: the per-request memo of scope membership (below) | `VaultItemChangedException` for an old token; an access refusal when a grant was withdrawn meanwhile; `TransientStorageFailure` for a lock conflict, or in an application transaction when the grants changed meanwhile (repeat the whole transaction). Nothing saved, no event |
| Item move (`VaultItemCommandsInterface::move()`, 2.1) | One unit | Row lock, the folder before the item (2.9.0; it was the item first, so a move could wait for a client patch that held the folder, audit ZOF-L5) | `TransientStorageFailure` for a lock conflict |
| Folder trash (`VaultManageController::trashFolder`) | One unit: the active items leave the folder, then the folder is marked deleted | Updates by id | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002`; nothing changed (the items stay in the folder) |
| Item trash / restore (`trashItem`, `restoreItem`) | One flush (one row) | Update by id | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002` |
| Item / folder purge (`purgeItem`, trash page) | One transaction: the resource and its grants (`purgeResourceWithGrants()`, 1.16) | Delete by id | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002` |
| Folder create (manage and scope) | One flush (one row) | Insert | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002` |
| Tag delete (`deleteTag`) | One flush (the tag; its links by cascade) | Delete by id, owner checked | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002` |
| Share / grant change / revoke (`shareItem`, `shareFolder`, `revoke*Grant`, `VaultGrantService`) | One statement each; a grant on a folder in a transaction that locks the folder's row first (2.9.0); a revoke of every grant of a resource in `wrapInTransaction()` | Unique `(resource_type, resource_id, grantee_type, grantee_id)` with insert-or-catch (a concurrent grant becomes an update); an update reads the row again, never the number of updated rows (2.9.0): the same grant is `unchanged`, a grant purged meanwhile is inserted again once; conditional delete by id (a revoke that deleted nothing emits no event) | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002` |
| Runtime configuration save (`VaultRuntimeConfigController`, `VaultRuntimeConfigWriter`) | One flush (the settings row) | Last write wins (one admin screen) | Lock conflict: 409 `CONFLICT_001` / `CONFLICT_002` |
| Browser extension login / logout / token touch (`/api/vault/extension/*`) | One flush each (one token row) | Random token hash with a unique key; `last_used_at` touched at most once every five minutes | Lock conflict: 409 JSON `{"error", "code"}` + `X-Conflict-Code` |
| Personal data erasure (`VaultPersonalDataEraser`) | One transaction **per chunk** (grants, items, folders, tags, user references); since 2.5.0, inside a transaction already open on the vault's connection (UserKit's erasure, your unit), every chunk **joins it** (no transaction or savepoint of its own) | Delete / update by id | Rethrown to the caller as it is (no HTTP route of the vault); a deadlock keeps its error code (no lost savepoint), the caller rolls back the whole erasure |
| Extension token revoke (`VaultExtensionTokenCommandsInterface`, 2.5.0) | One write unit: one conditional `DELETE … WHERE id` per token of the user | Ids from an exact read of the user's tokens; a token deleted meanwhile counts as not revoked and emits nothing | `TransientStorageFailure` to the caller (retry) |
| Payload re-encryption (`nowo:vault:reencrypt`) | One flush **per batch** | None: run it in a maintenance window ([residual risks](#residual-risks)) | Console error; the batches before it stay done and a re-run skips them |
| Expired grants purge (`nowo:vault:grants:purge-expired`, `VaultGrantExpiryService`) | One conditional `DELETE … WHERE id AND expires_at <= now` per grant, in batches | Conditional delete: two purgers emit each GRANT_EXPIRED once; a grant extended meanwhile survives | Console error; run the command again |
| Expired extension tokens purge (`nowo:vault:extension-tokens:purge`) | One bulk `DELETE` (in a savepoint inside an application transaction) | Delete by expiry | Console error; run the command again |

`flush()` in `src/`: the repositories' single-row `save()` / `remove()` (inside a write unit when a page action writes
several rows), `detachItemsFromFolder()` (inside the folder-trash unit), `saveBatch()` (one per re-encryption batch),
and the grant repository's revoke inside `wrapInTransaction()`.

### Lock order

Every vault write that locks a folder and an item locks the folder first (2.9.0): the client services, `move()` and the
edit page. Two moves that cross wait for each other at most for the commit of the first one, never in a deadlock. Host
code that locks vault rows in its own transaction should follow the same order.

### Scope membership in a client call

The client services check access again under the lock with the grants as committed. Scope membership is the exception
(audit ZOF-I7): it comes from the per-request memo of your `scope_access` port (`RequestScopedScopeAccessCache`), which
is not read again under the lock. A member removed while a call waits still counts for that call; the next request asks
your port again.

## Two people editing one item

Until 1.19 two people saving the same item could silently lose a change:

- a page opened before another person's save posted every field it showed, so it wrote back the older username, URLs,
  notes, title and folder over that save;
- two saves at the same moment could both read the old row; the second write then kept the old stored password, so the
  first person's new password was lost.

Since 1.20:

- the edit page carries an **edit token** (hidden field `editToken`, a SHA-256 of the ciphertext, title, folder,
  catalogue flag and tag names; `VaultItemEditToken`). The save locks the item row and compares the token: a page
  opened before another save is refused with **409** and `X-Error-Code: VAULT_ITEM_CHANGED`, nothing is written, and
  the edit page of the current item is shown with a message. Saving that page again is a deliberate save over the
  other change;
- the save re-reads the row under the lock, so a save that waits for another one keeps the secrets that one stored
  (an empty secret field keeps the stored value from the locked row, never from an older read);
- a form that posts no token (a host form built before 1.20) is not refused; it still gets the row lock.

## Conflict answers and codes

On the routes of the vault (`VaultConflictListener`, controllers of the vault only; your own routes keep your error
handling):

| Code | When | Status | `Retry-After` | Client should |
| --- | --- | --- | --- | --- |
| `CONFLICT_001` | Deadlock, lock wait timeout or serialization failure (MySQL 1213 / 1205, MariaDB 1020, PostgreSQL 40001 / 40P01 / 55P03, anywhere in the exception chain) and nothing committed since the request started | 409 (`conflict_response.status`) | Yes: `conflict_response.retry_after`, else 1 s | Retry |
| `CONFLICT_002` | The same after a commit earlier in the request (transaction-doctrine's request mark and ledger, `ConflictCode::forRequest()`, when its bundle is registered with `commit_detection`; otherwise the vault's own ledger, fed by transaction-doctrine's commit-tracking middleware on the vault's connection, see `conflict_response.commit_tracking`), a `ConcurrencyConflict` that committed, or a lost savepoint with no deadlock behind it (outcome unknown) | 409 (`conflict_response.status`) | No | Reload, do not repeat blindly |
| `VAULT_ITEM_CHANGED` (`X-Error-Code`) | An item edit page opened before another save of that item | 409 | No | Look at the current item and apply the change again |
| `VAULT_DUPLICATE_KEY` (`X-Error-Code`) | An item save that creates a tag another request created at the same moment (unique key) | 409 | No | Submit the form again (the tag now exists) |

- The `CONFLICT_*` code is in the `X-Conflict-Code` header, which only ever holds `CONFLICT_001` or `CONFLICT_002`. The
  domain codes are in `X-Error-Code`, never in `X-Conflict-Code`.
- HTML pages are rendered by your application's error page (an `HttpException` with the status, the headers and a
  fixed, client-safe message; the storage error is its previous exception, for your logs). `VAULT_ITEM_CHANGED` is the
  vault's own edit page with a flash message.
- The browser-extension API and the JSON actions of the manage UI (reveal, password generator, attachment) answer
  their usual shape `{"error": "…"}` with the code added as `"code"`; the extension API also sends its CORS headers
  and `Access-Control-Expose-Headers: X-Conflict-Code, Retry-After` for an allowed origin.
- Clients key on `code` or the header, never on the `error` text.

## What is not a conflict

- **Unique violations** are not lock conflicts. The only one a vault page can meet under concurrency is the tag
  name, answered with the domain code `VAULT_DUPLICATE_KEY`; the grant unique key is caught by `VaultGrantService`
  (insert-or-update). Anywhere else a unique violation is a real error (500).
- **Lost connections** and any other storage error are real errors (500), never a 409.

## Host options

```yaml
nowo_vault:
    conflict_response:
        status: ~          # 409 (default) or 503; null follows transaction-doctrine's conflict_response, else 409
        retry_after: ~     # seconds of a CONFLICT_001 answer; null follows transaction-doctrine, else 1
        commit_tracking: bundle   # bundle (the connection of database.entity_manager and of every manager mapping the vault's entities), all, or off
```

- With nowo-tech/transaction-doctrine's bundle registered and `commit_detection` on (its
  `nowo_transaction_doctrine.commit_tracking_middleware` service exists), its commit ledger is reused and the vault
  adds no middleware (`VaultCommitTrackingPass`). A `CommitLedger` service without that middleware is ignored: the
  vault keeps its own ledger (audit UE3-CF-2).
- `bundle` wraps the connection of `database.entity_manager` and of every other manager whose mapping covers
  `Nowo\VaultBundle\Entity` (audit UE3-CF-1); never the host's other connections.
- The write unit runs on the vault's own manager (since 2.0 always; the 1.18 mode on yours was removed).
- A host that answers 503 for lock conflicts sets `status: 503`; the codes and headers stay the same.

## Retries

- A `CONFLICT_001` answer is safe to retry: nothing of the request was committed. A `CONFLICT_002` answer is not: reload
  first.
- The vault's write unit runs once (no automatic retry). It is a `DoctrineTransactionRunner`, not transaction-doctrine's
  replaying `WriteUnit`, so `forManagers()` does not apply: the runner only ever repairs the manager it runs on (the
  vault's private manager). A kernel test checks that a failed
  unit writes only through the vault's manager (transaction-doctrine audit UI2-1).
- Conflicts are detected through transaction-doctrine's bounded walk (`findConflict()`, `ThrowableWalk`, 1.7.1): the
  `getPrevious()` chain and Messenger's wrapped exceptions, each throwable once, at most 256. A host that aliases nowo-tech/transaction-contract's runner to
  a retrying adapter does not change the vault's unit; the item edit re-reads its row under the lock on every attempt,
  and no entity from a failed attempt is reused (the failed unit clears or detaches it).
- The vault has no Messenger handlers of its own. Its commands are idempotent by design: the re-encryption skips rows already on
  the new key, the purges delete only what is still expired.
- Principals are re-resolved on every request; nothing about the user is cached across requests (REQ-RUNTIME-002).

## Item limits

`ITEM_CREATE_CHECK` (2.5.0) runs inside the item's write unit, before anything is written. Its `itemCount()` is
serialised per owner, so two creations racing for the last place never both pass: the second waits, counts the first
and is refused.

- **PostgreSQL:** a transaction-scoped advisory lock on a stable hash of the owner key
  (`pg_advisory_xact_lock(hashtextextended('nowo_vault.item_create:<owner key>', 0))`, released at commit or rollback),
  then a plain count, which sees what the previous holder committed. It also covers an owner with **no** stored item
  (audit ZCM-L4), and it locks no item row, so a count never blocks an edit.
  **Isolation level (audit ZCM-v-I1):** the count after the lock assumes READ COMMITTED (the PostgreSQL default), where
  each statement sees what the previous holder committed. A host that runs the item creation inside a REPEATABLE READ
  (or SERIALIZABLE) transaction reads from a snapshot taken before the lock, so two creations racing for the last place
  can both pass and the limit can be exceeded. Run item creation under READ COMMITTED when a limit listener is
  registered.
- **MySQL / MariaDB (and other platforms):** the ids of the owner's stored items are read twice with
  `SELECT … FOR UPDATE`: the first read waits for a creation in flight (row and gap locks), the second counts what it
  committed (only a locking read sees rows committed after the transaction's first plain read). Two first creations
  of an owner both take the gap lock and deadlock instead: one answers 409 `CONFLICT_001` and its retry is counted.

## Items opened through clients

The limit of the client API (2.10.0) is exact on every database. It runs in its own short transaction on the vault's
connection:

1. `INSERT … ON CONFLICT DO NOTHING` (`INSERT IGNORE` on MySQL and MariaDB) makes the person's lock row, committed on its
   own, so two first requests cannot fail each other.
2. The first statement of the transaction is an `UPDATE` of that row. The uses are read only after it, so a request that
   waited never counts from an old snapshot (`REPEATABLE READ`).
3. The commit comes before the decryption, the audit and every call to your application.

The erasure of a person deletes the lock row first, so it waits for a request that is counting and then deletes what that
request saved too.

With `client_api.secret_access_rate_limit` on (2.11.0) the budget of client requests is counted in the same transaction,
under the same lock: the read after the `UPDATE` sees the person's item uses and budget rows together, nothing is
written when either is full, and the inserts follow. No shared or locking read comes before them. Requests of different
people lock different rows; on MySQL and MariaDB their inserts into the same index may wait briefly for each other, but
they never deadlock and never count for each other (tested with two people in parallel).

The limit holds at every isolation level. Keep the default one: with `SERIALIZABLE` on MariaDB, or `REPEATABLE READ` or
`SERIALIZABLE` as the session default on PostgreSQL, most parallel reveals of **one** person fail with 503.

MariaDB 11.6.2 and later turn `innodb_snapshot_isolation` on: a transaction that waited for a row somebody else changed ends
with error 1020 instead of going on. The limit does not depend on it, nor does an erasure in its own transaction. An
erasure inside a transaction of your application that has already read something does: when a reveal of that person is
being counted, it ends with error 1020, the whole transaction is lost, nothing is erased, and it can be repeated (MySQL
and PostgreSQL erase correctly there). The other writes of the vault then answer `CONFLICT_001` or
`TransientStorageFailure` more often, nothing is saved, and the request can be repeated.

The server has then already dropped your transaction: check `isTransactionActive()` before you call `rollBack()`.

A transaction that is already open, a lock timeout or any other storage error refuses the reveal (503). Do not call
`VaultClientItemsInterface::reveal()` inside a transaction: with the API on it throws
`VaultItemLimitUnavailableException`. The budgets of requests a minute (`client_api.budgets`) are best effort in the
cache, like the other budgets of the vault; `client_api.secret_access_rate_limit` is exact.

## Tests and CI

- `tests/E2E/VaultConcurrencyDatabaseTest.php` (group `database`): two connections (a second connection of the test,
  and a separate PHP process for the writer that commits while the request waits) on MySQL 8.4, MariaDB 11.4 and
  PostgreSQL 16, with the private entity manager:
  - a page opened before another save is refused (`VAULT_ITEM_CHANGED`) and the other save is kept;
  - a save that waits for another one keeps that one's password (no lost update);
  - a locked item answers 409 `CONFLICT_001` + `Retry-After` with nothing saved, and the retry works on the same
    connection;
  - a commit earlier in the request gives `CONFLICT_002` without `Retry-After`;
  - a folder trash that meets a lock leaves every item in the folder;
  - two requests creating the same new tag give one tag and the domain 409; saving again works.

  Every session sets `innodb_lock_wait_timeout` / `lock_timeout`, so a hang fails fast.
- `tests/E2E/VaultCreateLimitDatabaseTest.php` (2.5.0, group `database`): a creation racing for the last place waits for
  the other writer's commit, counts its item and is refused (422), on the three servers; on PostgreSQL also the first
  item of an owner with no stored item (advisory lock).
- `tests/Integration/HostPorts/ConcurrentClientCallsDatabaseTest.php` (2.9.0, group `database`): a second process holds
  the row while a client call waits. A grant deleted, lowered or expired there no longer counts, a folder shared there
  stops the move, and of two patches with one token only one is saved. The same inside a transaction of the
  application: on MySQL and MariaDB the call throws `TransientStorageFailure`, on PostgreSQL it refuses, and repeated
  the answer is the refusal; a call in a host transaction works and commits with it. A writer that holds the folder and
  then asks for the item does not deadlock a client patch, a client restore or `move()`. `tests/E2E/VaultConcurrencyDatabaseTest.php`
  does the same for the edit page.
- `tests/Integration/HostPorts/ConcurrentGrantsDatabaseTest.php` (2.9.0, group `database`): a grant that meets the same
  grant, a change or a revoke; a folder grant that meets a running move (the grant waits, or the move is refused); and
  hundreds of grants, revokes and moves that cross in two processes without a deadlock.
- `tests/Integration/ClientApi/ClientApiLimitDatabaseTest.php` (2.10.0, group `database`): of thirty first requests of a
  person in thirty processes exactly twenty are counted; a request that waited counts what the other one saved; a lock
  that never comes refuses.
- `tests/E2E/VaultUserKitDatabaseTest.php` (2.5.0, group `database`): the vault erasure joins UserKit's transaction; a
  later failing eraser and a lock wait both leave every vault row and no open nesting level, the lock error is
  reported as such, and the retry erases everything.
- Unit and kernel tests: the conflict mapping (`VaultConflictListenerTest`: every lock-conflict SQLSTATE / code, 002
  after a commit, JSON shapes, unique violations and lost connections not mapped, host routes untouched), the commit
  tracking pass, the write unit (`VaultWriteUnitKernelTest`, including a unit that leaves the application's pending
  changes pending) and the deferred notifications.
- CI job **Databases on MySQL 8.4 / MariaDB 11.4 / PostgreSQL 16 - DBAL 3 / 4** (`--fail-on-skipped`) is a required
  check, with the **Dependency floor** job (lowest nowo-tech/transaction-* versions, demo lock). The same job runs on
  MariaDB 11.8 (2.10.0), where `innodb_snapshot_isolation` is on.
- Locally: `make test-with-db DB=mysql`, `DB=mariadb`, `DB=postgres`.

## Residual risks

- **Purge of the uses of the client API.** It takes no lock row, so on MySQL and MariaDB a purge that runs at the same time
  as erasures or reveals can end in a deadlock; all of them fail closed and can be repeated, and it runs once a day.
- **Key rotation with writers running.** `nowo:vault:reencrypt` reads a batch, re-encrypts it and writes it
  back without a row lock: an item saved by a user between the read and the write of its batch would get its previous
  payload back. Run the rotation in a maintenance window, as [ENCRYPTION-KEY-ROTATION.md](ENCRYPTION-KEY-ROTATION.md)
  already requires (mixed keys also fail closed for readers during a rotation).
- **Runtime configuration.** Two admins saving the configuration screen at once: the last save wins (one settings row,
  one screen, admin only).
- **A deliberate save after `VAULT_ITEM_CHANGED`.** Saving the page shown with the 409 overwrites the other change with
  what is on that page (it shows the current item, so only the fields the person changes again differ).
- **Folder and tag organisation of an item edited by a grantee.** A grantee with Write changes the content only; the
  owner's folder and tags are never taken from the grantee's page (1.18, SEC-004).
- **Inside your transaction.** When you call the vault inside your own transaction, the vault's unit is a savepoint:
  its notifications are dispatched when the savepoint is released, before your commit. If you then roll back, the
  listeners have seen a change that did not happen (unless `events.after_host_commit: true`). The personal-data
  erasure is the exception since 2.5.0: when it joins your (or UserKit's) transaction, its `GRANT_REVOKED` and
  `PERSONAL_DATA_ERASED` always wait for the outermost commit and are dropped on rollback, whatever that option says
  (audit ZCM-L1). On doctrine/dbal 3 the connection reports no commit: they leave before it.
- **Erasure on another connection.** When the vault's manager uses another connection than UserKit's user manager, the
  vault erasure cannot join UserKit's transaction: it commits per chunk, and a later failing eraser does not bring the
  vault rows back (running the erasure again is safe: it is idempotent).
- **Pending changes of your own.** The vault never flushes them (2.0): code that relied on a vault write to flush its
  own entities must flush them itself (see [UPGRADING](UPGRADING.md#private-manager-only)).
