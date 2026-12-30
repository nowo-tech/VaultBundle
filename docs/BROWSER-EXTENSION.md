# Browser extension

The VaultBundle ships a Chrome/Firefox extension under `extension/` that autofill login items from the vault by domain.

## Table of contents

- [Enable the API](#enable-the-api)
- [Authentication flow](#authentication-flow)
- [API endpoints](#api-endpoints)
  - [`/logins` response](#logins-response)
- [CORS](#cors)
- [Rate limiting](#rate-limiting)
- [Token maintenance](#token-maintenance)
- [Custom authentication](#custom-authentication)
- [Build and install](#build-and-install)
- [Security checklist](#security-checklist)

## Enable the API

```yaml
# config/packages/nowo_vault.yaml
nowo_vault:
    browser_extension:
        enabled: true
        user_provider: security.user.provider.concrete.app_user_provider
        # firewall: main   # whose user checker runs (default: "main" or the first secured firewall)
        token_ttl: 86400
        cors_allowed_origins: []   # any extension origin; list chrome-extension://<id> to pin yours
```

Expose the extension routes publicly in `security.yaml` (Bearer auth is enforced by the bundle, not Symfony session):

```yaml
security:
    access_control:
        - { path: ^/api/vault/extension, roles: PUBLIC_ACCESS }
```

Run Doctrine schema update so `{table_prefix}_extension_tokens` exists (included in demo migrations).

## Authentication flow

1. Extension POSTs `{ "username", "password" }` to `/api/vault/extension/login`.
2. On success, the API returns `{ "token", "expiresAt" }` (opaque Bearer token).
3. Subsequent requests send `Authorization: Bearer <token>`.
4. POST `/api/vault/extension/logout` revokes the token.

Session CSRF tokens **do not** apply to this API. Protect login with `browser_extension.login_rate_limit` (enabled by default).

## API endpoints

| Method | Path | Auth | Description |
|--------|------|------|-------------|
| POST | `/api/vault/extension/login` | Public | Issue Bearer token |
| GET | `/api/vault/extension/me` | Bearer | Current user id |
| GET | `/api/vault/extension/logins?domain=` | Bearer | Login items matching domain |
| POST | `/api/vault/extension/logout` | Bearer | Revoke token |

Routes and paths are configurable under `nowo_vault.browser_extension.routes`.

### `/logins` response

```json
{
  "domain": "mail.example",
  "logins": [
    {"id": "<uuid>", "title": "Mail", "username": "ops", "password": "…", "websites": ["https://mail.example"], "matchScore": 100},
    {"id": "<uuid>", "title": "Shared", "username": "ops", "password": "", "websites": ["https://mail.example"], "matchScore": 90, "passwordWithheld": true}
  ]
}
```

Since 1.16.0 every returned password passes the host's `ITEM_FIELD_REVEAL_CHECK` (channel `extension`, purpose
`autofill`). A vetoed password is sent as `""` with `"passwordWithheld": true` (the key is absent otherwise): clients
should show the entry as "password withheld" and not fill an empty password. Each returned login dispatches
`ITEM_REVEALED` (purpose `autofill`, with the owner key); the field list omits `password` when it was withheld.

## CORS

By default (`cors_allowed_origins: []`), any `chrome-extension://` and `moz-extension://` origin receives CORS headers. When the list is not empty, only the listed origins do (add your extension's `chrome-extension://<id>` / `moz-extension://<uuid>`).

The default login authenticator runs the firewall user checker (`security.user_checker.<firewall>` for `browser_extension.firewall`, auto-detected by default; `browser_extension.user_checker` overrides it): `checkPreAuth` before the password, `checkPostAuth` after. Disabled, locked, or expired accounts are rejected with the generic `Invalid credentials.` message. For local development you may set `['*']` — never use wildcard in production.

## Rate limiting

Failed login attempts are counted per client IP + username in the configured Symfony cache pool. After `max_attempts` failures within `interval_seconds`, the API returns HTTP 429.

## Token maintenance

Expired tokens are ignored at lookup but remain in the database until purged:

```bash
php bin/console nowo:vault:extension-tokens:purge
```

Schedule via cron (see [Configuration — Purging expired tokens](CONFIGURATION.md#purging-expired-tokens)).

Demo shortcuts:

```bash
make -C demo/symfony8 vault-purge-tokens
VAULT_OLD_KEY='...' make -C demo/symfony8 vault-reencrypt-dry-run
```

## Custom authentication

Implement `VaultBrowserExtensionAuthenticatorInterface` or listen to `VaultEvents::BROWSER_EXTENSION_AUTH` to integrate SSO, LDAP, or MFA. Set `browser_extension.authenticator` to your service id.

## Build and install

See `extension/README.md` and `extension/chrome/README.md` for building, loading unpacked extensions, and syncing static assets (`make extension-sync` from the bundle root).

## Security checklist

- [ ] `cors_allowed_origins` restricted (no `*` in production)
- [ ] HTTPS only
- [ ] `login_rate_limit` enabled with sensible thresholds
- [ ] Cron job for `nowo:vault:extension-tokens:purge`
- [ ] Short `token_ttl` if your threat model requires it

See also [Security](SECURITY.md).
