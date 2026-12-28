<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Nowo\VaultBundle\Config\VaultRuntimeConfigProvider;
use Nowo\VaultBundle\Doctrine\VaultWriteUnit;
use Nowo\VaultBundle\Dto\PasswordGeneratorOptions;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Dto\VaultShareFormData;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Entity\VaultTag;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Event\VaultGrantListQueryEvent;
use Nowo\VaultBundle\Event\VaultItemChangeEvent;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\EventListener\VaultConflictListener;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Exception\VaultGrantRefusedException;
use Nowo\VaultBundle\Exception\VaultItemChangedException;
use Nowo\VaultBundle\Exception\VaultItemCreateDeniedException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Form\VaultActionType;
use Nowo\VaultBundle\Form\VaultFolderCreateType;
use Nowo\VaultBundle\Form\VaultItemFormType;
use Nowo\VaultBundle\Form\VaultItemSearchType;
use Nowo\VaultBundle\Form\VaultPasswordGeneratorType;
use Nowo\VaultBundle\Form\VaultShareType;
use Nowo\VaultBundle\Internal\VaultSaveRedirect;
use Nowo\VaultBundle\Port\VaultAccessCheckerGate;
use Nowo\VaultBundle\Repository\VaultItemFolderCounterInterface;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Routing\VaultRouteLoader;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Security\VaultPasswordPolicyResolverInterface;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Security\VaultSecretAccessRateLimiter;
use Nowo\VaultBundle\Service\VaultAccessGuard;
use Nowo\VaultBundle\Service\VaultFieldRevealer;
use Nowo\VaultBundle\Service\VaultFolderService;
use Nowo\VaultBundle\Service\VaultGrantListResolver;
use Nowo\VaultBundle\Service\VaultGrantService;
use Nowo\VaultBundle\Service\VaultItemCreator;
use Nowo\VaultBundle\Service\VaultItemLister;
use Nowo\VaultBundle\Service\VaultItemUpdater;
use Nowo\VaultBundle\Service\VaultPasswordGenerator;
use Nowo\VaultBundle\Service\VaultScopeItemLister;
use Nowo\VaultBundle\Service\VaultTagService;
use Nowo\VaultBundle\Service\VaultTrashService;
use Nowo\VaultBundle\Support\UserIdResolver;
use Nowo\VaultBundle\Support\VaultItemEditToken;
use Nowo\VaultBundle\Ui\VaultPageFactory;
use Nowo\VaultBundle\Ui\VaultPages;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_values;
use function base64_encode;
use function hash_equals;
use function in_array;
use function is_array;
use function is_string;
use function max;

/**
 * Manage Web UI: item, folder, tag, sharing, trash and password generator actions.
 */
final class VaultManageController extends AbstractController
{
    use VaultCsrfTrait;
    use VaultPagesTrait;
    use VaultRevealResponsesTrait;
    use VaultWriteUnitTrait;

    /**
     * Stores the access, listing, persistence, crypto and configuration collaborators of the manage UI.
     */
    public function __construct(
        private readonly VaultAccessCheckerGate $accessChecker,
        private readonly VaultAccessGuard $accessGuard,
        private readonly VaultItemLister $itemLister,
        private readonly VaultItemCreator $itemCreator,
        private readonly VaultItemUpdater $itemUpdater,
        private readonly VaultTagService $tagService,
        private readonly VaultFolderService $folderService,
        private readonly VaultTrashService $trashService,
        private readonly VaultGrantService $grantService,
        private readonly VaultGrantListResolver $grantListResolver,
        private readonly VaultPasswordGenerator $passwordGenerator,
        private readonly VaultItemRepositoryInterface $itemRepository,
        private readonly VaultPayloadCryptographerInterface $cryptographer,
        private readonly TranslatorInterface $translator,
        private readonly VaultRuntimeConfigProvider $runtimeConfig,
        private readonly bool $passwordStrengthEnabled,
        private readonly bool $tagInputEnabled,
        /** @var array{enabled: bool, cache_pool: string} */
        private readonly array $configStorage,
        private readonly bool $allowUnauthenticated = false,
        private readonly int $perPage = 50,
        private readonly ?VaultPageFactory $pageFactory = null,
        /** HTTP status of an item / folder permission denial: 403, or 404 to hide that the resource exists. */
        private readonly int $denyStatus = Response::HTTP_FORBIDDEN,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?VaultSecretAccessRateLimiter $secretAccessRateLimiter = null,
        private readonly ?ClockInterface $clock = null,
        /** grants.temporary.ui: offer an expiry choice in the share form (1.16.0). */
        private readonly bool $temporaryGrantsUi = false,
        private readonly ?VaultFieldRevealer $fieldRevealer = null,
        /** Disabled on the routes that return decrypted values, so no profile stores them (1.16.0). */
        private readonly ?Profiler $profiler = null,
        /** reveal.auto_hide_seconds (1.16.0). */
        private readonly int $revealAutoHideSeconds = 30,
        private readonly ?VaultPasswordPolicyResolverInterface $passwordPolicyResolver = null,
        /** Scope folder choices of the item page (SEC-004 FQ-L4). */
        private readonly ?VaultScopeItemLister $scopeItemLister = null,
        /** `sharing.enabled` (1.18.0): false answers 404 on the share and revoke actions. */
        private readonly bool $sharingEnabled = true,
        /** 1.20: one transaction per item save / folder trash (REQ-RUNTIME-003). */
        private readonly ?VaultWriteUnit $writeUnit = null,
        /** 3.x: UiKit's remote dialog responder (the container's; the defaults without one). */
        private readonly ?RemoteDialogResponder $remoteDialog = null,
        /** 2.7: scope URLs on the host mounts (`scopes.routes`). */
        private readonly ?VaultScopeUrlGenerator $scopeUrls = null,
    ) {
    }

    /**
     * Renders the vault landing page (item types, password generator, runtime config link).
     */
    #[Route(path: '/tools/vault', name: 'nowo_vault_index', options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'index'], methods: ['GET'])]
    public function home(): Response
    {
        $this->denyUnlessFeature('list');

        $routes = $this->routes();

        return $this->render($this->templates()['home'], $this->pages()->context([
            'page'           => $this->pages()->home($routes, $this->configStorageAdminRoute(), $this->dashboardRoute()),
            'routes'         => $routes,
            'dashboardRoute' => $this->dashboardRoute(),
            'itemTypes'      => VaultItemType::cases(),
            'generatorForm'  => $this->createForm(VaultPasswordGeneratorType::class)->createView(),
        ]));
    }

    /**
     * `sharing.enabled: false` (1.18.0): the share and revoke actions answer 404 even when a host route reaches them.
     */
    private function denyUnlessSharingEnabled(): void
    {
        if (!$this->sharingEnabled) {
            throw $this->createNotFoundException('Sharing is disabled.');
        }
    }

    /**
     * Reads the 1-based `page` query parameter; anything below 1 or non-numeric falls back to page 1.
     */
    private function requestedPage(Request $request): int
    {
        return max(1, $request->query->getInt('page', 1));
    }

