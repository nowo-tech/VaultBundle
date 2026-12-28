<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\VaultBundle\Doctrine\VaultEntityManager;
use Nowo\VaultBundle\Dto\VaultCatalogueEntry;
use Nowo\VaultBundle\Dto\VaultCataloguePage;
use Nowo\VaultBundle\Dto\VaultGranteeChoice;
use Nowo\VaultBundle\Dto\VaultHealthItemResult;
use Nowo\VaultBundle\Dto\VaultHealthReport;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Dto\VaultShareFormData;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Entity\VaultTag;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Form\VaultActionType;
use Nowo\VaultBundle\Form\VaultFolderCreateType;
use Nowo\VaultBundle\Form\VaultItemFormType;
use Nowo\VaultBundle\Form\VaultItemSearchType;
use Nowo\VaultBundle\Form\VaultPasswordGeneratorType;
use Nowo\VaultBundle\Form\VaultPersonalExportType;
use Nowo\VaultBundle\Form\VaultRuntimeConfigType;
use Nowo\VaultBundle\Form\VaultShareType;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\Kernel;
use Nowo\VaultBundle\Tests\Stub\TestUser;
use Nowo\VaultBundle\Twig\VaultScopeUrlExtension;
use Nowo\VaultBundle\Ui\VaultPageFactory;
use Nowo\VaultBundle\Ui\VaultPages;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Contracts\Translation\TranslatorInterface;

use function assert;
use function count;
use function http_build_query;

/**
 * Page contexts of the REQ-UI-003 page contract test: the view models come from {@see VaultPageFactory} (the service
 * the controllers use), the FormViews from the real form types of the test kernel (FormKit profile, CSRF, Doctrine
 * folder choices), the other variables mirror the controllers.
 */
final class PageFixtures
{
    /** 2.7 inline host template of the owner context slot (contract tests). */
    public const SCOPE_CONTEXT_TEMPLATE = 'host/scope_context.html.twig';

    /** 2.7 inline host template of the empty-state note (contract tests). */
    public const EMPTY_NOTE_TEMPLATE = 'host/empty_note.html.twig';

    private static ?ContainerInterface $container = null;

