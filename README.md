# Vault Bundle

[![CI](https://github.com/nowo-tech/VaultBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/VaultBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/vault-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/vault-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/vault-bundle.svg)](https://packagist.org/packages/nowo-tech/vault-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/VaultBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/VaultBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Give it a **star** on [GitHub](https://github.com/nowo-tech/VaultBundle) so more developers can find it.

Symfony bundle for a **password and secrets vault**: logins, secure notes, credit cards, contacts, identity documents, folders, sharing, trash, read-only events, and a built-in password generator.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, including kernel reset false (`FRANKENPHP_RESET_KERNEL=false`) and hosts where the services resetter does not run (no `services_resetter`, long-running commands, `messenger:consume --no-reset`): it clears its own per-request state at every request boundary ([worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)).

| Vault home | Items list | Password generator |
| --- | --- | --- |
| ![Vault home: My items, Shared items and Trash sections, item-type shortcuts and the password generator card (UiKit dashboard scaffold)](docs/images/demo/vault-home.webp) | ![Vault items list: item-type create actions, folders panel, search, table with view, share, edit and trash row actions (UiKit list scaffold)](docs/images/demo/vault-items.webp) | ![Password generator dialog: generated password, strength, length, mode and character classes (UiKit dialog)](docs/images/demo/vault-generator.webp) |

## Features

- Item types: login, secure note, credit card, contact, ID card, driver's license, passport, document
- Folders with share and trash; item soft-delete with restore/purge
- **Tags** — label items, filter and search by tag
- `VaultGrant` for users and teams (read / write / admin) + share UI
- `VaultTeamMembershipProviderInterface` for team-based grants
- **Scope vaults** — items, folders and tags owned by a project or organization of the host (`VaultScopeAccessProviderInterface`, membership checked on every request)
- **Catalogue** — metadata-only list of a scope's items (no payload loaded) so members can request access; filters by title, type, tag and creator
- **On-demand reveal** — Show / Copy per secret field and attachment download, audited and rate limited; no secret in the page
- **Temporary grants** — `grantAs()` with an expiry enforced on every read, `nowo:vault:grants:purge-expired`, grant audit events
- **Password health** — weak, reused, old and (optionally) breached passwords per scope, computed on demand without storing fingerprints; password policies enforced on save
- **Personal data** — GDPR exporter (metadata only) and ordered eraser, one export section per erasure step, registered automatically in **UserKit**'s erasure and export when it is installed; **decrypted personal export** behind a fresh, single-use re-authentication (host hook), streamed without temp files
- **Item limits** — `ITEM_CREATE_CHECK` before every new item (plan limits), with a race-safe item count
- **Browser extension** — REST API + Chrome/Firefox autofill (optional); per-user token list and revoke port for an account security page
- **Runtime config** — optional DB-backed settings with admin UI
- **Key rotation** — `nowo:vault:reencrypt`; **`nowo:vault:extension-tokens:purge`** for expired browser-extension tokens
- Events: list query/result, access check, read-only resolve, extension auth
- Server-side libsodium payload encryption; CSRF on manage POST actions
- Manage UI on the **UiKit page contract** (dashboard, list, form and settings scaffolds; one host theme for every Nowo bundle; confirm and generator `<dialog>`s, no inline JS) — see [docs/TEMPLATES.md](docs/TEMPLATES.md)
- Document attachments (encrypted in payload)

## Installation

```bash
composer require nowo-tech/vault-bundle
```

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

```yaml
# config/packages/nowo_vault.yaml
nowo_vault:
    user_class: App\Entity\User
    encryption_key: '%env(VAULT_ENCRYPTION_KEY)%'
```

See [Installation](docs/INSTALLATION.md).

## Demo

```bash
make -C demo/symfony8 up
# Demo started at: http://localhost:8023  →  /tools/vault (auto-login)
```

The screenshot at the top of this README comes from this demo (fixture data only); refresh it with `make -C demo/symfony8 demo-screenshots` (`make -C demo/symfony8 test-e2e` runs the Playwright happy path).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md): [Standard Symfony host](docs/USAGE.md#standard-symfony-host) and [DDD / hexagonal host](docs/USAGE.md#ddd--hexagonal-host) (framework-free ports, id mapping, XML mapping, private entity manager)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release process](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Concurrency](docs/CONCURRENCY.md): conflict answers (409 + `CONFLICT_001` / `CONFLICT_002`), one transaction per page action, stale item edits, residual risks
- [Templates (UiKit page contract)](docs/TEMPLATES.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Browser extension](docs/BROWSER-EXTENSION.md)
- [Client API](docs/USAGE.md#client-api-2100) for native clients ([OpenAPI](docs/openapi/vault-client-v1.yaml)): read and open items with a bearer token, off by default
- [Encryption key rotation](docs/ENCRYPTION-KEY-ROTATION.md)
- [Access control & read-only events](docs/examples/AccessControl.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)

## Tests and coverage

- **PHP: 100%** (10312/10312 lines, 1667/1667 methods, 264/264 classes of `src/`, PHPUnit unit + integration + kernel E2E suites; only `src/Resources` — Twig, translations, config, built assets — is outside the measure). Gate: `make test-coverage-100` / CI fail below 100%.
- **TS/JS: 99.48%** lines (580/583; 95.55% branches) over every TypeScript source of `src/Resources/assets/src` and `extension/src` (Vitest + jsdom). Gate: thresholds in `vitest.config.ts` (lines 98%), enforced by `pnpm run test:coverage` locally and in CI.
- **Python:** N/A (no Python code).

```bash
make test              # PHPUnit
make test-coverage     # PHP coverage report (text + clover + HTML)
make test-coverage-100 # Same, failing below 100% lines
make test-ts           # Vitest with coverage thresholds
make release-check     # Full pre-release QA
```

## License

MIT — see [LICENSE](LICENSE).