    private function configStorageAdminRoute(): ?string
    {
        if (!$this->configStorage['enabled']) {
            return null;
        }

        /** @var list<string> $adminRoles */
        $adminRoles = $this->runtimeConfig->get()['security']['admin_roles'];
        foreach ($adminRoles as $role) {
            if ($this->isGranted($role)) {
                $name = $this->runtimeConfig->get()['routes']['runtime_config']['name'] ?? null;

                return is_string($name) && $name !== '' ? $name : null;
            }
        }

        return null;
    }

    /**
     * Renders the paginated items list with folder / tag filters and search.
     */
    #[Route(path: '/tools/vault/items', name: 'nowo_vault_items', options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'items'], methods: ['GET'])]
    public function items(Request $request): Response
    {
        $this->denyUnlessFeature('list');

        /** @var UserInterface $user */
        $user        = $this->getUser();
        $folderId    = $request->query->getString('folder') ?: null;
        $searchQuery = trim($request->query->getString('q'));
        $tagId       = $request->query->getString('tag') ?: null;
        $page        = $this->requestedPage($request);
        $result      = $this->itemLister->list(
            $user,
            $folderId,
            searchQuery: $searchQuery !== '' ? $searchQuery : null,
            tagId: $tagId,
            page: $page,
            perPage: $searchQuery !== '' ? null : $this->perPage,
        );
        $folders   = $this->folderService->listForCreator($user);
        $tags      = $this->tagService->listForCreator($user);
        $folderIds = array_map(static fn (VaultFolder $folder): string => $folder->getId(), $folders);
        if ($this->itemRepository instanceof VaultItemFolderCounterInterface) {
            // One GROUP BY instead of one COUNT per folder.
            $folderItemCounts = $this->itemRepository->countActiveByFolders($folderIds);
        } else {
            $folderItemCounts = [];
            foreach ($folderIds as $folderId) {
                $folderItemCounts[$folderId] = $this->itemRepository->countActiveByFolder($folderId);
            }
        }
        $itemIds     = array_map(static fn (VaultItem $item): string => $item->getId(), $result['items']);
        $grantCounts = $this->grantService->countForResources(VaultResourceType::Item, $itemIds);
        $routes      = $this->routes();
        $readOnlyMap = $this->accessGuard->resolveReadOnlyMap($user, $result['items']);
        $pages       = $this->pages();
        $searchForm  = $this->createForm(VaultItemSearchType::class, ['q' => $searchQuery], [
            'action'  => $this->generateUrl($routes['items']['name']),
            'filters' => ['folder' => $folderId, 'tag' => $tagId],
        ])->createView();

        return $this->render($this->templates()['items'], $pages->context([
            'page' => $pages->items(
                $routes,
                $result['items'],
                $readOnlyMap,
                $this->actionForms($result['items'], 'item_trash', 'vault_trash_'),
                $searchForm,
                $searchQuery !== '' ? null : $pages->pagination($routes['items']['name'], $page, $this->perPage, $result['total'], ['folder' => $folderId, 'tag' => $tagId]),
                $folderId,
                $this->dashboardRoute(),
            ),
            'newItemChoices' => $pages->newItemChoices($pages->itemTypeActions($routes, null, $folderId)),
            'items'          => $result['items'],
            'total'          => $result['total'],
            'readOnlyMap'    => $readOnlyMap,
            'grantCounts'    => $grantCounts,
            'folders'        => $folders,
            'tags'           => $tags,
            'folderActions'  => $pages->folderActions($routes, $folders, $this->actionForms($folders, 'folder_trash', 'vault_folder_trash_'), $folderItemCounts),
            'tagActions'     => $pages->tagActions($routes, $tags, $this->actionForms($tags, 'tag_delete', 'vault_tag_delete_', [
                'folder' => $folderId,
                'q'      => $searchQuery,
                'tag'    => $tagId,
            ])),
            'activeFolder' => $folderId,
            'activeTag'    => $tagId,
            'searchQuery'  => $searchQuery,
            'routes'       => $routes,
            'folderForm'   => $this->createForm(VaultFolderCreateType::class, null, [
                'action' => $this->generateUrl($routes['folder_create']['name']),
            ])->createView(),
        ]));
    }

    /**
     * Renders the paginated list of items shared with the user.
     */
    #[Route(path: '/tools/vault/shared', name: 'nowo_vault_shared', options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'shared'], methods: ['GET'])]
    public function shared(Request $request): Response
    {
        $this->denyUnlessFeature('list');

        /** @var UserInterface $user */
        $user        = $this->getUser();
        $page        = $this->requestedPage($request);
        $result      = $this->itemLister->list($user, sharedOnly: true, page: $page, perPage: $this->perPage);
        $routes      = $this->routes();
        $readOnlyMap = $this->accessGuard->resolveReadOnlyMap($user, $result['items']);
        $pages       = $this->pages();

        return $this->render($this->templates()['shared'], $pages->context([
            'page' => $pages->shared(
                $routes,
                $result['items'],
                $readOnlyMap,
                $this->actionForms($result['items'], 'item_trash', 'vault_trash_'),
                $pages->pagination($routes['shared']['name'], $page, $this->perPage, $result['total']),
                $this->dashboardRoute(),
            ),
            'items'       => $result['items'],
            'readOnlyMap' => $readOnlyMap,
            'routes'      => $routes,
        ]));
    }

    /**
     * Renders the paginated trash with restore and purge forms.
     */
    #[Route(path: '/tools/vault/trash', name: 'nowo_vault_trash', options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'trash'], methods: ['GET'])]
    public function trash(Request $request): Response
    {
        $this->denyUnlessFeature('list');

        /** @var UserInterface $user */
        $user   = $this->getUser();
        $page   = $this->requestedPage($request);
        $result = $this->itemLister->list($user, trashOnly: true, page: $page, perPage: $this->perPage);
        $routes = $this->routes();
        $pages  = $this->pages();

        return $this->render($this->templates()['trash'], $pages->context([
            'page' => $pages->trash(
                $routes,
                $result['items'],
                $this->actionForms($result['items'], 'item_restore', 'vault_restore_'),
                $this->actionForms($result['items'], 'item_purge', 'vault_purge_'),
                $pages->pagination($routes['trash']['name'], $page, $this->perPage, $result['total']),
                $this->dashboardRoute(),
            ),
            'items'  => $result['items'],
            'routes' => $routes,
        ]));
    }

