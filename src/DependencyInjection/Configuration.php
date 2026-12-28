<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\DependencyInjection;

use DateInterval;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\VaultBundle\Database\DatabaseDriver;
use Nowo\VaultBundle\Doctrine\VaultUserMapping;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Ui\VaultPages;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Throwable;

use function array_column;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function count;
use function implode;
use function in_array;
use function is_bool;
use function is_string;
use function preg_match;
use function sprintf;
use function strtolower;

/**
 * Configuration tree for VaultBundle.
 */
final class Configuration implements ConfigurationInterface
{
    public const ALIAS = 'nowo_vault';

    /**
     * Root keys removed in 2.0 (deprecated since 1.15, REQ-UI-003) and what replaces each one.
     *
     * @var array<string, string>
     */
    public const REMOVED_ROOT_KEYS = [
        'route_prefix'  => 'set nowo_vault.web_ui.path_prefix',
        'templates'     => 'set nowo_vault.web_ui.layout_template (null = nowo_ui_kit.layouts.admin) and nowo_vault.web_ui.templates.<page> (templates.index is web_ui.templates.home)',
        'css_framework' => 'set nowo_ui_kit.css_framework (and nowo_ui_kit.icon_set); the nowo_vault_css_framework Twig global was removed too',
    ];

    /**
     * Builds the `nowo_vault` configuration tree.
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        $root        = $treeBuilder->getRootNode();

        $root
            ->beforeNormalization()
                ->ifArray()
                ->then(static fn (array $v): array => self::refuseRemovedKeys($v))
            ->end();
        $this->addUserClassToPaginationSections($root);
        $this->addMaxAttachmentBytesToDashboardRouteSections($root);
        $this->addSecurityToScopesSections($root);
        $this->addGrantsToCatalogueSections($root);
        $this->addRevealSection($root);
        $this->addHealthSection($root);
        $this->addExportSection($root);
        $this->addRoutesSection($root);
        $this->addBrowserExtensionSection($root);
        $this->addFirewallSection($root);
        $this->addClientApiSection($root);

        return $treeBuilder;
    }

    /**
     * Adds the `user_class` to `pagination` settings.
     */
    private function addUserClassToPaginationSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->scalarNode('user_class')
                    ->info('FQCN of the application user entity (must implement UserInterface and expose getId()).')
                    ->isRequired()
                    ->cannotBeEmpty()
                    ->example('App\\Entity\\User')
                ->end()
                ->arrayNode('accepted_user_classes')
                    ->info('Security-user classes other than user_class that map to a vault user by getId() (a security user that is no Doctrine entity, a wrapper or a read model carrying the user_class id). Empty (default): only user_class instances own and list vault rows; users of another identity domain fail closed (1.17.0).')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->enumNode('user_mapping')
                    ->info('How vault rows store the host user: "relation" (default, Doctrine relations to user_class) or "id" (the user id in a string column, no relation and no foreign key; user_class need not be a Doctrine entity in the vault entity manager) (1.17.0).')
                    ->values(VaultUserMapping::values())
                    ->defaultValue(VaultUserMapping::RELATION)
                ->end()
                ->scalarNode('table_prefix')
                    ->info('Prefix for vault tables (items, folders, grants).')
                    ->defaultValue('vault_')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('encryption_key')
                    ->info('Base64-encoded 32-byte libsodium key for server-side payload encryption.')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('web_ui')
                    ->info('Manage Web UI (REQ-UI-003 canonical keys).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Register the manage UI routes (items, sharing, trash, runtime config). False keeps only the browser-extension API.')
                            ->defaultTrue()
                        ->end()
                        ->scalarNode('path_prefix')
                            ->info('Prefix prepended to every vault route path (manage UI and browser-extension API), e.g. /admin.')
                            ->defaultValue('')
                        ->end()
                        ->scalarNode('layout_template')
                            ->info('Layout the manage pages extend. Null (default) = nowo_ui_kit.layouts.admin. It must render the UiKit canonical blocks (since 2.0 a 1.x layout without them fails the page; the bridge was removed).')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('destructive_actions_in_menu')
                            ->info('1.18.0: draw "Move to trash" of the item rows as the last (danger) item of a kebab menu, with the same confirmation, instead of an inline danger button. False (default) keeps the inline button.')
                            ->defaultFalse()
                        ->end()
                        ->enumNode('header_actions')
                            ->info('2.2: where the create actions of the items lists go. "buttons" (default): one "+ type" button per item type in the page header. "page_actions": one "New item" entry (UiKit View\\Action in the page-actions menu, UiKit split header) that opens a dialog with the item type chooser; the host compact header reads the same PageHeader actions. Needs UiKit 2.21+.')
                            ->values([VaultPages::HEADER_ACTIONS_BUTTONS, VaultPages::HEADER_ACTIONS_PAGE_ACTIONS])
                            ->defaultValue(VaultPages::HEADER_ACTIONS_BUTTONS)
                        ->end()
                        ->scalarNode('host_note_template')
                            ->info('1.18.0: Twig template included under the page header of the vault home and the items list (e.g. a link to another tool), inside the vault_host_note block. Null (default) = nothing.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('scope_context_template')
                            ->info('2.7: Twig template rendered above the scope pages (scope list, new scope item, catalogue, health) with `scope` and `page`, inside the vault_scope_context block (e.g. the owner project\'s header and tabs). Null (default) = nothing.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('scope_page_header')
                            ->info('2.7: false hides the UiKit page header of the scope pages when the host draws its own (scope_context_template); the header actions stay in page.header.actions for the host\'s page-actions menu and their dialogs stay on the page. True (default) keeps the header.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('scope_list_toolbar')
                            ->info('2.7: one toolbar card on the scope list: folder chips (only when there are folders), the search and the tag chips, instead of the Folders / Tags cards and a separate filter card; "Add folder" becomes a header action opening a dialog with the folder form, and no toolbar is drawn while the list is empty and unfiltered. False (default) keeps the 2.6 cards.')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('share_secret_route')
                            ->info('2.7: name of a host route (no parameters) for a "Share secret" header action of the scope list (e.g. the host\'s one-time secret page). Shown to members who may create items. Null (default) = no action.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('empty_note_template')
                            ->info('2.7: Twig template rendered right under the empty state of the scope list (with `scope` and `page`), e.g. a host hint. Null (default) = nothing.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('item_form_dialog')
                            ->info('2.12.0: the item form in a UiKit remote dialog. `true` / `false` are a shorthand for {enabled: …}. Off by default: the markup is unchanged. The fragment answers of the item routes do not depend on it (only a client that sends the dialog header gets them).')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(static fn (mixed $v): bool => is_bool($v))
                                ->then(static fn (bool $v): array => ['enabled' => $v])
                            ->end()
                            ->children()
                                ->booleanNode('enabled')
                                    ->info('New-item links (every type: header buttons, type chooser, home) and the rows\' Edit open the item form in a remote dialog; the link stays, so a modified click or no JavaScript opens the page.')
                                    ->defaultFalse()
                                ->end()
                                ->booleanNode('view')
                                    ->info('The rows\' View (and the health page\'s View) open the read-only item in the dialog too (Close only). Requires enabled.')
                                    ->defaultFalse()
                                ->end()
                                ->enumNode('size')
                                    ->info('Size of the dialog shell (UiKit remote_form_dialog `size`).')
                                    ->values(VaultPages::ITEM_DIALOG_SIZES)
                                    ->defaultValue('lg')
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => $v['view'] && !$v['enabled'])
                                ->thenInvalid('nowo_vault.web_ui.item_form_dialog.view requires item_form_dialog.enabled: true.')
                            ->end()
                        ->end()
                        ->arrayNode('templates')
                            ->info('Per-page template overrides (page id => template): home, items, item_form, item_form_dialog (2.12.0, the dialog fragment), trash, shared, share, runtime_config, scope_items, catalogue, health, export. Extend @!NowoVaultBundle/... and override a data block.')
                            ->useAttributeAsKey('page')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => array_diff(array_keys($v), array_keys(VaultPages::TEMPLATES)) !== [])
                                ->then(static function (array $v): never {
                                    throw new InvalidConfigurationException(sprintf('Unknown web_ui.templates page(s) "%s"; known: %s.', implode('", "', array_diff(array_keys($v), array_keys(VaultPages::TEMPLATES))), implode(', ', array_keys(VaultPages::TEMPLATES))));
                                })
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('config_storage')
                    ->info('Optional database-backed runtime configuration with Symfony cache.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('When true, creates/uses {table_prefix}_settings and merges DB values over YAML defaults.')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('cache_pool')
                            ->info('Symfony cache pool service id used for merged runtime config.')
                            ->defaultValue('cache.app')
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('pagination')
                    ->info('Page size of the manage lists (items, shared, trash) — REQ-PERF-001.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('per_page')
                            ->info('Items shown per page on the items / shared / trash lists (?page=N). Search results stay capped at 50.')
                            ->defaultValue(50)
                            ->min(1)
                            ->max(1000)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `max_attachment_bytes` to `dashboard_route` settings.
     */
    private function addMaxAttachmentBytesToDashboardRouteSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->integerNode('max_attachment_bytes')
                    ->info('Maximum document attachment size in bytes (stored encrypted in item payload).')
                    ->defaultValue(512_000)
                    ->min(0)
                ->end()
                ->arrayNode('password_field')
                    ->info('Login password field options when nowo-tech/password-strength-bundle is installed.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('level')
                            ->defaultValue('medium')
                        ->end()
                        ->enumNode('generator_mode')
                            ->values(['off', 'input', 'modal'])
                            ->defaultValue('input')
                        ->end()
                        ->booleanNode('use_password_toggle')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('team_membership_resolver')
                    ->info('Service id implementing VaultTeamMembershipProviderInterface. Null uses no teams.')
                    ->defaultNull()
                ->end()
                ->arrayNode('database')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('driver')
                            ->values(DatabaseDriver::drivers())
                            ->defaultValue(DatabaseDriver::DOCTRINE_ORM)
                        ->end()
                        ->enumNode('platform')
                            ->info('postgresql is the supported runtime platform. mongodb is reserved for a future ODM driver (not implemented yet).')
                            ->values(DatabaseDriver::platforms())
                            ->defaultValue(DatabaseDriver::PLATFORM_POSTGRESQL)
                        ->end()
                        ->scalarNode('entity_manager')
                            ->info('Doctrine entity manager that maps the vault entities (the source of the private entity manager since 1.19.0: its connection, mapping and event manager).')
                            ->defaultValue('default')
                        ->end()
                        ->booleanNode('private_entity_manager')
                            ->info('Has no effect since 2.0: the vault always reads and writes its rows through its own private entity manager on the connection of database.entity_manager, so a vault write never flushes, clears or resets an application manager (REQ-ARCH-001 rule 6). true is accepted (deprecated, removed in 3.0); false fails the build.')
                            ->defaultTrue()
                            ->setDeprecated('nowo-tech/vault-bundle', '2.0', 'The option has no effect since 2.0 (the private manager is the only mode); remove it.')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value === false)
                                ->thenInvalid('nowo_vault.database.private_entity_manager: false was removed in 2.0: the vault always reads and writes its rows through its private entity manager (your pending changes are no longer flushed by the vault). Remove the option, load vault rows through the vault repositories or by id, and see UPGRADING.md "To 2.0.0".')
                            ->end()
                        ->end()
                        ->enumNode('mapping_type')
                            ->info('1.19.0: attribute (default) or xml (src/Resources/config/doctrine/*.orm.xml: the same tables, columns, indexes and constraints). Used when register_mapping is true.')
                            ->values(['attribute', 'xml'])
                            ->defaultValue('attribute')
                        ->end()
                        ->booleanNode('register_mapping')
                            ->info('1.19.0: true (default) = the bundle maps its entities on the default entity manager. false = the application maps Nowo\\VaultBundle\\Entity itself (e.g. on a dedicated manager, from the shipped XML).')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('conditional_mapping')
                            ->info('1.18.0: map {table_prefix}_settings only with config_storage.enabled and {table_prefix}_extension_tokens only with browser_extension.enabled; the tables of a disabled feature are hidden from the schema tools (never created, never dropped). False (default) maps every table, as before.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('conflict_response')
                    ->info('1.20 (REQ-RUNTIME-003): answer of a lock conflict (deadlock, lock wait timeout, serialization failure) on the vault\'s routes. Unset: nowo-tech/transaction-doctrine\'s conflict_response when that bundle is registered, else 409 with Retry-After 1.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('status')
                            ->info('409 (default, CONFLICT_001 / CONFLICT_002) or 503. Null: follow transaction-doctrine, else 409.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value !== null && !in_array($value, ConflictResponsePolicy::STATUSES, true))
                                ->thenInvalid('nowo_vault.conflict_response.status must be 409 or 503, got %s.')
                            ->end()
                        ->end()
                        ->integerNode('retry_after')
                            ->info('Retry-After seconds of a CONFLICT_001 answer. Null: follow transaction-doctrine, else 1.')
                            ->defaultNull()
                            ->min(0)
                        ->end()
                        ->enumNode('commit_tracking')
                            ->values(['bundle', 'all', 'off'])
                            ->defaultValue('bundle')
                            ->info('Commits counted for CONFLICT_002 when nowo-tech/transaction-doctrine\'s commit_detection is off: bundle (default, the connection of database.entity_manager and of every other manager mapping the vault entities), all (every Doctrine connection) or off (no middleware; only the failure itself and transaction-doctrine\'s request mark decide). With commit_detection on, transaction-doctrine\'s ledger is reused and the vault adds no middleware.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('events')
                    ->info('2.1.0 (REQ-ARCH-001 rule 7): timing of the change events (ITEM_CHANGED, FOLDER_CHANGED, TAG_CHANGED, GRANT_*).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('after_host_commit')
                            ->info('Opt-in (default false: the 2.0 timing, the events leave when the vault\'s write unit ends). True: inside a transaction your code opened on the vault\'s connection, they wait for its outermost commit, are dropped on rollback and are dispatched at the next idle point (doctrine/dbal 4 only). The default becomes true in 3.0.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('personal_data')
                    ->info('2.5.0: GDPR erasure and export of the vault rows through nowo-tech/user-kit-bundle (the "vault" eraser and export section).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('user_kit')
                            ->info('Register the UserKit eraser and export provider when UserKit is installed (default true: automatic). Set false when your application already calls VaultPersonalDataEraserInterface / VaultPersonalDataExporterInterface itself. Without UserKit nothing is registered.')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('batch_size')
                            ->info('Rows per statement of the UserKit erasure (the ids of one IN list).')
                            ->defaultValue(500)
                            ->min(1)
                            ->max(5000)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('sharing')
                    ->info('1.18.0: the share UI (Share actions, share and revoke pages). Off: no share action is shown and the share / revoke routes are not registered (404). Grants created through VaultGrantService keep working.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                    ->end()
                ->end()
                ->scalarNode('dashboard_route')
                    ->defaultNull()
                ->end()
            ->end();
    }

    /**
     * Adds the `security` to `scopes` settings.
     */
    private function addSecurityToScopesSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('security')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('access_checker')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('admin_roles')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_ADMIN'])
                        ->end()
                        ->arrayNode('access_roles')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_USER'])
                        ->end()
                        ->arrayNode('create_roles')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_USER'])
                        ->end()
                        ->arrayNode('list_roles')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_USER'])
                        ->end()
                        ->arrayNode('delete_roles')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_USER'])
                        ->end()
                        ->booleanNode('allow_unauthenticated')
                            ->defaultFalse()
                        ->end()
                        ->enumNode('deny_status')
                            ->info('HTTP status when the user may not act on an item or folder (items, folders, grants, attachments, field reveal): 403, or 404 to hide that the resource exists.')
                            ->values([403, 404])
                            ->defaultValue(403)
                        ->end()
                        ->booleanNode('allow_unlisted_grantees')
                            ->info('UNSAFE, restores the pre-1.15.2 behaviour: when no GRANT_LIST_QUERY listener lists grantees, any user or team id typed in the share form is accepted (cross-user / cross-tenant sharing). Keep false and add a listener instead.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('secret_access_rate_limit')
                            ->info('Per-user limit on requests that return decrypted secrets: the field reveal endpoint and the browser extension /logins lookup (cache-backed, fixed window).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->integerNode('max_requests')->defaultValue(60)->min(1)->end()
                                ->integerNode('window_seconds')->defaultValue(60)->min(1)->end()
                                ->scalarNode('cache_pool')->defaultValue('cache.app')->cannotBeEmpty()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('scopes')
                    ->info('Scope-owned vaults (1.16.0): items, folders and tags owned by a host scope (project, organization) instead of a user.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Register the scope routes and allow scope rows. Requires access_resolver.')
                            ->defaultFalse()
                        ->end()
                        ->scalarNode('access_resolver')
                            ->info('Service id implementing VaultScopeAccessProviderInterface (who belongs to a scope, with which baseline permission). Required when enabled.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('routes')
                            ->info('2.7: host mounts of the scope pages, e.g. {prefix: "/projects/{id}/vault", name_prefix: project_vault, resolver: App\\Vault\\ProjectScopeRoutes}. Each mount registers <name_prefix>_items, _item_new, _folder_create, _catalogue and _health under <prefix> (the import prefix applies, web_ui.path_prefix does not); the resolver (VaultScopeRouteResolverInterface) maps the route parameters to a scope key and back, and the bundle generates every scope URL (links, forms, pagers, redirects) through it. The /scopes/{scope} routes stay as the fallback.')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('prefix')->isRequired()->cannotBeEmpty()
                                        ->validate()
                                            ->ifTrue(static fn (string $v): bool => preg_match('#^(/[^/{}]+|/\{[A-Za-z][A-Za-z0-9_]*\})+$#', $v) !== 1 || preg_match('#\{(scope|type|itemId)\}#', $v) === 1)
                                            ->thenInvalid('scopes.routes.*.prefix must be an absolute path without a trailing slash whose placeholders are whole segments ({name}, starting with a letter: {_controller} and the like are routing attributes), and must not use {scope}, {type} or {itemId}; got %s.')
                                        ->end()
                                    ->end()
                                    ->scalarNode('name_prefix')->isRequired()->cannotBeEmpty()
                                        ->validate()
                                            ->ifTrue(static fn (string $v): bool => preg_match('/^[A-Za-z][A-Za-z0-9_.]*$/', $v) !== 1)
                                            ->thenInvalid('scopes.routes.*.name_prefix must match [A-Za-z][A-Za-z0-9_.]*; got %s.')
                                        ->end()
                                    ->end()
                                    ->scalarNode('resolver')->info('Service id implementing VaultScopeRouteResolverInterface.')->isRequired()->cannotBeEmpty()->end()
                                    ->arrayNode('requirements')
                                        ->info('Requirements of the prefix placeholders, e.g. {id: "\\d+"}.')
                                        ->useAttributeAsKey('name')
                                        ->normalizeKeys(false)
                                        ->scalarPrototype()->cannotBeEmpty()->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => count(array_unique(array_column($v, 'name_prefix'))) !== count($v))
                                ->thenInvalid('scopes.routes: every mount needs its own name_prefix.')
                            ->end()
                        ->end()
                        ->booleanNode('fallback_redirect')
                            ->info('2.7: with scopes.routes, a GET of a /scopes/{scope} page whose scope a mount serves answers 301 to the mounted URL (query string kept), after the membership check. False (default) serves both.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `grants` to `catalogue` settings.
     */
    private function addGrantsToCatalogueSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('grants')
                    ->info('Sharing grants (1.16.0).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('temporary')
                            ->info('Temporary grants (VaultGrantService::grantAs() with an expiresAt). Access ends at expiresAt on every read; nowo:vault:grants:purge-expired deletes the rows and emits GRANT_EXPIRED.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('min_ttl')
                                    ->info('Shortest accepted lifetime (ISO 8601 duration).')
                                    ->defaultValue('PT5M')
                                    ->validate()->ifTrue(static fn (mixed $v): bool => !self::isDuration($v))->thenInvalid('grants.temporary.min_ttl must be an ISO 8601 duration such as PT5M.')->end()
                                ->end()
                                ->scalarNode('max_ttl')
                                    ->info('Longest accepted lifetime (ISO 8601 duration).')
                                    ->defaultValue('P30D')
                                    ->validate()->ifTrue(static fn (mixed $v): bool => !self::isDuration($v))->thenInvalid('grants.temporary.max_ttl must be an ISO 8601 duration such as P30D.')->end()
                                ->end()
                                ->enumNode('max_permission')
                                    ->info('Highest permission of a temporary grant. admin is refused: it includes Share, so a temporary grantee could mint grants that outlive its own.')
                                    ->values(['read', 'write'])
                                    ->defaultValue('read')
                                ->end()
                                ->booleanNode('ui')
                                    ->info('Offer an expiry choice (1 hour, 1 day, 1 week, custom up to max_ttl) in the share form.')
                                    ->defaultFalse()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('search_kit')
                    ->info('SearchKit group "vault_items" (1.21.0): item names the viewer may open, in the header search. Off by default (opt-in); registered only with search_kit.enabled: true and nowo-tech/search-kit-bundle >= 1.9 (PHP >= 8.3) installed. Only the name is searched and shown; the group is sensitive (off while SearchKit keeps recents in the browser without revalidation). Switch it off or reorder it with nowo_search_kit.groups.vault_items too.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('Opt-in: true registers the SearchKit group of this bundle.')->defaultFalse()->end()
                        ->integerNode('priority')->info('Tag priority of the group among the SearchKit providers.')->defaultValue(0)->end()
                        ->integerNode('max_candidates')->info('Items read and access-checked per search (bounds the checks, the visible total and the deepest results page).')->defaultValue(100)->min(1)->max(1000)->end()
                    ->end()
                ->end()
                ->arrayNode('catalogue')
                    ->info('Metadata-only catalogue of a scope (1.16.0): id, title, type, scope tags and the date of the last change of every non-hidden item, for members with VaultScopeAccess::$catalogue. Needs scopes.enabled.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('per_page')->defaultValue(50)->min(1)->max(500)->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `client_api` settings (2.10.0).
     */
    private function addClientApiSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('client_api')
                    ->info('API for native clients with a bearer token (2.10.0): reading and revealing, at /api/vault/v1. Off until principal_resolver is set; then two tables are part of the schema.')
                    ->addDefaultsIfNotSet()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => $v['principal_resolver'] !== null && $v['context_policy'] === null)
                        ->thenInvalid('client_api.principal_resolver needs client_api.context_policy: without it no vault belongs to a context.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => $v['principal_resolver'] === null && ($v['context_policy'] !== null || $v['recent_check'] !== null || $v['token_revoker'] !== null || $v['reveal'] || $v['secret_access_rate_limit']['enabled']))
                        ->thenInvalid('client_api needs principal_resolver: without it the API is off and the other options do nothing.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => $v['reveal'] && $v['recent_check'] === null)
                        ->thenInvalid('client_api.reveal needs client_api.recent_check: a bearer token alone never opens a value.')
                    ->end()
                    ->children()
                        ->scalarNode('principal_resolver')
                            ->info('Service implementing VaultClientPrincipalResolverInterface. Null (default): no route, no service, no table.')
                            ->defaultNull()
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('context_policy')
                            ->info('Service implementing VaultClientContextPolicyInterface: which vaults belong to a context. Required with principal_resolver.')
                            ->defaultNull()
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('context_header')
                            ->info('Request header with the context key.')
                            ->defaultValue('X-Vault-Context')
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/D', $v) !== 1 || in_array(strtolower($v), ['authorization', 'x-vault-check', 'x-request-id', 'cookie', 'host', 'content-type'], true))
                                ->thenInvalid('client_api.context_header must be a header name of its own.')
                            ->end()
                        ->end()
                        ->scalarNode('token_revoker')
                            ->info('Service implementing VaultClientTokenRevokerInterface: ends the session on POST /logout. Null: the token lives until it expires, and /me says so.')
                            ->defaultNull()
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('recent_check')
                            ->info('Service implementing VaultClientRecentCheckInterface: finds the proof behind a check secret. Required by reveal.')
                            ->defaultNull()
                            ->cannotBeEmpty()
                        ->end()
                        ->integerNode('recent_check_max_age')
                            ->info('Seconds a proof is good for.')
                            ->defaultValue(600)->min(60)->max(1800)
                        ->end()
                        ->booleanNode('reveal')
                            ->info('Whether clients can open values. Setting it to true also states that the application audits reveals.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('item_limits')
                            ->info('Different items one person can open through clients, over all devices. Exact, kept in the database; they can be changed but not turned off.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('read')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->integerNode('hour')->defaultValue(20)->min(1)->max(10_000)->end()
                                        ->integerNode('day')->defaultValue(60)->min(1)->max(10_000)->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('secret_access_rate_limit')
                            ->info('2.11.0: requests of API clients that open values, per person over all devices, in a budget of their own: with it on they no longer spend security.secret_access_rate_limit nor reveal.rate_limit, so a busy client never blocks the web pages. Exact, kept in the database with the item limit. Off: client requests share the web budget, as in 2.10.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultFalse()->end()
                                ->integerNode('max_requests')->defaultValue(60)->min(1)->max(10_000)->end()
                                ->integerNode('window_seconds')->defaultValue(60)->min(1)->max(3600)->end()
                            ->end()
                        ->end()
                        ->arrayNode('budgets')
                            ->info('Requests per minute (best effort, in a cache pool that all workers share).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('invalid_token')->info('Requests without a valid token, per address.')->defaultValue(60)->min(1)->end()
                                ->integerNode('token')->info('Requests per session.')->defaultValue(120)->min(1)->end()
                                ->scalarNode('cache_pool')->defaultValue('cache.app')->cannotBeEmpty()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `reveal` section.
     */
    private function addRevealSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('reveal')
                    ->info('On-demand reveal of secret fields (1.16.0 additions on top of the 1.15.2 item_reveal route).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('auto_hide_seconds')
                            ->info('Seconds a revealed value stays in its input before vault.js clears it again (0 = until Hide).')
                            ->defaultValue(30)
                            ->min(0)
                        ->end()
                        ->arrayNode('revealable_fields')
                            ->info('Payload fields the reveal route answers, per item type (e.g. login: [password, note, username]). Unset types use their secret fields. Null (default) = the secret fields of every type.')
                            ->useAttributeAsKey('type')
                            ->normalizeKeys(false)
                            ->arrayPrototype()
                                ->scalarPrototype()
                                    ->validate()->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/^[a-zA-Z]{1,32}$/', $v) !== 1)->thenInvalid('reveal.revealable_fields entries are payload keys such as "password".')->end()
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => array_diff(array_keys($v), array_map(static fn (VaultItemType $t): string => $t->value, VaultItemType::cases())) !== [])
                                ->thenInvalid('reveal.revealable_fields keys must be item types.')
                            ->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('rate_limit')
                            ->info('Per-user limits of the web reveal, copy and attachment routes, on top of security.secret_access_rate_limit (429 + Retry-After, REVEAL_THROTTLED).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->integerNode('per_user_per_minute')->defaultValue(30)->min(1)->end()
                                ->integerNode('per_user_per_hour')->defaultValue(300)->min(1)->end()
                                ->integerNode('per_user_item_field_per_minute')->defaultValue(10)->min(1)->end()
                                ->scalarNode('cache_pool')->defaultValue('cache.app')->cannotBeEmpty()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `health` section.
     */
    private function addHealthSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('health')
                    ->info('Password health report (1.16.0): weak, reused, old and (optionally) breached login passwords, computed on demand in memory.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('Registers the scope health route (needs scopes.enabled). The services work without it.')->defaultFalse()->end()
                        ->integerNode('max_items')->info('Login items above which a report is refused (413).')->defaultValue(2000)->min(1)->end()
                        ->integerNode('cache_ttl')->info('Seconds a report (flags only, per viewer) is cached; 0 = never cached.')->defaultValue(0)->min(0)->end()
                        ->integerNode('min_interval_seconds')->info('One computed report per viewer and owner per window (each report decrypts every examined password); 0 = no limit.')->defaultValue(10)->min(0)->end()
                        ->integerNode('breach_cache_ttl')->info('Seconds a breach-checker answer is kept per item and secret change (keyed by item id, never by the value); 0 = never.')->defaultValue(86400)->min(0)->end()
                        ->scalarNode('cache_pool')->defaultValue('cache.app')->cannotBeEmpty()->end()
                        ->scalarNode('breach_checker')->info('Service id implementing VaultBreachCheckerInterface (e.g. a k-anonymity range API). Null = no breach check.')->defaultNull()->end()
                        ->scalarNode('policy_resolver')->info('Service id implementing VaultPasswordPolicyResolverInterface. Null = health.policy for every owner.')->defaultNull()->end()
                        ->arrayNode('policy')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('min_length')->defaultValue(12)->min(1)->end()
                                ->integerNode('min_classes')->defaultValue(3)->min(1)->max(4)->end()
                                ->integerNode('max_age_days')->defaultValue(365)->min(1)->end()
                                ->booleanNode('enforce_on_save')->defaultFalse()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `export` section.
     */
    private function addExportSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('export')
                    ->info('Decrypted export of the personal vault behind a fresh re-authentication (1.16.0).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('Registers the personal_export routes (needs reauth_checker).')->defaultFalse()->end()
                        ->scalarNode('reauth_checker')->info('Service id implementing VaultReauthenticationProviderInterface. Required when enabled.')->defaultNull()->end()
                        ->integerNode('reauth_max_age')->info('Seconds a re-authentication stays fresh (at most 900).')->defaultValue(300)->min(1)->max(900)->end()
                        ->arrayNode('accepted_primary_factors')
                            ->info('Primary factors accepted in the proof (e.g. password, sso_reauth).')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->requiresAtLeastOneElement()
                            ->defaultValue(['password'])
                        ->end()
                        ->arrayNode('accepted_mfa_factors')
                            ->info('Second factors accepted when the user has MFA enrolled (recovery codes are not accepted by default).')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->requiresAtLeastOneElement()
                            ->defaultValue(['totp', 'webauthn'])
                        ->end()
                        ->arrayNode('formats')
                            ->info('Offered formats, the first is the default.')
                            ->enumPrototype()->values(['json', 'csv'])->end()
                            ->requiresAtLeastOneElement()
                            ->defaultValue(['json', 'csv'])
                        ->end()
                        ->integerNode('max_items')->info('Items above which the export is refused (413).')->defaultValue(5000)->min(1)->end()
                        ->integerNode('max_bytes')->info('Estimated decrypted size (bytes) above which the export is refused (413).')->defaultValue(52428800)->min(1)->end()
                        ->booleanNode('include_attachments')->info('Attachments in the JSON export (never in CSV).')->defaultTrue()->end()
                        ->integerNode('cooldown_seconds')->info('One export per user per window (429 + Retry-After); 0 = no cooldown.')->defaultValue(600)->min(0)->end()
                        ->scalarNode('cache_pool')->info('PSR-6 pool of the cooldown and of the used re-authentication proof ids (shared by all workers).')->defaultValue('cache.app')->cannotBeEmpty()->end()
                        ->scalarNode('lock_factory')->info('Symfony Lock factory service making the proof check, consume and cooldown atomic per user (ignored when the service does not exist); null = no lock.')->defaultValue('lock.factory')->end()
                        ->booleanNode('csv_raw_values')->info('Keep CSV cells exact. Default false: a cell starting with = + - @, tab or CR gets a leading \' (CSV formula injection: Write grantees can edit the owner\'s items).')->defaultFalse()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `index` to `item_restore` settings.
     */
    private function addRoutesIndexToItemRestoreSections(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('index')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_index')->end()
                    ->end()
                ->end()
                ->arrayNode('items')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_items')->end()
                    ->end()
                ->end()
                ->arrayNode('shared')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/shared')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_shared')->end()
                    ->end()
                ->end()
                ->arrayNode('trash')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/trash')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_trash')->end()
                    ->end()
                ->end()
                ->arrayNode('item_new')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/new/{type}')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_new')->end()
                    ->end()
                ->end()
                ->arrayNode('item_edit')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/edit')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_edit')->end()
                    ->end()
                ->end()
                ->arrayNode('item_view')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_view')->end()
                    ->end()
                ->end()
                ->arrayNode('item_trash')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/trash')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_trash')->end()
                    ->end()
                ->end()
                ->arrayNode('item_restore')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/restore')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_restore')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `item_purge` to `item_reveal` settings.
     */
    private function addRoutesItemPurgeToItemRevealSections(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('item_purge')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/purge')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_purge')->end()
                    ->end()
                ->end()
                ->arrayNode('folder_create')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/folders')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_folder_create')->end()
                    ->end()
                ->end()
                ->arrayNode('folder_trash')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/folders/{id}/trash')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_folder_trash')->end()
                    ->end()
                ->end()
                ->arrayNode('tag_delete')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/tags/{id}/delete')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_tag_delete')->end()
                    ->end()
                ->end()
                ->arrayNode('item_share')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/share')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_share')->end()
                    ->end()
                ->end()
                ->arrayNode('item_grant_revoke')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/grants/{grantId}/revoke')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_grant_revoke')->end()
                    ->end()
                ->end()
                ->arrayNode('folder_share')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/folders/{id}/share')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_folder_share')->end()
                    ->end()
                ->end()
                ->arrayNode('folder_grant_revoke')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/folders/{id}/grants/{grantId}/revoke')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_folder_grant_revoke')->end()
                    ->end()
                ->end()
                ->arrayNode('item_reveal')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/reveal/{field}')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_reveal')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `scope_items` to `password_generate` settings.
     */
    private function addRoutesScopeItemsToPasswordGenerateSections(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('scope_items')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/scopes/{scope}')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_scope_items')->end()
                    ->end()
                ->end()
                ->arrayNode('scope_item_new')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/scopes/{scope}/items/new/{type}')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_scope_item_new')->end()
                    ->end()
                ->end()
                ->arrayNode('scope_folder_create')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/scopes/{scope}/folders')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_scope_folder_create')->end()
                    ->end()
                ->end()
                ->arrayNode('catalogue')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/scopes/{scope}/catalogue')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_catalogue')->end()
                    ->end()
                ->end()
                ->arrayNode('item_attachment')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/items/{id}/attachment')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_item_attachment')->end()
                    ->end()
                ->end()
                ->arrayNode('health')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/scopes/{scope}/health')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_health')->end()
                    ->end()
                ->end()
                ->arrayNode('personal_export')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/export')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_personal_export')->end()
                    ->end()
                ->end()
                ->arrayNode('personal_export_download')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/export')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_personal_export_download')->end()
                    ->end()
                ->end()
                ->arrayNode('password_generate')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/password/generate')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_password_generate')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `runtime_config` section.
     */
    private function addRoutesRuntimeConfigSection(ArrayNodeDefinition $routes): void
    {
        $routes
            ->children()
                ->arrayNode('runtime_config')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('path')->defaultValue('/tools/vault/runtime-config')->end()
                        ->scalarNode('name')->defaultValue('nowo_vault_runtime_config')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `routes` section; its large children have their own methods.
     */
    private function addRoutesSection(ArrayNodeDefinition $rootNode): void
    {
        $routes = $rootNode->children()->arrayNode('routes');
        $routes
            ->addDefaultsIfNotSet();
        $this->addRoutesIndexToItemRestoreSections($routes);
        $this->addRoutesItemPurgeToItemRevealSections($routes);
        $this->addRoutesScopeItemsToPasswordGenerateSections($routes);
        $this->addRoutesRuntimeConfigSection($routes);
    }

    /**
     * Adds the `enabled` to `login_rate_limit` settings.
     */
    private function addBrowserExtensionEnabledToLoginRateLimitSections(ArrayNodeDefinition $browserExtension): void
    {
        $browserExtension
            ->children()
                ->booleanNode('enabled')
                    ->defaultFalse()
                ->end()
                ->integerNode('token_ttl')
                    ->info('Bearer token lifetime in seconds.')
                    ->defaultValue(86_400)
                    ->min(60)
                ->end()
                ->integerNode('max_login_items')
                    ->info('Upper bound of login items (own + shared, most recently updated first) decrypted per /logins lookup — REQ-PERF-001.')
                    ->defaultValue(1000)
                    ->min(1)
                ->end()
                ->scalarNode('authenticator')
                    ->info('Service id implementing VaultBrowserExtensionAuthenticatorInterface. Null uses the default password authenticator.')
                    ->defaultNull()
                ->end()
                ->scalarNode('user_provider')
                    ->info('Symfony user provider service id for the default authenticator (e.g. security.user.provider.concrete.app_user_provider).')
                    ->defaultNull()
                ->end()
                ->scalarNode('firewall')
                    ->info('Firewall whose user checker (security.user_checker.<firewall>, incl. chained checkers such as UserKit) the default authenticator runs. Null = auto: the firewall named "main" when present, else the first firewall with security enabled. Ignored when user_checker is set.')
                    ->defaultNull()
                ->end()
                ->scalarNode('user_checker')
                    ->info('Explicit Symfony user checker service id run by the default authenticator; wins over firewall. Null resolves security.user_checker.<firewall> (see firewall), falling back to the UserCheckerInterface alias when no firewall with security is configured.')
                    ->defaultNull()
                ->end()
                ->arrayNode('cors_allowed_origins')
                    ->info('Allowed CORS origins. Empty allows any chrome-extension:// and moz-extension:// origin. When set, only the listed origins are allowed. Wildcard "*" is development-only and is rejected in prod.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('login_rate_limit')
                    ->info('Brute-force protection for extension login (cache-backed).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('max_attempts')
                            ->defaultValue(5)
                            ->min(1)
                        ->end()
                        ->integerNode('max_attempts_per_ip')
                            ->info('Failed logins from one client IP across all usernames before lockout (credential stuffing). 0 disables the per-IP bucket.')
                            ->defaultValue(20)
                            ->min(0)
                        ->end()
                        ->integerNode('interval_seconds')
                            ->info('Lockout window in seconds after max_attempts failed logins.')
                            ->defaultValue(900)
                            ->min(60)
                        ->end()
                        ->scalarNode('cache_pool')
                            ->defaultValue('cache.app')
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `routes` section.
     */
    private function addBrowserExtensionRoutesSection(ArrayNodeDefinition $browserExtension): void
    {
        $browserExtension
            ->children()
                ->arrayNode('routes')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('login')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('path')->defaultValue('/api/vault/extension/login')->end()
                                ->scalarNode('name')->defaultValue('nowo_vault_extension_login')->end()
                            ->end()
                        ->end()
                        ->arrayNode('logins')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('path')->defaultValue('/api/vault/extension/logins')->end()
                                ->scalarNode('name')->defaultValue('nowo_vault_extension_logins')->end()
                            ->end()
                        ->end()
                        ->arrayNode('logout')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('path')->defaultValue('/api/vault/extension/logout')->end()
                                ->scalarNode('name')->defaultValue('nowo_vault_extension_logout')->end()
                            ->end()
                        ->end()
                        ->arrayNode('me')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('path')->defaultValue('/api/vault/extension/me')->end()
                                ->scalarNode('name')->defaultValue('nowo_vault_extension_me')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `browser_extension` section; its large children have their own methods.
     */
    private function addBrowserExtensionSection(ArrayNodeDefinition $rootNode): void
    {
        $browserExtension = $rootNode->children()->arrayNode('browser_extension');
        $browserExtension
            ->info('Chrome/Brave browser extension API (Bearer token auth).')
            ->addDefaultsIfNotSet();
        $this->addBrowserExtensionEnabledToLoginRateLimitSections($browserExtension);
        $this->addBrowserExtensionRoutesSection($browserExtension);
    }

    /**
     * Adds the `firewall` section.
     */
    private function addFirewallSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->scalarNode('firewall')
                    ->defaultValue('main')
                ->end()
            ->end();
    }

    /**
     * Whether the value is a valid ISO 8601 duration (DateInterval).
     */
    private static function isDuration(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        try {
            new DateInterval($value);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Refuses the root keys removed in 2.0 (deprecated since 1.15 by the UiKit page contract, REQ-UI-003) with what to
     * set instead, rather than the generic "unrecognized option" error.
     *
     * @param array<string, mixed> $v
     *
     * @throws InvalidConfigurationException when a removed key is set
     *
     * @return array<string, mixed>
     */
    private static function refuseRemovedKeys(array $v): array
    {
        $lines = [];
        foreach (self::REMOVED_ROOT_KEYS as $key => $instead) {
            if (array_key_exists($key, $v)) {
                $lines[] = sprintf('"%s.%s" (%s)', self::ALIAS, $key, $instead);
            }
        }

        if ($lines !== []) {
            throw new InvalidConfigurationException(sprintf('These options were deprecated since 1.15 and are removed in 2.0: %s. See UPGRADING.md "To 2.0.0".', implode('; ', $lines)));
        }

        return $v;
    }
}
