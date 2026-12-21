# Feature Specification: client API, read and reveal

**Feature Branch**: `feat/2.10.0-client-read-reveal`  
**Created**: 2026-12-21  
**Status**: Active  
**Input**: Native clients read the vault and open single values with a bearer token. The host application resolves tokens, contexts and proofs; the vault decides about every id.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#client-api-2100), [`docs/SECURITY.md`](../../docs/SECURITY.md#client-api-2100), [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#client-api-client_api), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md#items-opened-through-clients), [`docs/openapi/vault-client-v1.yaml`](../../docs/openapi/vault-client-v1.yaml)  
**Code inventory (traceability)**: [`../001-baseline/code-inventory.md`](../001-baseline/code-inventory.md)

---

## Summary

**Package**: `nowo-tech/vault-bundle` (2.10.0)

Eight routes at `/api/vault/v1`, off by default. No write.

---

## User Scenarios & Testing

### US-01 — Find an item (Priority: P1)

As a person with a desktop client, I list and search the items of the organization I work in.

**Acceptance**: `/vaults`, `/items`, `/items/{id}`, `/folders` and `/tags` give titles, names and rights, never a value.

### US-02 — Open a value (Priority: P1)

As a person, I show or copy one value after I proved recently that I am there.

**Acceptance**: `POST /items/{id}/reveal` with a check secret of the same person and session.

### US-03 — Limit a theft (Priority: P1)

As an administrator, I know that a stolen session cannot open the whole vault at once.

**Acceptance**: 20 different items an hour and 60 a day for a person, over all devices, exact with parallel requests.

### US-04 — Leave (Priority: P1)

As a person, I sign out, or lose access, and the next request is refused.

**Acceptance**: `POST /logout`; tokens, contexts, membership and grants are read again on every request.

---

## Requirements

- **FR-API-001** Off by default: no route, table, service or command without `client_api.principal_resolver`. A missing or
  wrong port, or `reveal` without `recent_check`, fails the build.
- **FR-API-002** Order: token, person, budget of the session, scope, context, access policy, feature, recent check, body,
  ids, access. Every step refuses on its own.
- **FR-API-003** Uniform answers: one 404 for an id that is unknown, trashed, of another context or not visible; one 403
  for every bad check secret. The exact reason goes to the host in `CLIENT_DENIED`.
- **FR-API-004** Context: the owner key of an item belongs to the context, or the item is another person's own, shared
  with the caller, and `mayOpenSharedFrom()` allows it. The same rule for lists, filters and ids. `vaultsIn()` is where the
  host says that the vault is closed in a context; the documented token source passes the context of the request (ZOK-M1).
- **FR-API-005** Recent check: bound to person and session, at most `recent_check_max_age` old, never extended by use,
  verified by the host and compared again by the vault. `VaultClientCheckSecret` makes and compares it.
- **FR-API-006** Reveal: one field, or every field that is not secret (`details`). Veto per field, kit limits, item limit,
  decryption, audit, answer: a failure of any step gives no value.
- **FR-API-007** Item limit: exact in the database, committed before the decryption, never given back, shared with
  `VaultClientItemsInterface::reveal()`. Budgets of requests per address (invalid tokens only) and per session in the cache.
- **FR-API-008** Answers: `no-store`, no CORS, no cookie, profiler off, error codes with a request id, names of fields and
  never a value. The OpenAPI file matches the routes and the answers (test).
- **FR-API-009** Personal data: the uses of a person are exported and erased, and purged after a day. An erasure waits for
  a request that is counting and takes its use too (ZOK-L4).
- **FR-API-010** Fixes for a network API: expiry of grants in the server's time zone (ZOF-I3), the private manager stays
  during a write unit (ZOF-v-L1), ids that are not UTF-8 are unknown ids (ZOF-v-I4), passwords stay out of traces and
  dumps (ZOF-v-I6).

- **FR-API-011** Pages: `page`, `pageSize` and `hasMore` count rows the person can see, for every reason a row can be
  refused. The ids are read once, at most 10,000 for a request (ZOK-L2), and
  the rows in blocks of 25, one in memory at a time (ZOL-L1).
- **FR-API-012** Sign-out: every valid token can end its session, also when the vault is closed and the application names
  nobody; that costs the budget of the address (ZOK-L3).
- **FR-API-013** What surrounds an answer (FR-API-008) follows the decoded path and the matched route, with any prefix
  (ZOK-L1).

## Success Criteria

- **SC-001**: every line of the table in SECURITY has a test.
- **SC-002**: thirty parallel first requests on MySQL, MariaDB and PostgreSQL count exactly twenty items.
- **SC-003**: a thousand mixed requests of two people in one process, without a kernel reset, never mix answers.
- **SC-004**: new code is 100% covered.

## Non-goals

- Writes (2.11.0), attachments and sharing (2.12.0), offline copies.
- Tokens, the approval of a device and the page of the check: the host's work.