    /**
     * Renders and handles the creation form of a new item of the given type.
     */
    #[Route(path: '/tools/vault/items/new/{type}', name: 'nowo_vault_item_new', requirements: ['type' => '[a-z_]+'], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_new'], methods: ['GET', 'POST'])]
    public function newItem(Request $request, string $type): Response
    {
        $this->denyUnlessFeature('create');

        $itemType = VaultItemType::tryFrom($type);
        if ($itemType === null) {
            throw $this->createNotFoundException('Unknown vault item type.');
        }

        /** @var UserInterface $user */
        $user         = $this->getUser();
        $folders      = $this->folderService->listForCreator($user);
        $data         = new VaultItemFormData($itemType);
        $data->folder = $this->resolveFolderForUser(
            $user,
            $request->query->getString('folder') ?: null,
        );
        $form = $this->createForm(VaultItemFormType::class, $data, [
            'folders'         => $folders,
            'password_policy' => $itemType === VaultItemType::Login ? $this->passwordPolicyResolver?->forOwner(VaultOwner::user($user)) : null,
        ]);
        $form->handleRequest($request);
        // 2.12.0: a dialog request (UiKit remote form, `X-Nowo-Dialog` or the configured header) gets the fragment.
        $dialog = $this->dialog()->isDialog($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $payload = $this->mergeAttachmentIntoPayload($data->toPayload(), $itemType, $request);
            try {
                // 1.20: the item and its tags in one transaction (a failed tag save leaves no item without its tags).
                $this->inWriteUnit(function () use ($itemType, $data, $user, $payload): void {
                    $item = $this->itemCreator->create(
                        $itemType,
                        $data->title,
                        $user,
                        $payload,
                        $data->folder,
                    );
                    $this->tagService->syncItemTags($item, $user, $data->tags);
                });
            } catch (VaultItemCreateDeniedException) {
                // 2.5.0: ITEM_CREATE_CHECK refused it (e.g. the plan's item limit): the form again, 422, nothing saved.
                $form->addError(new FormError($this->translator->trans('vault.flash.item_create_denied', [], 'NowoVaultBundle')));

                return $this->renderItemPage($form, $itemType, null, false, false, $folders, $data->folder?->getId(), dialog: $dialog);
            }

            $this->addFlash('success', $this->translator->trans('vault.flash.item_created', [], 'NowoVaultBundle'));

            return $this->redirectAfterSave($request, $this->itemsUrl($data->folder));
        }

        return $this->renderItemPage($form, $itemType, null, false, false, $folders, $data->folder?->getId(), dialog: $dialog);
    }

    /**
     * Renders and handles the edit form of an item (read-only when the user may only view it).
     */
    #[Route(path: '/tools/vault/items/{id}/edit', name: 'nowo_vault_item_edit', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_edit'], methods: ['GET', 'POST'])]
    public function editItem(Request $request, string $id): Response
    {
        return $this->renderItemForm($request, $id, viewMode: false);
    }

    /**
     * Renders an item in read-only view mode.
     */
    #[Route(path: '/tools/vault/items/{id}', name: 'nowo_vault_item_view', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_view'], methods: ['GET'])]
    public function viewItem(Request $request, string $id): Response
    {
        return $this->renderItemForm($request, $id, viewMode: true);
    }

    /**
     * @param bool $dialog 2.12.0: render the dialog fragment (`_item_form_dialog.html.twig`) instead of the page
     * @param string|null $rootError 2.12.0: an error of the whole form (the edit conflict inside a dialog)
     */
    private function renderItemForm(?Request $request, string $id, bool $viewMode, ?bool $dialog = null, ?string $rootError = null): Response
    {
        $dialog ??= $request instanceof Request && $this->dialog()->isDialog($request);
        $this->denyUnlessFeature('access');

        $item = $this->findItemOr404($id);
        // 2.7 (item pages on a host mount): the item must belong to the scope the mount resolved, else it is not found
        // (no IDOR across scopes; the scope never comes from the query string).
        if ($request?->attributes->has(VaultScopeUrlGenerator::MOUNT_ATTRIBUTE) === true && $item->getOwnerScope() !== $request->attributes->get('scope')) {
            throw $this->createNotFoundException('Vault item not found.');
        }

        /** @var UserInterface $user */
        $user = $this->getUser();

        if ($viewMode) {
            $this->denyUnlessItemAccess($item, VaultAccessAction::View);
            $readOnly = true;
        } else {
            $readOnly = $this->accessGuard->isItemReadOnly($user, $item);

            if ($readOnly) {
                $this->denyUnlessItemAccess($item, VaultAccessAction::View);
            } else {
                $this->denyUnlessItemAccess($item, VaultAccessAction::Edit);
            }
        }

        // 1.16.0: the folder and tag choices are the item owner's (the user's, or the scope's).
        $scope        = $item->getOwnerScope();
        $folders      = $scope !== null ? $this->folderService->listForScope($scope) : $this->folderService->listForCreator($user);
        $payload      = $this->cryptographer->decrypt($item->getCiphertext());
        $data         = VaultItemFormData::fromPayload($item->getItemType(), $payload);
        $data->title  = $item->getTitle();
        $data->folder = $item->getFolder();
        $data->tags   = $item->getTagNames();
        // Rename-free organisation (folder, tags, catalogue visibility) belongs to the owner: the personal owner, or a
        // scope member with admin on the item (a write grantee changes the content only; SEC-004 M1, L1, L2).
        $canOrganise = $scope !== null ? $this->accessGuard->canAccessItem($user, $item, VaultAccessAction::Share) : $item->getOwner()->isUser($user);
        if ($scope !== null) {
            // SEC-004 FQ-L4 / FQ-I12: folder names are scope metadata. Without the right to organise, only the current
            // folder; with it, the folders the member may use (all with a baseline, else those of visible items and
            // those they may Share), always with the current one.
            $folders = $canOrganise && $this->scopeItemLister instanceof VaultScopeItemLister ? $this->scopeItemLister->visibleFolders($user, $scope, $folders) : [];
            $current = $item->getFolder();
            if ($current instanceof VaultFolder && !in_array($current, $folders, true)) {
                $folders[] = $current;
            }
        }
        $data->catalogueHidden = $item->isCatalogueHidden();
        // 1.15.2: no decrypted secret reaches the page HTML; each one is revealed on demand (revealItemField()).
        $data->clearSecrets();
        $storedSecrets = VaultItemFormData::storedSecretFields($item->getItemType(), $payload);

        $form = $this->createForm(VaultItemFormType::class, $data, [
            'folders'              => $folders,
            'stored_secret_fields' => $storedSecrets,
            'allow_secret_clear'   => !$viewMode && !$readOnly,
            // 1.18.0 (A3): no strength meter where the password cannot be changed (view page, read-only grant).
            'strength_meter'  => !$viewMode && !$readOnly,
            'scope_item'      => $scope !== null && $canOrganise,
            'password_policy' => $item->getItemType() === VaultItemType::Login ? $this->passwordPolicyResolver?->forOwner($item->getOwner()) : null,
            // 1.20: a save refuses to overwrite a change saved after the page was opened (409, VAULT_ITEM_CHANGED).
            'edit_token' => !$viewMode && !$readOnly ? VaultItemEditToken::of($item) : null,
        ]);

        if ($rootError !== null) {
            $form->addError(new FormError($rootError));
        }

        if (!$viewMode && $request instanceof Request) {
            $form->handleRequest($request);
        }

        if (!$viewMode && $form->isSubmitted() && $readOnly) {
            throw $this->createAccessDeniedException();
        }

        if (!$viewMode && $request instanceof Request && $form->isSubmitted() && $form->isValid()) {
            $cleared = $form->has('clearSecrets') ? $form->get('clearSecrets')->getData() : [];
            $cleared = is_array($cleared) ? array_values(array_filter($cleared, is_string(...))) : [];
            $token   = $form->has(VaultItemFormType::EDIT_TOKEN_FIELD) ? $form->get(VaultItemFormType::EDIT_TOKEN_FIELD)->getData() : null;

            try {
                // 1.20 (REQ-RUNTIME-003): one transaction with the item row locked. A concurrent save waits, then sees
                // the committed row: its stored secrets are kept from that row (never from this page's older read),
                // and a page opened before that save is refused instead of overwriting it.
                $this->inWriteUnit(function () use ($item, $data, $request, $cleared, $token, $canOrganise, $scope, $user): void {
                    // 2.9.0: a new folder's row first, then the item's, as every other move does; the other way round two
                    // moves could wait for each other.
                    if ($canOrganise && $data->folder instanceof VaultFolder && $data->folder->getId() !== $item->getFolder()?->getId()) {
                        $this->writeUnit?->lockForUpdate($data->folder);
                    }
                    $this->writeUnit?->lockForUpdate($item);
                    if (is_string($token) && $token !== '' && !hash_equals(VaultItemEditToken::of($item), $token)) {
                        throw new VaultItemChangedException();
                    }

                    $stored     = $this->cryptographer->decrypt($item->getCiphertext());
                    $newPayload = VaultItemFormData::keepStoredSecrets($item->getItemType(), $data->toPayload(), $stored, $cleared);
                    $newPayload = $this->mergeAttachmentIntoPayload($newPayload, $item->getItemType(), $request, $stored);
                    // Folder and tags are the owner's organisation: a grantee with Write may change the content only (a
                    // folder move was a privilege escalation path, SEC-004 M1; the editor's folders / tags replaced the
                    // owner's, L1/L2).
                    $this->itemUpdater->update($item, $data->title, $newPayload, $canOrganise ? $data->folder : $item->getFolder(), $user, $canOrganise && VaultTagService::changesTags($item, $data->tags) ? [VaultItemChangeEvent::FIELD_TAGS] : []);
                    if ($canOrganise) {
                        if ($scope !== null) {
                            $item->setCatalogueHidden($data->catalogueHidden);
                        }
                        $this->tagService->syncItemTags($item, $user, $data->tags);
                    }
                });
            } catch (VaultItemChangedException) {
                return $this->itemChangedResponse($id, $dialog);
            }

            $this->addFlash('success', $this->translator->trans('vault.flash.item_updated', [], 'NowoVaultBundle'));

            if ($scope !== null && isset($this->routes()['scope_items'])) {
                // 2.7: back to the scope list on its host mount when one serves the scope.
                return $this->redirectAfterSave($request, $this->scopeUrlGenerator($this->scopeUrls)->generate($this->routes(), 'scope_items', $scope));
            }

            return $this->redirectAfterSave($request, $this->itemsUrl($canOrganise ? $data->folder : null));
        }

        $hasAttachment = is_string($payload['attachmentContent'] ?? null) && $payload['attachmentContent'] !== '';

        return $this->renderItemPage($form, $item->getItemType(), $item, $readOnly, $viewMode, $folders, $item->getFolder()?->getId(), $storedSecrets, $hasAttachment, $scope, $dialog);
    }

