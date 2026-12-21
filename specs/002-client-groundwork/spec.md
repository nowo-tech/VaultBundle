# Feature Specification: groundwork for API clients

**Feature Branch**: `feat/2.9.0-client-groundwork`  
**Created**: 2026-12-21  
**Status**: Active  
**Input**: A host application wants to offer its vault to API clients later. The vault needs an origin on its events, the names of changed fields, and id-based services with the rules a client needs, before any route exists.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#client-services-290), [`docs/SECURITY.md`](../../docs/SECURITY.md#client-services-290), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md)  
**Code inventory (traceability)**: [`../001-baseline/code-inventory.md`](../001-baseline/code-inventory.md)

---

## Summary

**Package**: `nowo-tech/vault-bundle` (2.9.0)

PHP services only. No route, no option, no table and no migration. The vault pages and the 2.1 command ports behave as
before; the visible changes are the acting user on folder and tag events and the new data on the events.

---

## User Scenarios & Testing

### US-01 — Know where a call comes from (Priority: P1)

As an integrator, my listeners decide with the context of the client's call and never with the context open in a web page.

**Acceptance**: every event of a client call carries its `VaultClientOrigin`; every other event has null; nothing of one
call is visible to the next one, also after an exception.

### US-02 — Know what a save changed (Priority: P1)

As an integrator, I audit which fields a save changed, without a value.

**Acceptance**: `VaultItemChangeEvent::getChangedFields()`.

### US-03 — Change a part of an item (Priority: P1)

As a client, I send only the fields the person changed and never overwrite what I did not see.

**Acceptance**: `VaultClientItemsInterface::patch()` with `VaultItemPatch` and the edit token.

### US-04 — Tell "unknown" from "not allowed" safely (Priority: P1)

As a client, I can explain to a person why an action on an item they see is refused, without learning about items they
do not see.

**Acceptance**: `VaultAccessDeniedException` against `VaultActionForbiddenException`.

### US-05 — Repeat a trash or restore call (Priority: P2)

As a client on a bad connection, I send the same call twice and get the same answer and one event.

**Acceptance**: `moveToTrash()` and `restore()` of the client items and folders.

---

## Requirements

- **FR-CLIENT-001** Origin: `VaultClientOrigin` (channel, token id, context key, request id; validated, ids only) and
  `VaultClientCall` (actor and origin, never null). `Internal\VaultClientOriginStack` holds the origin during a call
  and each call takes its own off when it ends, by return or by exception. Nothing else empties it, neither a request,
  message or command boundary nor `kernel.reset`: a console command or a main request that a listener runs inside a
  call leaves the call its origin (audit ZOF-L3).
  Every event that a client call can cause has `getClientOrigin()`; a test lists the event classes with and without it,
  so a new class needs a decision. A reveal of a client call uses the origin's channel.
- **FR-CLIENT-002** Changed fields: `ITEM_CHANGED` names the changed payload fields and `title`, `folder`, `tags`,
  `attachment`. Null means "not known": another kind of change, a stored content that cannot be decrypted, or a
  difference under a name the vault does not know. A name the vault does not know is never sent.
- **FR-CLIENT-003** Acting user: `FOLDER_CHANGED` and `TAG_CHANGED` carry the id of the person who did it.
- **FR-CLIENT-004** Client services: `VaultClientItemsInterface`, `VaultClientFoldersInterface` and
  `VaultClientGrantsInterface`. Each method takes a `VaultClientCall` and the expected owner key, compared byte for byte
  with the row. Access is checked before anything else and again on the locked row with the grants as committed.
  Inside a transaction of the application (nesting level above 1) the grants are read once plainly and once with a
  shared lock; when the two differ the call throws `TransientStorageFailure` and the application repeats its
  transaction (audit ZOF-L1). Every write locks a folder before an item, like `VaultItemCommandsInterface::move()` and
  the edit page (audit ZOF-L5).
- **FR-CLIENT-005** Two refusals: `VaultAccessDeniedException` for an unknown id, another owner, no View access and a
  trashed row; `VaultActionForbiddenException` only for a person who can see the row (or is a member of the scope, for
  a creation). A person who may not restore a trashed row gets the first one.
- **FR-CLIENT-006** Patch: omitted keeps, null clears, an empty value is refused; all or nothing; one save and one
  `updated` event (plus `moved`), none when nothing changed; the content is encrypted again only when a field changed.
  Attachments cannot be sent and are kept.
- **FR-CLIENT-007** Validation: `VaultInvalidFieldsException` gives field names and the codes `unknown`, `invalid`,
  `empty`, `min_length`, `min_classes`; never a value.
- **FR-CLIENT-008** Password policy: a login password is checked like in the item form
  (`VaultPasswordPolicyResolverInterface`, `enforceOnSave`). A null policy means no rule.
- **FR-CLIENT-009** A patch that moves an item into a folder with active grants is refused with
  `VaultMoveSharesItemException` unless the caller allows it. The same for `create()` into such a folder and for
  `restore()` into a folder that got grants while the item was in the trash (`allowSharedFolder`, audit ZOF-I2).
- **FR-CLIENT-010** `VaultItemDetailView`: which fields are filled and what the person may do. No value, no file name;
  the attachment size is rounded up to 10,240 bytes.
- **FR-CLIENT-011** Nothing confidential in a log, an event, an exception or a dump. `VaultRevealedValue` and
  `VaultItemPatch` hide their content from every dump function. Titles, fields, tags and names are
  `#[SensitiveParameter]`, and the closures of the write units capture an `Internal\HiddenInput`, so no argument or
  captured value in a trace or a backtrace holds them, also with `zend.exception_ignore_args=Off` (audit ZOF-L2). Field
  values never appear; titles, tag names and folder names do appear inside the stored rows (item, tag and folder
  entities) that Doctrine and the event frames carry.
- **FR-CLIENT-012** Ids: a grantee id that is empty, longer than 128 characters, not UTF-8 or holds a control character
  is refused with `grantee_not_allowed` before any other rule (audit ZOF-L4); an item, folder or grant id that is not
  UTF-8 is unknown, never a database error (audit ZOF-I4).

## Success Criteria

- **SC-001**: the test suite of 2.8.0 passes; the changed tests are the ones about the acting user and the event shape.
- **SC-002**: a test calls the services and finds the origin on every event, and none after the call.
- **SC-003**: two-connection tests on MySQL, MariaDB and PostgreSQL prove that a grant withdrawn, lowered or expired
  between the first check and the lock no longer counts, also inside a transaction of the application, and that
  crossed moves do not wait for each other.
- **SC-004**: new code is 100% covered.

## Open points

- **Grant expiry and time zones** (audit ZOF-I3, since 1.16.0): `expiresAt` is stored by its wall clock, so a date in
  another zone than the server's ends early or late. To settle before 2.10.0 accepts dates from clients: convert to the
  server's zone in `grantAs()`.
- **Scope membership under the lock** (audit ZOF-I7): the per-request memo of scope membership is not read again under
  the lock; see CONCURRENCY.

## Non-goals

- HTTP routes, tokens and rate limits of a client API.
- Attachments through the client services (neither upload nor download).
- Purge, tag deletion, and grants on folders.
- A change of the 2.1 command ports.

## Validation

| Check | Command |
| --- | --- |
| Full QA | `make release-check` or `composer qa` |
| Two-connection tests | `make test-with-db DB=mysql`, `DB=mariadb`, `DB=postgres` |
