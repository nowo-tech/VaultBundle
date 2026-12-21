# Installation

## Table of contents

- [Requirements](#requirements)
- [Composer](#composer)
- [Symfony Flex recipe](#symfony-flex-recipe)
- [Encryption key](#encryption-key)
- [Doctrine schema](#doctrine-schema)
- [Security firewall](#security-firewall)
- [Assets](#assets)
- [Browser extension (optional)](#browser-extension-optional)
- [Client API (optional)](#client-api-optional)
- [Demo](#demo)
- [Twig Extra Bundle (REQ-TWIG-004)](#twig-extra-bundle-req-twig-004)

## Requirements

- **FormKitBundle** (`nowo-tech/form-kit-bundle` ^2.0) — dashboard/admin Symfony forms (`FormOptionsTrait`, profile `vault`). Register `NowoFormKitBundle` in `config/bundles.php` (Flex / demo). Optional host YAML: `config/packages/nowo_form_kit.yaml`.

- PHP 8.2+ with `ext-sodium`
- Symfony 7.4+ or 8.x
- Doctrine ORM 3.7+
- Doctrine Bundle 2.10+ (Symfony 7.x) or 3.0+ (Symfony 8.x)

On **PHP 8.4+** with Doctrine Bundle 2.x (Symfony 7.x), enable native lazy objects or install `symfony/var-exporter` so Doctrine ORM can build entity proxies. Symfony 8 + Doctrine Bundle 3 enables native lazy objects by default.

## Composer

```bash
composer require nowo-tech/vault-bundle
```

## Symfony Flex recipe

When using Flex, the recipe registers the bundle and copies:

- `config/packages/nowo_vault.yaml`
- `config/packages/security_nowo_vault.yaml` (`security.access_control` entries for `/tools/vault` and `/api/vault/extension`, REQ-SEC-004)
- `config/routes/nowo_vault.yaml`

It also adds `VAULT_ENCRYPTION_KEY` to `.env`. The recipe sources live in this repository under the legacy path
`.symfony/recipes/nowo-tech/vault-bundle/1.0.0/` (`manifest.json`, `post-install.txt` and the `config/` files above).

Manual install:

```php
// config/bundles.php
Nowo\VaultBundle\VaultBundle::class => ['all' => true],
```

```yaml
# config/routes/nowo_vault.yaml
nowo_vault:
    resource: .
    type: nowo_vault
```

## Encryption key

Generate a base64-encoded 32-byte libsodium key and set it in config or env:

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

```yaml
# config/packages/nowo_vault.yaml
nowo_vault:
    encryption_key: '%env(VAULT_ENCRYPTION_KEY)%'
```

## Doctrine schema

Configure `user_class` and `table_prefix`, then update schema:

```bash
php bin/console doctrine:schema:update --force
# or create a migration
```

Default tables: `{table_prefix}_items`, `{table_prefix}_folders`, `{table_prefix}_grants`, `{table_prefix}_tags`, `{table_prefix}_item_tag`, `{table_prefix}_settings` (e.g. `vault_items`). The settings table is created when `config_storage.enabled: true`.

Since 1.16.0 items, folders and tags have an owner that is either a user (`creator_id`) or a host scope (`owner_scope`), plus `created_by_id` (audit, `ON DELETE SET NULL`); items have `secret_changed_at` and `catalogue_hidden`; grants have `expires_at`. The reference DDL for MySQL, MariaDB and PostgreSQL, and the backfill to add to an upgrade migration, are in [UPGRADING.md](UPGRADING.md#schema).

## Security firewall

Manage routes require authentication:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/tools/vault, roles: ROLE_USER }
```

See [Configuration](CONFIGURATION.md) for `VaultAccessPolicyInterface` and [Access control events](examples/AccessControl.md) for team/grant/read-only integration via Symfony events.

## Assets

Install bundle public assets:

```bash
php bin/console assets:install
```

Templates load `asset('vault.js', 'nowo_vault')` — rebuild with `pnpm run build` in the bundle repo if you fork it.

## Browser extension (optional)

When `browser_extension.enabled: true`, apply schema/migrations for `{table_prefix}_extension_tokens` and schedule token cleanup:

```bash
php bin/console nowo:vault:extension-tokens:purge
```

See [Browser extension](BROWSER-EXTENSION.md) and [Configuration](CONFIGURATION.md#browser-extension).

## Client API (optional)

For native clients (2.10.0). Import its routes, keep the session firewall away from them, and create the migration for
its two tables:

```yaml
# config/routes/nowo_vault_client_api.yaml
nowo_vault_client_api:
    resource: .
    type: nowo_vault_client_api
```

```yaml
# config/packages/security.yaml
security:
    firewalls:
        vault_client_api:          # before your main firewall
            pattern: ^/api/vault/v1
            security: false        # the vault checks the bearer token itself
```

With a `prefix` on the import, change the pattern too. The answers keep their security headers and stay out of the
profiler.

Then follow [Client API](USAGE.md#client-api-2100) and the [configuration](CONFIGURATION.md#client-api-client_api).

## Demo

See [demo/README.md](../demo/README.md) and [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).

## Twig Extra Bundle (REQ-TWIG-004)

This package ships Twig templates. Host applications **must** install and enable Twig Extra:

```bash
composer require twig/extra-bundle twig/string-extra
```

Register `Twig\Extra\TwigExtraBundle\TwigExtraBundle` in `config/bundles.php` (Flex usually does this). Demos already include the same stack. The package `release-check` runs `make check-twig-extra` to guard this contract.