    /**
     * Returns one decrypted field of an item as JSON (POST + CSRF, View access, rate limited): the only way a secret
     * reaches the manage UI since 1.15.2. Since 1.16.0 the body (or query) may carry `purpose=copy` (ITEM_COPIED instead
     * of ITEM_REVEALED), the field veto ITEM_FIELD_REVEAL_CHECK applies, and the JSON is the ZK-ready envelope
     * `{"item", "field", "purpose", "encoding": "plain", "value"}` (clients must switch on `encoding`).
     */
    #[Route(path: '/tools/vault/items/{id}/reveal/{field}', name: 'nowo_vault_item_reveal', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT, 'field' => '[a-zA-Z]{1,32}'], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_reveal'], methods: ['POST'])]
    public function revealItemField(Request $request, string $id, string $field): JsonResponse
    {
        $this->denyUnlessFeature('access');
        $this->denyUnlessValidCsrf('vault_reveal_' . $id, $request);
        $this->profiler?->disable();

        $item = $this->findItemOr404($id);
        $this->denyUnlessItemAccess($item, VaultAccessAction::View);

        /** @var UserInterface $user */
        $user    = $this->getUser();
        $purpose = $this->requestedPurpose($request);

        try {
            $value = ($this->fieldRevealer ?? new VaultFieldRevealer($this->cryptographer, $this->eventDispatcher ?? new EventDispatcher(), null, $this->secretAccessRateLimiter))->reveal($user, $item, $field, $purpose);
        } catch (VaultRevealRefusedException $exception) {
            return $this->revealRefused($exception);
        } catch (VaultDecryptionFailedException $exception) {
            return $this->sensitive(new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE));
        }