    /**
     * @return array<string, mixed>
     */
    public static function home(bool $admin = true, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();

        return $factory->context([
            'page'           => $factory->home($routes, $admin ? 'nowo_vault_runtime_config' : null, $admin ? null : 'app_dashboard'),
            'routes'         => $routes,
            'dashboardRoute' => $admin ? null : 'app_dashboard',
            'itemTypes'      => VaultItemType::cases(),
            'generatorForm'  => self::forms()->create(VaultPasswordGeneratorType::class)->createView(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function items(bool $empty = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes  = self::routes();
        $user    = new TestUser();
        $work    = new VaultFolder('Work', $user);
        $folders = $empty ? [] : [$work, new VaultFolder('Personal', $user)];
        $tags    = $empty ? [] : [new VaultTag('banking', $user), new VaultTag('shared', $user)];
        $items   = [];
        if (!$empty) {
            $login = new VaultItem(VaultItemType::Login, 'GitHub', $user, 'cipher', $work);
            $login->setTags([$tags[0]]);
            $items = [$login, new VaultItem(VaultItemType::CreditCard, 'Company card', $user, 'cipher'), new VaultItem(VaultItemType::SecureNote, 'Wi-Fi', $user, 'cipher')];
        }
        $readOnly = $empty ? [] : [$items[2]->getId() => true];
        $folderId = $empty ? null : $work->getId();
        $search   = self::forms()->createNamed('', VaultItemSearchType::class, ['q' => ''], [
            'action'  => '/nowo_vault_items',
            'filters' => ['folder' => $folderId, 'tag' => null],
        ])->createView();

        return $factory->context([
            'page' => $factory->items(
                $routes,
                $items,
                $readOnly,
                self::actionForms($items, 'vault_trash_'),
                $search,
                $factory->pagination('nowo_vault_items', 1, 2, $empty ? 0 : 3, ['folder' => $folderId]),
                $folderId,
                null,
            ),
            'items'          => $items,
            'total'          => $empty ? 0 : 3,
            'readOnlyMap'    => $readOnly,
            'grantCounts'    => $empty ? [] : [$items[0]->getId() => 2],
            'folders'        => $folders,
            'tags'           => $tags,
            'folderActions'  => $factory->folderActions($routes, $folders, self::actionForms($folders, 'vault_folder_trash_'), $empty ? [] : [$work->getId() => 1]),
            'tagActions'     => $factory->tagActions($routes, $tags, self::actionForms($tags, 'vault_tag_delete_', ['folder' => $folderId])),
            'activeFolder'   => $folderId,
            'activeTag'      => null,
            'searchQuery'    => '',
            'routes'         => $routes,
            'newItemChoices' => $factory->newItemChoices($factory->itemTypeActions($routes, null, $folderId)),
            'folderForm'     => self::forms()->createNamed('', VaultFolderCreateType::class, null, ['action' => '/nowo_vault_folder_create'])->createView(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function shared(bool $empty = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();
        $owner  = new TestUser('owner-1', 'owner@example.com');
        $items  = $empty ? [] : [new VaultItem(VaultItemType::Login, 'Team wiki', $owner, 'cipher'), new VaultItem(VaultItemType::Contact, 'Accountant', $owner, 'cipher')];
        $ro     = $empty ? [] : [$items[1]->getId() => true];

        return $factory->context([
            'page'        => $factory->shared($routes, $items, $ro, self::actionForms($items, 'vault_trash_'), $factory->pagination('nowo_vault_shared', 1, 50, $empty ? 0 : 2), null),
            'items'       => $items,
            'readOnlyMap' => $ro,
            'routes'      => $routes,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function trash(bool $empty = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();
        $items  = $empty ? [] : [new VaultItem(VaultItemType::Login, 'Old router', new TestUser(), 'cipher')];

        return $factory->context([
            'page'   => $factory->trash($routes, $items, self::actionForms($items, 'vault_restore_'), self::actionForms($items, 'vault_purge_'), $factory->pagination('nowo_vault_trash', 1, 50, $empty ? 0 : 1), null),
            'items'  => $items,
            'routes' => $routes,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function itemForm(VaultItemType $type = VaultItemType::Login, bool $existing = false, bool $readOnly = false, bool $viewMode = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();
        $user   = new TestUser();
        // Persisted in the test kernel: owned by a user_class instance (1.17.0 refuses other users at persist).
        $folder  = self::managed(new VaultFolder('Work', new User()));
        $folders = $existing ? [$folder] : [];
        $item    = $existing ? new VaultItem($type, 'Sample ' . $type->value, $user, 'cipher', $folder) : null;
        $data    = new VaultItemFormData($type);
        if ($item instanceof VaultItem) {
            $data->title  = $item->getTitle();
            $data->folder = $folder;
            $data->tags   = ['work'];
        }
        $form = self::forms()->create(VaultItemFormType::class, $data, ['folders' => $folders])->createView();

        return $factory->context([
            'page'                    => $factory->itemForm($routes, $form, $type, $item, $readOnly, $item?->getFolder()?->getId()),
            'form'                    => $form,
            'itemType'                => $type,
            'item'                    => $item,
            'readOnly'                => $readOnly,
            'viewMode'                => $viewMode,
            'folders'                 => $folders,
            'routes'                  => $routes,
            'passwordStrengthEnabled' => false,
            'tagInputEnabled'         => false,
            'activeFolder'            => $item?->getFolder()?->getId(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function share(bool $picker = true, bool $withGrants = true, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes  = self::routes();
        $user    = new TestUser();
        $item    = new VaultItem(VaultItemType::Login, 'GitHub', $user, 'cipher');
        $choices = $picker ? [new VaultGranteeChoice(GranteeType::User, 'user-2', 'Ana Pérez'), new VaultGranteeChoice(GranteeType::Team, 'team-ops', 'Operations')] : [];
        $form    = self::forms()->create(VaultShareType::class, new VaultShareFormData(), ['grantee_choices' => $choices])->createView();
        $grants  = $withGrants ? [
            new VaultGrant(VaultResourceType::Item, $item->getId(), GranteeType::User, 'user-2', VaultPermission::Read, $user),
            new VaultGrant(VaultResourceType::Item, $item->getId(), GranteeType::Team, 'team-ops', VaultPermission::Write, $user),
        ] : [];
        $revoke = [];
        foreach ($grants as $grant) {
            $revoke[$grant->getId()] = self::actionForm('vault_revoke_grant_' . $grant->getId());
        }

        return $factory->context([
            'page'          => $factory->share($form, $item->getTitle(), $routes['items']['name'], []),
            'grantsTable'   => $factory->grantsTable($grants, $revoke, $item->getId(), $routes['item_grant_revoke']['name']),
            'grants'        => $grants,
            'resourceLabel' => $item->getTitle(),
            'granteeLabels' => $picker ? ['user:user-2' => 'Ana Pérez'] : [],
            'routes'        => $routes,
        ]);
    }

    /**
     * Scope vault list (1.16.0): a member with create and admin on one item, read on another; or an empty scope seen
     * by a member without create.
     *
     * @return array<string, mixed>
     */
    public static function scopeItems(bool $empty = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();
        $folder = VaultFolder::forScope('Payments', 'org-1', null);
        $tag    = VaultTag::forScope('prod', 'org-1');
        $items  = [];
        if (!$empty) {
            $stripe = VaultItem::forScope(VaultItemType::Login, 'Stripe', 'org-1', null, 'cipher', $folder);
            $stripe->setTags([$tag]);
            $items = [$stripe, VaultItem::forScope(VaultItemType::SecureNote, 'Runbook', 'org-1', null, 'cipher')];
        }
        $permissions = $empty ? [] : [$items[0]->getId() => VaultPermission::Admin, $items[1]->getId() => VaultPermission::Read];
        $search      = self::forms()->createNamed('', VaultItemSearchType::class, ['q' => ''], [
            'action'  => '/nowo_vault_scope_items?scope=org-1',
            'filters' => ['folder' => null, 'tag' => null],
        ])->createView();
        $access = new VaultScopeAccess($empty ? VaultPermission::Read : VaultPermission::Write, true, false, !$empty);

        return $factory->context([
            'page' => $factory->scopeItems(
                $routes,
                'org-1',
                $items,
                $permissions,
                $empty ? [] : self::actionForms([$items[0]], 'vault_trash_'),
                $search,
                $factory->pagination('nowo_vault_scope_items', 1, 50, $empty ? 0 : 2, ['scope' => 'org-1']),
                !$empty,
                null,
            ),
            'scope'          => 'org-1',
            'access'         => $access,
            'items'          => $items,
            'permissions'    => $permissions,
            'folders'        => $empty ? [] : [$folder],
            'tags'           => $empty ? [] : [$tag],
            'activeFolder'   => null,
            'activeTag'      => null,
            'searchQuery'    => '',
            'routes'         => $routes,
            'newItemChoices' => $access->create ? $factory->newItemChoices($factory->itemTypeActions($routes, 'org-1', null)) : [],
            'folderForm'     => $empty ? null : self::forms()->createNamed('', VaultFolderCreateType::class, null, ['action' => '/nowo_vault_scope_folder_create', 'csrf_token_id' => 'vault_scope_folder_create_org-1'])->createView(),
        ]);
    }

    /**
     * Decrypted personal export (1.16.0): the warning page with both formats, or JSON only without attachments.
     *
     * @return array<string, mixed>
     */
    public static function export(bool $jsonOnly = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes  = self::routes();
        $formats = $jsonOnly ? ['json'] : ['json', 'csv'];
        $form    = self::forms()->createNamed('', VaultPersonalExportType::class, ['format' => 'json'], ['formats' => $formats, 'action' => '/nowo_vault_personal_export_download'])->createView();

        return $factory->context([
            'page'               => $factory->export($routes, $form),
            'count'              => 3,
            'formats'            => $formats,
            'includeAttachments' => !$jsonOnly,
            'routes'             => $routes,
        ]);
    }

    /**
     * Scope password health (1.16.0): one weak + reused + old + breached row and one healthy row, or an empty report.
     *
     * @return array<string, mixed>
     */
    public static function health(bool $empty = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();
        $items  = $empty ? [] : [
            new VaultHealthItemResult('00000000-0000-4000-8000-000000000001', 'Stripe', true, ['min_length', 'require_digit'], 1, true, 400, true),
            new VaultHealthItemResult('00000000-0000-4000-8000-000000000002', 'Mail', false, [], null, false, 3, null),
        ];
        $report = new VaultHealthReport(VaultOwner::scope('org-1'), new DateTimeImmutable('2026-11-05 12:00:00'), count($items), $empty ? 0 : 1, $items);

        return $factory->context([
            'page'   => $factory->health($routes, 'org-1', $report),
            'scope'  => 'org-1',
            'report' => $report,
            'routes' => $routes,
        ]);
    }

    /**
     * Scope catalogue (1.16.0): two entries (one already accessible), or an empty catalogue.
     *
     * @return array<string, mixed>
     */
    public static function catalogue(bool $empty = false, ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes  = self::routes();
        $entries = $empty ? [] : [
            new VaultCatalogueEntry('00000000-0000-4000-8000-000000000001', 'Stripe', VaultItemType::Login, ['prod'], 'org-1', new DateTimeImmutable('2026-11-04'), false),
            new VaultCatalogueEntry('00000000-0000-4000-8000-000000000002', 'Company card', VaultItemType::CreditCard, [], 'org-1', new DateTimeImmutable('2026-10-30'), true),
        ];
        $page   = new VaultCataloguePage($entries, $empty ? 0 : 2, 1, 50);
        $search = self::forms()->createNamed('', VaultItemSearchType::class, ['q' => ''], [
            'action'  => '/nowo_vault_catalogue?scope=org-1',
            'filters' => ['type' => $empty ? null : 'login'],
        ])->createView();

        return $factory->context([
            'page'        => $factory->catalogue($routes, 'org-1', $page, $search, $factory->pagination('nowo_vault_catalogue', 1, 50, $page->total, ['scope' => 'org-1'])),
            'scope'       => 'org-1',
            'catalogue'   => $page,
            'tags'        => $empty ? [] : [VaultTag::forScope('prod', 'org-1')],
            'itemTypes'   => VaultItemType::cases(),
            'activeType'  => $empty ? null : 'login',
            'activeTag'   => null,
            'searchQuery' => '',
            'routes'      => $routes,
        ]);
    }

    /**
     * Share page with the temporary-grant fields (1.16.0) and one active and one expired temporary grant.
     *
     * @return array<string, mixed>
     */
    public static function shareTemporary(?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $routes = self::routes();
        $user   = new TestUser();
        $item   = new VaultItem(VaultItemType::Login, 'GitHub', $user, 'cipher');
        $form   = self::forms()->create(VaultShareType::class, new VaultShareFormData(), ['temporary_ui' => true])->createView();
        $grants = [
            new VaultGrant(VaultResourceType::Item, $item->getId(), GranteeType::User, 'user-2', VaultPermission::Read, $user, new DateTimeImmutable('2026-11-06 14:00:00')),
            new VaultGrant(VaultResourceType::Item, $item->getId(), GranteeType::User, 'user-3', VaultPermission::Read, $user, new DateTimeImmutable('2026-11-01 09:00:00')),
        ];
        $revoke = [];
        foreach ($grants as $grant) {
            $revoke[$grant->getId()] = self::actionForm('vault_revoke_grant_' . $grant->getId());
        }

        return $factory->context([
            'page'          => $factory->share($form, $item->getTitle(), $routes['items']['name'], []),
            'grantsTable'   => $factory->grantsTable($grants, $revoke, $item->getId(), $routes['item_grant_revoke']['name']),
            'grants'        => $grants,
            'expiredGrants' => [$grants[0]->getId() => false, $grants[1]->getId() => true],
            'resourceLabel' => $item->getTitle(),
            'granteeLabels' => [],
            'routes'        => $routes,
        ]);
    }

    /**
     * @param 'configured'|'editable'|'one_time'|'unavailable' $mode
     *
     * @return array<string, mixed>
     */
    public static function runtimeConfig(string $mode = 'editable', ?VaultPageFactory $factory = null): array
    {
        $factory ??= self::factory();
        $form = self::forms()->create(VaultRuntimeConfigType::class, ['max_attachment_bytes' => 512_000, 'password_level' => 'medium'], [
            'action'                 => '/nowo_vault_runtime_config',
            'encryption_key_mode'    => $mode,
            'encryption_key_display' => $mode === 'one_time' ? 'REDACTED-TEST' : '',
        ])->createView();
        $updated = $mode === 'configured' ? new DateTimeImmutable('2026-10-30 08:00:00') : null;

        return $factory->context([
            'page'                  => $factory->runtimeConfig($form, $updated?->format('Y-m-d H:i:s'), $mode === 'configured' ? 'app_dashboard' : null),
            'routes'                => self::routes(),
            'dashboardRoute'        => null,
            'runtimeConfigRoute'    => 'nowo_vault_runtime_config',
            'dbUpdatedAt'           => $updated,
            'maxAttachmentBytes'    => 512_000,
            'passwordLevel'         => 'medium',
            'hasDbEncryptionKey'    => $mode === 'configured',
            'hasYamlEncryptionKey'  => false,
            'canStoreEncryptionKey' => $mode !== 'unavailable',
            'encryptionKeyDisplay'  => $mode === 'one_time' ? 'REDACTED-TEST' : null,
            'showOneTimeKeyWarning' => $mode === 'one_time',
            'form'                  => $form,
        ]);
    }

    public static function factory(?VaultPages $pages = null, ?TranslatorInterface $translator = null): VaultPageFactory
    {
        return new VaultPageFactory(self::urlGenerator(), $pages ?? new VaultPages(), new VaultScopeUrlGenerator(self::urlGenerator()), $translator);
    }

    /**
     * 2.7: `nowo_vault_scope_path()` on the fixtures' URL generator (no host mount: the `/scopes/{scope}` routes).
     */
    public static function scopeUrlExtension(): VaultScopeUrlExtension
    {
        return new VaultScopeUrlExtension(new VaultScopeUrlGenerator(self::urlGenerator()));
    }

    /**
     * 2.7: the scope pages with every Beacon VA-SCOPE-LAYOUT option on (page-actions header, owner context, no kit
     * header (`$pageHeader` false; the contract fixtures keep it, their stub theme checks the header), list toolbar,
     * empty-state note).
     */
    public static function scopeLayoutPages(bool $pageHeader = true): VaultPages
    {
        return new VaultPages(
            headerActions: VaultPages::HEADER_ACTIONS_PAGE_ACTIONS,
            scopeContextTemplate: self::SCOPE_CONTEXT_TEMPLATE,
            scopePageHeader: $pageHeader,
            scopeListToolbar: true,
            emptyNoteTemplate: self::EMPTY_NOTE_TEMPLATE,
        );
    }

    /**
     * The `nowo_vault.routes` map of the default configuration (route key => path / name).
     *
     * @return array<string, array{path: string, name: string}>
     */
    public static function routes(): array
    {
        $routes = [];
        foreach (['index', 'items', 'shared', 'trash', 'item_new', 'item_edit', 'item_view', 'item_trash', 'item_restore', 'item_purge', 'folder_create', 'folder_trash', 'tag_delete', 'item_share', 'item_grant_revoke', 'folder_share', 'folder_grant_revoke', 'password_generate', 'item_reveal', 'runtime_config', 'scope_items', 'scope_item_new', 'scope_folder_create', 'catalogue', 'health', 'item_attachment', 'personal_export', 'personal_export_download'] as $key) {
            $routes[$key] = ['path' => '/' . $key, 'name' => 'nowo_vault_' . $key];
        }

        return $routes;
    }

    /**
     * One CSRF-only VaultActionType per row, as the controllers build them.
     *
     * @param list<VaultFolder|VaultItem|VaultTag> $rows
     * @param array<string, string|null> $hidden
     *
     * @return array<string, FormView>
     */
    private static function actionForms(array $rows, string $tokenPrefix, array $hidden = []): array
    {
        $forms = [];
        foreach ($rows as $row) {
            $forms[$row->getId()] = self::actionForm($tokenPrefix . $row->getId(), $hidden);
        }

        return $forms;
    }

    /**
     * @param array<string, string|null> $hidden
     */
    private static function actionForm(string $tokenId, array $hidden = []): FormView
    {
        return self::forms()->createNamed('', VaultActionType::class, null, [
            'action'        => '/action',
            'csrf_token_id' => $tokenId,
            'hidden_fields' => $hidden,
        ])->createView();
    }

    /**
     * Form factory of the test kernel (FormKit vault profile, CSRF with a session, Doctrine for the folder choices).
     */
    private static function forms(): FormFactoryInterface
    {
        if (!self::$container instanceof ContainerInterface) {
            $kernel = new Kernel('test', true);
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            assert($container instanceof ContainerInterface);
            $request = new Request();
            $request->setSession(new Session(new MockArraySessionStorage()));
            $stack = $container->get('request_stack');
            assert($stack instanceof RequestStack);
            $stack->push($request);
            self::$container = $container;
        }

        $forms = self::$container->get('form.factory');
        assert($forms instanceof FormFactoryInterface);

        return $forms;
    }

    /**
     * Folder known to the entity manager (persisted, never flushed): the item form's EntityType reads its id.
     */
    private static function managed(VaultFolder $folder): VaultFolder
    {
        self::forms();
        // The folder choices are read through the vault's private entity manager (the only mode since 2.0).
        $manager = self::$container?->get(VaultEntityManager::class);
        assert($manager instanceof VaultEntityManager);
        $manager->persist($folder);

        return $folder;
    }

    private static function urlGenerator(): UrlGeneratorInterface
    {
        return new class implements UrlGeneratorInterface {
            private RequestContext $context;

            public function __construct()
            {
                $this->context = new RequestContext();
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/' . $name . ($parameters === [] ? '' : '?' . http_build_query($parameters));
            }

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context;
            }
        };
    }
}
