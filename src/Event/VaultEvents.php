<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Event;

/**
 * Event names dispatched by VaultBundle for listing and access checks.
 */
final class VaultEvents
{
    public const ITEM_LIST_QUERY = 'nowo_vault.item_list_query';

    public const ITEM_LIST_RESULT = 'nowo_vault.item_list_result';

    public const ITEM_ACCESS_CHECK = 'nowo_vault.item_access_check';

    /**
     * Fired to resolve view-only access for a user on a specific item.
     * Listeners call VaultItemReadOnlyEvent::markReadOnly() to enforce read-only mode.
     */
    public const ITEM_READ_ONLY_RESOLVE = 'nowo_vault.item_read_only_resolve';

    public const FOLDER_ACCESS_CHECK = 'nowo_vault.folder_access_check';

    /**
     * Fired when building the share UI for an item or folder.
     * Listeners add allowed users and teams (groups) via VaultGrantListQueryEvent::addGrantee().
     */
    public const GRANT_LIST_QUERY = 'nowo_vault.grant_list_query';

    /**
     * Fired before the default browser-extension login authenticator runs.
     * Listeners may call VaultBrowserExtensionAuthEvent::setResult() to handle auth.
     */
    public const BROWSER_EXTENSION_AUTH = 'nowo_vault.browser_extension_auth';

    /**
     * Fired after decrypted secret values of an item were returned to a user: a field revealed in the manage UI or a
     * login returned by the browser extension /logins lookup. {@see VaultItemRevealedEvent} carries ids, field names
     * and the channel only, never a value.
     */
    public const ITEM_REVEALED = 'nowo_vault.item_revealed';

    /**
     * Vetoable last check of VaultGrantService::grantAs() (1.16.0): {@see VaultGrantPolicyCheckEvent::deny()}.
     */
    public const GRANT_POLICY_CHECK = 'nowo_vault.grant_policy_check';

    /**
     * A grant was created (1.16.0, {@see VaultGrantChangeEvent}; after the flush).
     */
    public const GRANT_CREATED = 'nowo_vault.grant_created';

    /**
     * A grant got a new permission or expiry (1.16.0, {@see VaultGrantChangeEvent} with the previous values).
     */
    public const GRANT_UPDATED = 'nowo_vault.grant_updated';

    /**
     * A grant was revoked (1.16.0, {@see VaultGrantChangeEvent}, reason manual | erasure | resource_purged).
     */
    public const GRANT_REVOKED = 'nowo_vault.grant_revoked';

    /**
     * An expired grant was purged (1.16.0, {@see VaultGrantChangeEvent}, actor null). Access had already ended.
     */
    public const GRANT_EXPIRED = 'nowo_vault.grant_expired';

    /**
     * An item was created, updated, trashed, restored, purged or moved (1.16.0, {@see VaultItemChangeEvent}, ids only).
     */
    public const ITEM_CHANGED = 'nowo_vault.item_changed';

    /**
     * Vetoable access check of a scope catalogue (1.16.0, {@see VaultCatalogueAccessCheckEvent}).
     */
    public const CATALOGUE_ACCESS_CHECK = 'nowo_vault.catalogue_access_check';

    /**
     * Vetoable check before one field or the attachment leaves the vault (1.16.0, {@see VaultFieldRevealCheckEvent}).
     */
    public const ITEM_FIELD_REVEAL_CHECK = 'nowo_vault.item_field_reveal_check';

    /**
     * A field was copied to the clipboard (1.16.0, {@see VaultItemRevealedEvent}, purpose `copy`). A throwing
     * listener refuses the copy (503).
     */
    public const ITEM_COPIED = 'nowo_vault.item_copied';

    /**
     * An attachment was downloaded (1.16.0, {@see VaultItemRevealedEvent}, purpose `attachment`). A throwing listener
     * refuses the download (503).
     */
    public const ITEM_ATTACHMENT_DOWNLOADED = 'nowo_vault.item_attachment_downloaded';

    /**
     * A reveal, copy or download was refused by `reveal.rate_limit` (1.16.0, {@see VaultRevealThrottledEvent}).
     */
    public const REVEAL_THROTTLED = 'nowo_vault.reveal_throttled';

    /**
     * Vetoable access check of a scope health report (1.16.0, {@see VaultHealthAccessCheckEvent}).
     */
    public const HEALTH_ACCESS_CHECK = 'nowo_vault.health_access_check';

    /**
     * A health report was generated (1.16.0, {@see VaultHealthReportGeneratedEvent}, counts only).
     */
    public const HEALTH_REPORT_GENERATED = 'nowo_vault.health_report_generated';

    /**
     * A decrypted personal export passed every check and is about to stream (1.16.0, {@see VaultItemsExportedEvent};
     * a listener that throws refuses the export with 503).
     */
    public const ITEMS_EXPORTED = 'nowo_vault.items_exported';

    /**
     * The personal data of a user was erased (1.16.0, {@see VaultPersonalDataErasedEvent}, counts only).
     */
    public const PERSONAL_DATA_ERASED = 'nowo_vault.personal_data_erased';

    /**
     * A folder was created, renamed, trashed, restored or purged (1.19.0, {@see VaultFolderChangeEvent}, ids only).
     */
    public const FOLDER_CHANGED = 'nowo_vault.folder_changed';

    /**
     * A tag was created or deleted (1.19.0, {@see VaultTagChangeEvent}, ids only).
     */
    public const TAG_CHANGED = 'nowo_vault.tag_changed';

    /**
     * The SearchKit group `vault_items` is about to search: listeners name the scope vaults searched for the viewer
     * (1.21.0, {@see VaultSearchScopesEvent}; none without a listener; membership is checked for each named scope).
     */
    public const SEARCH_SCOPES = 'nowo_vault.search_scopes';

    /**
     * Before a new item is written (2.5.0, {@see VaultItemCreateCheckEvent}): deny to refuse it (e.g. a plan's item
     * limit). Default: allowed.
     */
    public const ITEM_CREATE_CHECK = 'nowo_vault.item_create_check';

    /**
     * After a browser extension token was revoked through the token port (2.5.0, {@see VaultExtensionTokenRevokedEvent}):
     * ids and dates only, never the token or its hash.
     */
    public const EXTENSION_TOKEN_REVOKED = 'nowo_vault.extension_token_revoked';

    /**
     * The client API refused a known person (2.10.0, {@see VaultClientDeniedEvent}).
     */
    public const CLIENT_DENIED = 'nowo_vault.client_denied';

    /**
     * A person asked for one item too many through API clients (2.10.0, {@see VaultClientLimitReachedEvent}).
     */
    public const CLIENT_LIMIT_REACHED = 'nowo_vault.client_limit_reached';

    /**
     * A client signed out (2.10.0, {@see VaultClientLoggedOutEvent}).
     */
    public const CLIENT_LOGGED_OUT = 'nowo_vault.client_logged_out';

    /**
     * A reveal, copy, details or attachment download passed every check and then failed (2.11.0,
     * {@see VaultRevealFailedEvent}): the value could not be decrypted, the audit failed or the client item limit could not
     * be counted. Nothing was given out.
     */
    public const REVEAL_FAILED = 'nowo_vault.reveal_failed';
}