        return $this->sensitive(new JsonResponse([
            'item'     => $item->getId(),
            'field'    => $field,
            'purpose'  => $purpose,
            'encoding' => 'plain',
            'value'    => $value->get(),
        ]));
    }

    /**
     * `purpose` of a reveal request: `copy`, else `reveal` (form body, JSON body or query string).
     */
    private function requestedPurpose(Request $request): string
    {
        $decoded = json_decode($request->getContent(), true);
        $purpose = $request->request->getString('purpose') ?: (is_array($decoded) && is_string($decoded['purpose'] ?? null) ? $decoded['purpose'] : $request->query->getString('purpose'));

        return $purpose === VaultItemRevealedEvent::PURPOSE_COPY ? VaultItemRevealedEvent::PURPOSE_COPY : VaultItemRevealedEvent::PURPOSE_REVEAL;
    }

    /**
     * 1.20: the edit page of the current item, 409 with `X-Error-Code: VAULT_ITEM_CHANGED`, after a save refused because
     * someone else saved the item after the page was opened (nothing of this save was written).
     *
     * 2.12.0, inside a dialog: 422 (UiKit re-renders only 422 / 200 fragments), the message as a root form error instead
     * of a flash (a flash would show on the next page load), the current item and a new edit token; the same header.
     */
    private function itemChangedResponse(string $id, bool $dialog = false): Response
    {
        $message = $this->translator->trans('vault.flash.item_changed', [], 'NowoVaultBundle');
        if (!$dialog) {
            $this->addFlash('error', $message);
        }
        $response = $this->renderItemForm(null, $id, false, $dialog, $dialog ? $message : null);
        // @igor-ignore - Fresh per-request Response built just above; not shared worker state.
        $response->setStatusCode($dialog ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_CONFLICT);
        // @igor-ignore - Fresh per-request Response built just above; not shared worker state.
        $response->headers->set(VaultConflictListener::ERROR_CODE_HEADER, VaultItemChangedException::CODE);

        return $response;
    }

    /**
     * Renders the item form page (create, edit, read-only view).
     *
     * @param FormInterface<VaultItemFormData> $form
     * @param list<VaultFolder> $folders
     * @param list<string> $revealFields secret payload keys with a stored value (the reveal buttons)
     */
    private function renderItemPage(FormInterface $form, VaultItemType $itemType, ?VaultItem $item, bool $readOnly, bool $viewMode, array $folders, ?string $activeFolder, array $revealFields = [], bool $hasAttachment = false, ?string $scope = null, bool $dialog = false): Response
    {
        $routes = $this->routes();
        $pages  = $this->pages();
        $view   = $form->createView();

        // 2.12.0: the same view model and variables for the page and the dialog fragment (no more secrets in either).
        return $this->dialog()->fragment($this->renderForm($form, $this->itemFormTemplate($dialog), $pages->context([
            'page'                    => $pages->itemForm($routes, $view, $itemType, $item, $readOnly, $activeFolder, $this->tagInputEnabled ? [VaultPages::ITEM_FORM_THEME] : [], $scope !== null && isset($routes['scope_items']) ? $this->scopeUrlGenerator($this->scopeUrls)->generate($routes, 'scope_items', $scope) : null),
            'form'                    => $view,
            'itemType'                => $itemType,
            'item'                    => $item,
            'readOnly'                => $readOnly,
            'viewMode'                => $viewMode,
            'folders'                 => $folders,
            'routes'                  => $routes,
            'passwordStrengthEnabled' => $this->passwordStrengthEnabled && !$readOnly && !$viewMode,
            'tagInputEnabled'         => $this->tagInputEnabled,
            'activeFolder'            => $activeFolder,
            'revealFields'            => $revealFields,
            'revealAutoHideSeconds'   => $this->revealAutoHideSeconds,
            // 1.16.0: a document item with a stored attachment gets a Download button (item_attachment route).
            'hasAttachment' => $hasAttachment,
            // 2.7: a scope item's page carries its scope (the owner context slot of the scope pages).
            'scope' => $scope,
        ] + VaultPages::itemDialogVariables($dialog))));
    }

    /**
     * 2.12.0: `web_ui.templates.item_form_dialog` for a dialog request, else `web_ui.templates.item_form`.
     */
    private function itemFormTemplate(bool $dialog): string
    {
        $templates = $this->templates();

        return $dialog ? ($templates['item_form_dialog'] ?? VaultPages::TEMPLATES['item_form_dialog']) : $templates['item_form'];
    }

    /**
     * 2.12.0: UiKit's remote dialog responder (the container's, which honours the configured header names; the
     * defaults on a hand-built controller). Stateless.
     */
    private function dialog(): RemoteDialogResponder
    {
        return $this->remoteDialog ?? new RemoteDialogResponder();
    }

    /**
     * 2.12.0: after a save, 303 to `$url` for the page, 204 + `X-Nowo-Redirect` for a dialog request (both with `Vary`).
     * `$url` is always generated by the router or the scope URL generator (never read from the request). The save is
     * committed: this never throws ({@see VaultSaveRedirect}: the page follows any generated URL as before 2.12, the
     * dialog only a same-origin path, else the vault index).
     */
    private function redirectAfterSave(Request $request, string $url): Response
    {
        return VaultSaveRedirect::after($this->dialog(), $request, $url, $this->generateUrl($this->routes()['index']['name']));
    }

    /**
     * Revokes one grant of an item (CSRF protected).
     */
    #[Route(path: '/tools/vault/items/{id}/grants/{grantId}/revoke', name: 'nowo_vault_item_grant_revoke', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT, 'grantId' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_grant_revoke'], methods: ['POST'])]
    public function revokeItemGrant(Request $request, string $id, string $grantId): RedirectResponse
    {
        $this->denyUnlessSharingEnabled();
        $this->denyUnlessFeature('access');
        $this->denyUnlessValidCsrf('vault_revoke_grant_' . $grantId, $request);

        $item = $this->findItemOr404($id, allowTrashed: true);
        $this->denyUnlessItemAccess($item, VaultAccessAction::Share);
        /** @var UserInterface $user */
        $user = $this->getUser();

        $grant = $this->grantService->findById($grantId);
        if (!$grant instanceof VaultGrant || $grant->getResourceType() !== VaultResourceType::Item || $grant->getResourceId() !== $item->getId()) {
            throw $this->createNotFoundException('Grant not found.');
        }

        $this->revokeGrant($user, $grant);
        $this->addFlash('success', $this->translator->trans('vault.flash.grant_revoked', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['item_share']['name'], ['id' => $item->getId()]);
    }

    /**
     * Revokes one grant of a folder (CSRF protected).
     */
    #[Route(path: '/tools/vault/folders/{id}/grants/{grantId}/revoke', name: 'nowo_vault_folder_grant_revoke', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT, 'grantId' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'folder_grant_revoke'], methods: ['POST'])]
    public function revokeFolderGrant(Request $request, string $id, string $grantId): RedirectResponse
    {
        $this->denyUnlessSharingEnabled();
        $this->denyUnlessFeature('access');
        $this->denyUnlessValidCsrf('vault_revoke_grant_' . $grantId, $request);

        $folder = $this->findFolderOr404($id, allowTrashed: true);
        $this->denyUnlessFolderAccess($folder, VaultAccessAction::Share);
        /** @var UserInterface $user */
        $user = $this->getUser();

        $grant = $this->grantService->findById($grantId);
        if (!$grant instanceof VaultGrant || $grant->getResourceType() !== VaultResourceType::Folder || $grant->getResourceId() !== $folder->getId()) {
            throw $this->createNotFoundException('Grant not found.');
        }

        $this->revokeGrant($user, $grant);
        $this->addFlash('success', $this->translator->trans('vault.flash.grant_revoked', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['items']['name'], ['folder' => $folder->getId()]);
    }

    /**
     * Moves an item to the trash (CSRF protected).
     */
    #[Route(path: '/tools/vault/items/{id}/trash', name: 'nowo_vault_item_trash', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_trash'], methods: ['POST'])]
    public function trashItem(Request $request, string $id): RedirectResponse
    {
        $this->denyUnlessFeature('revoke');
        $this->denyUnlessValidCsrf('vault_trash_' . $id, $request);

        $item = $this->findItemOr404($id);
        $this->denyUnlessItemAccess($item, VaultAccessAction::Delete);
        $this->trashService->moveItemToTrash($item, $this->getUser());
        $this->addFlash('success', $this->translator->trans('vault.flash.item_trashed', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['items']['name']);
    }

    /**
     * Restores a trashed item (CSRF protected).
     */
    #[Route(path: '/tools/vault/items/{id}/restore', name: 'nowo_vault_item_restore', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_restore'], methods: ['POST'])]
    public function restoreItem(Request $request, string $id): RedirectResponse
    {
        $this->denyUnlessFeature('revoke');
        $this->denyUnlessValidCsrf('vault_restore_' . $id, $request);

        $item = $this->findItemOr404($id, allowTrashed: true);
        $this->denyUnlessItemAccess($item, VaultAccessAction::Restore);
        $this->trashService->restoreItem($item, $this->getUser());
        $this->addFlash('success', $this->translator->trans('vault.flash.item_restored', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['trash']['name']);
    }

    /**
     * Permanently deletes a trashed item (CSRF protected).
     */
    #[Route(path: '/tools/vault/items/{id}/purge', name: 'nowo_vault_item_purge', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_purge'], methods: ['POST'])]
    public function purgeItem(Request $request, string $id): RedirectResponse
    {
        $this->denyUnlessFeature('revoke');
        $this->denyUnlessValidCsrf('vault_purge_' . $id, $request);

        $item = $this->findItemOr404($id, allowTrashed: true);
        $this->denyUnlessItemAccess($item, VaultAccessAction::Purge);
        $this->trashService->purgeItem($item, $this->getUser());
        $this->addFlash('success', $this->translator->trans('vault.flash.item_purged', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['trash']['name']);
    }

    /**
     * Creates a folder for the current user (CSRF protected).
     */
    #[Route(path: '/tools/vault/folders', name: 'nowo_vault_folder_create', options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'folder_create'], methods: ['POST'])]
    public function createFolder(Request $request): RedirectResponse
    {
        $this->denyUnlessFeature('create');
        $this->denyUnlessValidCsrf('vault_folder_create', $request);

        $name = trim($request->request->getString('name'));
        if ($name === '') {
            $this->addFlash('error', $this->translator->trans('vault.flash.folder_name_required', [], 'NowoVaultBundle'));

            return $this->redirectToRoute($this->routes()['items']['name']);
        }

        /** @var UserInterface $user */
        $user = $this->getUser();
        $this->folderService->create($name, $user);
        $this->addFlash('success', $this->translator->trans('vault.flash.folder_created', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['items']['name']);
    }

    /**
     * Renders and handles the share form of an item.
     */
    #[Route(path: '/tools/vault/items/{id}/share', name: 'nowo_vault_item_share', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'item_share'], methods: ['GET', 'POST'])]
    public function shareItem(Request $request, string $id): Response
    {
        $this->denyUnlessSharingEnabled();
        $this->denyUnlessFeature('access');

        $item = $this->findItemOr404($id);
        $this->denyUnlessItemAccess($item, VaultAccessAction::Share);

        /** @var UserInterface $user */
        $user      = $this->getUser();
        $grantList = $this->grantListResolver->resolveForItem($user, $item);
        $data      = new VaultShareFormData();
        $form      = $this->createShareForm($grantList, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->applyShareGrant($grantList, $data, $user, VaultResourceType::Item, $item->getId())) {
            return $this->redirectToRoute($this->routes()['item_share']['name'], ['id' => $item->getId()]);
        }

        $backParams = $item->getFolder() instanceof VaultFolder ? ['folder' => $item->getFolder()->getId()] : [];

        return $this->renderSharePage(
            form: $form,
            resourceLabel: $item->getTitle(),
            grants: $this->grantService->listForResource(VaultResourceType::Item, $item->getId()),
            resourceId: $item->getId(),
            grantRevokeRoute: $this->routes()['item_grant_revoke']['name'],
            grantList: $grantList,
            backRoute: $this->routes()['items']['name'],
            backParams: $backParams,
        );
    }

    /**
     * Renders and handles the share form of a folder.
     */
    #[Route(path: '/tools/vault/folders/{id}/share', name: 'nowo_vault_folder_share', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'folder_share'], methods: ['GET', 'POST'])]
    public function shareFolder(Request $request, string $id): Response
    {
        $this->denyUnlessSharingEnabled();
        $this->denyUnlessFeature('access');

        $folder = $this->findFolderOr404($id);
        $this->denyUnlessFolderAccess($folder, VaultAccessAction::Share);

        /** @var UserInterface $user */
        $user      = $this->getUser();
        $grantList = $this->grantListResolver->resolveForFolder($user, $folder);
        $data      = new VaultShareFormData();
        $form      = $this->createShareForm($grantList, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->applyShareGrant($grantList, $data, $user, VaultResourceType::Folder, $folder->getId())) {
            return $this->redirectToRoute($this->routes()['items']['name'], ['folder' => $folder->getId()]);
        }

        return $this->renderSharePage(
            form: $form,
            resourceLabel: $folder->getName(),
            grants: $this->grantService->listForResource(VaultResourceType::Folder, $folder->getId()),
            resourceId: $folder->getId(),
            grantRevokeRoute: $this->routes()['folder_grant_revoke']['name'],
            grantList: $grantList,
            backRoute: $this->routes()['items']['name'],
            backParams: ['folder' => $folder->getId()],
        );
    }

    /**
     * Moves a folder to the trash and detaches its items (CSRF protected).
     */
    #[Route(path: '/tools/vault/folders/{id}/trash', name: 'nowo_vault_folder_trash', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'folder_trash'], methods: ['POST'])]
    public function trashFolder(Request $request, string $id): RedirectResponse
    {
        $this->denyUnlessFeature('revoke');
        $this->denyUnlessValidCsrf('vault_folder_trash_' . $id, $request);

        $folder = $this->findFolderOr404($id);
        $this->denyUnlessFolderAccess($folder, VaultAccessAction::Delete);
        // 1.20: the items leave the folder and the folder goes to the trash in one transaction.
        $detached = $this->inWriteUnit(fn (): int => $this->trashService->moveFolderToTrash($folder, $this->getUser()));
        $flashKey = $detached > 0 ? 'vault.flash.folder_trashed_items_detached' : 'vault.flash.folder_trashed';
        $this->addFlash('success', $this->translator->trans($flashKey, ['%count%' => $detached], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['items']['name']);
    }

    /**
     * Deletes one of the user's tags (CSRF protected).
     */
    #[Route(path: '/tools/vault/tags/{id}/delete', name: 'nowo_vault_tag_delete', requirements: ['id' => VaultRouteLoader::UUID_REQUIREMENT], options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'tag_delete'], methods: ['POST'])]
    public function deleteTag(Request $request, string $id): RedirectResponse
    {
        $this->denyUnlessFeature('list');

        $this->denyUnlessValidCsrf('vault_tag_delete_' . $id, $request);

        /** @var UserInterface $user */
        $user = $this->getUser();

        try {
            $this->tagService->deleteForCreator($user, $id);
        } catch (InvalidArgumentException) {
            throw $this->createNotFoundException('Tag not found.');
        }

        $this->addFlash('success', $this->translator->trans('vault.flash.tag_deleted', [], 'NowoVaultBundle'));

        return $this->redirectToRoute($this->routes()['items']['name'], $this->itemsListRedirectParams($request, $id));
    }

    /**
     * POST: generates a password with the submitted options and returns it as JSON (CSRF protected). GET (owner rule
     * 2026-11-23, every dialog loads its content on demand): the password generator dialog, a fragment for UiKit's remote
     * dialog (`X-Nowo-Dialog: 1`) with a first password already generated; any other GET goes to the vault home.
     */
    #[Route(path: '/tools/vault/password/generate', name: 'nowo_vault_password_generate', options: [VaultRouteLoader::ROUTE_KEY_OPTION => 'password_generate'], methods: ['GET', 'POST'])]
    public function generatePassword(Request $request): Response
    {
        $this->denyUnlessFeature('access');

        if ($request->isMethod(Request::METHOD_GET)) {
            return $this->passwordGeneratorDialog($request);
        }

        $this->denyUnlessValidCsrf('vault_password_generate', $request);

        /** @var array<string, mixed> $body */
        $body     = json_decode($request->getContent(), true) ?? $request->request->all();
        $options  = PasswordGeneratorOptions::fromArray($body);
        $password = $this->passwordGenerator->generate($options);

        return new JsonResponse([
            'password' => $password,
            'strength' => $this->passwordGenerator->estimateStrength($password),
        ]);
    }

    private function passwordGeneratorDialog(Request $request): Response
    {
        $responder = $this->dialog();
        if (!$responder->isDialog($request)) {
            return $this->redirectToRoute($this->routes()['index']['name']);
        }

        $password = $this->passwordGenerator->generate(PasswordGeneratorOptions::fromArray(['mode' => 'characters', 'length' => 20]));
        $response = $this->render('@NowoVaultBundle/vault/_password_generator.html.twig', [
            'generatorForm' => $this->createForm(VaultPasswordGeneratorType::class)->createView(),
            'password'      => $password,
            'strength'      => $this->passwordGenerator->estimateStrength($password),
            'routes'        => $this->routes(),
            'bundle'        => VaultPages::BUNDLE,
        ]);

        return $responder->fragment($response);
    }

    /**
     * @param bool $allowTrashed only restore / purge / grant revocation act on trashed items; every other action answers
     *                           404 for them (a trashed item must not stay viewable, editable or shareable by id)
     */
    private function findItemOr404(string $id, bool $allowTrashed = false): VaultItem
    {
        $item = $this->itemRepository->findById($id);
        if (!$item instanceof VaultItem || (!$allowTrashed && $item->isDeleted())) {
            throw $this->createNotFoundException('Vault item not found.');
        }

        return $item;
    }

    /**
     * @param bool $allowTrashed only grant revocation acts on trashed folders
     */
    private function findFolderOr404(string $id, bool $allowTrashed = false): VaultFolder
    {
        $folder = $this->folderService->find($id);
        if (!$folder instanceof VaultFolder || (!$allowTrashed && $folder->isDeleted())) {
            throw $this->createNotFoundException('Vault folder not found.');
        }

        return $folder;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $existing
     *
     * @return array<string, mixed>
     */
    private function mergeAttachmentIntoPayload(
        array $payload,
        VaultItemType $type,
        Request $request,
        array $existing = [],
    ): array {
        if (!in_array($type, VaultItemType::documentTypes(), true)) {
            return $payload;
        }

        /** @var UploadedFile|null $file */
        $file = $request->files->get('attachment');
        if (!$file instanceof UploadedFile) {
            if ($existing !== []) {
                $payload['attachmentName']    = $existing['attachmentName'] ?? null;
                $payload['attachmentContent'] = $existing['attachmentContent'] ?? null;
            }

            return $payload;
        }

        if ($file->getSize() > $this->maxAttachmentBytes()) {
            throw $this->createAccessDeniedException('Attachment too large.');
        }

        $content                      = $file->getContent();
        $payload['attachmentName']    = $file->getClientOriginalName();
        $payload['attachmentContent'] = base64_encode($content);

        return $payload;
    }

    private function denyUnlessFolderAccess(VaultFolder $folder, VaultAccessAction $action): void
    {
        $user = $this->getUser();
        if (!$user instanceof UserInterface || !$this->accessGuard->canAccessFolder($user, $folder, $action)) {
            throw $this->resourceDenied('Vault folder not found.');
        }
    }

    private function denyUnlessItemAccess(VaultItem $item, VaultAccessAction $action): void
    {
        $user = $this->getUser();
        if (!$user instanceof UserInterface || !$this->accessGuard->canAccessItem($user, $item, $action)) {
            throw $this->resourceDenied('Vault item not found.');
        }
    }

    /**
     * Permission denial on an item or folder (and its grants, attachment and fields): 403, or 404 with
     * security.deny_status: 404 so an id never confirms that the resource exists.
     */
    private function resourceDenied(string $notFoundMessage): HttpException|AccessDeniedException
    {
        return $this->denyStatus === Response::HTTP_NOT_FOUND
            ? $this->createNotFoundException($notFoundMessage)
            : $this->createAccessDeniedException();
    }

    /**
     * Throws AccessDenied unless the access checker grants the feature to the current user.
     *
     * @param 'access'|'create'|'list'|'revoke' $feature
     */
    private function denyUnlessFeature(string $feature): void
    {
        if ($this->allowUnauthenticated) {
            return;
        }

        $user = $this->getUser();

        $allowed = match ($feature) {
            'access' => $this->accessChecker->canAccess($user instanceof UserInterface ? $user : null),
            'create' => $this->accessChecker->canCreate($user instanceof UserInterface ? $user : null),
            'list'   => $this->accessChecker->canList($user instanceof UserInterface ? $user : null),
            'revoke' => $this->accessChecker->canRevoke($user instanceof UserInterface ? $user : null),
            // No default arm: an unknown feature name is a programming error (UnhandledMatchError), never an allow.
        };

        if (!$allowed) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * The items list URL (in the folder, when given).
     */
    private function itemsUrl(?VaultFolder $folder): string
    {
        return $this->generateUrl(
            $this->routes()['items']['name'],
            $folder instanceof VaultFolder ? ['folder' => $folder->getId()] : [],
        );
    }

    /**
     * @return array<string, string>
     */
    private function itemsListRedirectParams(Request $request, ?string $excludeTagId = null): array
    {
        $params = [];
        $folder = $request->request->getString('folder') ?: $request->query->getString('folder');
        if ($folder !== '') {
            $params['folder'] = $folder;
        }

        $searchQuery = trim($request->request->getString('q') ?: $request->query->getString('q'));
        if ($searchQuery !== '') {
            $params['q'] = $searchQuery;
        }

        $tagId = $request->request->getString('tag') ?: $request->query->getString('tag');
        if ($tagId !== '' && $tagId !== $excludeTagId) {
            $params['tag'] = $tagId;
        }

        return $params;
    }

    private function resolveFolderForUser(UserInterface $user, ?string $folderId): ?VaultFolder
    {
        if ($folderId === null || $folderId === '') {
            return null;
        }

        $folder = $this->folderService->find($folderId);
        if (!$folder instanceof VaultFolder || $folder->isDeleted()) {
            return null;
        }

        if (!$folder->getOwner()->isUser($user)) {
            return null;
        }

        return $folder;
    }

    /**
     * @return FormInterface<VaultShareFormData>
     */
    private function createShareForm(VaultGrantListQueryEvent $grantList, ?VaultShareFormData $data = null): FormInterface
    {
        return $this->createForm(VaultShareType::class, $data ?? new VaultShareFormData(), [
            'grantee_choices' => $grantList->getGrantees(),
            'temporary_ui'    => $this->temporaryGrantsUi,
        ]);
    }

    private function applyShareGrant(
        VaultGrantListQueryEvent $grantList,
        VaultShareFormData $data,
        UserInterface $user,
        VaultResourceType $resourceType,
        string $resourceId,
    ): bool {
        // Sharing with yourself never adds access you should have; without a grantee list it was a way to raise your own
        // permission on a resource you only administer through another grant.
        $isSelf = $data->granteeType === GranteeType::User && $data->granteeId === (string) UserIdResolver::getId($user);
        if ($isSelf || !$grantList->isGranteeAllowed($data->granteeType, $data->granteeId)) {
            $this->addFlash('error', $this->translator->trans('vault.flash.grantee_not_allowed', [], 'NowoVaultBundle'));

            return false;
        }

        try {
            // 1.16.0: grantAs() re-checks Share, the grantee list, scope membership and the temporary-grant rules.
            $this->grantService->grantAs(
                $user,
                $resourceType,
                $resourceId,
                $data->granteeType,
                $data->granteeId,
                $data->permission,
                $this->temporaryGrantsUi ? $data->resolveExpiresAt($this->now()) : null,
            );
        } catch (VaultGrantRefusedException $exception) {
            $key = match ($exception->getReason()) {
                VaultGrantRefusedException::SELF_GRANT, VaultGrantRefusedException::GRANTEE_NOT_ALLOWED, VaultGrantRefusedException::GRANTEE_NOT_IN_SCOPE => 'vault.flash.grantee_not_allowed',
                default                                                                                                                                   => 'vault.flash.grant_refused',
            };
            $this->addFlash('error', $this->translator->trans($key, [], 'NowoVaultBundle'));

            return false;
        }
        $this->addFlash('success', $this->translator->trans('vault.flash.share_created', [], 'NowoVaultBundle'));

        return true;
    }

    /**
     * Revokes a grant on behalf of the user (1.16.0: Share re-checked, conditional delete, GRANT_REVOKED).
     */
    private function revokeGrant(UserInterface $user, VaultGrant $grant): void
    {
        try {
            $this->grantService->revokeAs($user, $grant);
        } catch (VaultGrantRefusedException) {
            throw $this->resourceDenied('Vault item not found.');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }

    /**
     * @param list<VaultGrant> $grants
     * @param array<string, mixed> $backParams
     * @param FormInterface<VaultShareFormData> $form
     */
    private function renderSharePage(
        FormInterface $form,
        string $resourceLabel,
        array $grants,
        string $resourceId,
        string $grantRevokeRoute,
        VaultGrantListQueryEvent $grantList,
        string $backRoute,
        array $backParams,
    ): Response {
        $pages         = $this->pages();
        $view          = $form->createView();
        $now           = $this->now();
        $expiredGrants = [];
        foreach ($grants as $grant) {
            $expiredGrants[$grant->getId()] = !$grant->isActiveAt($now);
        }

        return $this->renderForm($form, $this->templates()['share'], $pages->context([
            'page'        => $pages->share($view, $resourceLabel, $backRoute, $backParams),
            'grantsTable' => $pages->grantsTable($grants, $this->revokeGrantForms($grants, $resourceId, $grantRevokeRoute), $resourceId, $grantRevokeRoute),
            'grants'      => $grants,
            // 1.16.0: grant id => true for an expired, not yet purged grant (it already gives no access).
            'expiredGrants' => $expiredGrants,
            'resourceLabel' => $resourceLabel,
            'granteeLabels' => $grantList->getLabelMap(),
            // 1.15.2: false when no listener lists grantees and unlisted grantees are not allowed (sharing unavailable).
            'sharingAvailable' => $grantList->isSharingAvailable(),
            'routes'           => $this->routes(),
        ]));
    }

    /**
     * One CSRF-only form per row (REQ-TWIG-005): flat {@code _token}, token id {@code <prefix><id>}.
     *
     * @param iterable<VaultFolder|VaultItem|VaultTag> $rows
     * @param array<string, string|null> $hiddenFields
     *
     * @return array<string, FormView>
     */
    private function actionForms(iterable $rows, string $routeKey, string $tokenPrefix, array $hiddenFields = []): array
    {
        $forms = [];
        $route = $this->routes()[$routeKey]['name'];
        foreach ($rows as $row) {
            $id         = $row->getId();
            $forms[$id] = $this->createForm(VaultActionType::class, null, [
                'action'        => $this->generateUrl($route, ['id' => $id]),
                'csrf_token_id' => $tokenPrefix . $id,
                'hidden_fields' => $hiddenFields,
            ])->createView();
        }

        return $forms;
    }

    /**
     * @param list<VaultGrant> $grants
     *
     * @return array<string, FormView>
     */
    private function revokeGrantForms(array $grants, string $resourceId, string $route): array
    {
        $forms = [];
        foreach ($grants as $grant) {
            $grantId         = $grant->getId();
            $forms[$grantId] = $this->createForm(VaultActionType::class, null, [
                'action'        => $this->generateUrl($route, ['id' => $resourceId, 'grantId' => $grantId]),
                'csrf_token_id' => 'vault_revoke_grant_' . $grantId,
            ])->createView();
        }

        return $forms;
    }

    /**
     * @return array<string, array{path: string, name: string}>
     */
    private function routes(): array
    {
        /* @var array<string, array{path: string, name: string}> */
        return $this->runtimeConfig->get()['routes'];
    }

    /**
     * @return array{layout: string, home: string, items: string, item_form: string, item_form_dialog?: string, trash: string, shared: string, share: string, index?: string}
     */
    private function templates(): array
    {
        /* @var array{layout: string, home: string, items: string, item_form: string, item_form_dialog?: string, trash: string, shared: string, share: string, index?: string} */
        return $this->runtimeConfig->get()['templates'];
    }

    /**
     * Renders a page whose form was handled: 422 when it was submitted invalid (as AbstractController::render() does
     * for a FormInterface parameter; the pages receive the FormView inside their view model).
     *
     * @param FormInterface<mixed> $form
     * @param array<string, mixed> $parameters
     */
    private function renderForm(FormInterface $form, string $template, array $parameters): Response
    {
        $status = $form->isSubmitted() && !$form->isValid() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        return $this->render($template, $parameters, new Response(null, $status));
    }

    private function dashboardRoute(): ?string
    {
        $route = $this->runtimeConfig->get()['dashboard_route'];

        return is_string($route) ? $route : null;
    }

    private function maxAttachmentBytes(): int
    {
        return (int) $this->runtimeConfig->get()['max_attachment_bytes'];
    }
}
