<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use InvalidArgumentException;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultFieldRevealCheckEvent;
use Nowo\VaultBundle\Event\VaultFolderChangeEvent;
use Nowo\VaultBundle\Event\VaultItemAccessCheckEvent;
use Nowo\VaultBundle\Event\VaultItemReadOnlyEvent;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Exception\VaultGrantRefusedException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Nowo\VaultBundle\View\VaultGrantView;
use Nowo\VaultBundle\View\VaultItemDetailView;
use Nowo\VaultBundle\View\VaultItemView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

use function array_keys;
use function array_map;
use function array_unique;
use function assert;
use function count;

/**
 * 2.9.0 client services: the origin on every event, the expected owner key and the two kinds of refusal.
 */
#[Group('database')]
final class ClientServicesAccessKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST', 'websites' => ['https://example.com']];

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function variants(): iterable
    {
        yield 'relation mapping' => ['private_relation_new_worker'];
        yield 'id mapping, XML' => ['private_idxml_new_worker'];
    }

    #[Test]
    #[DataProvider('variants')]
    public function everyEventOfACallHasItsOriginAndNothingStays(string $variant): void
    {
        $this->bootClientVariant($variant);
        $own = $this->own('alice');

        $run = function (string $request) use ($own): void {
            $call   = $this->call('alice', $request);
            $folder = $this->clientFolders()->create($call, $own, 'Work');
            self::assertSame($own, $folder->ownerKey);
            self::assertSame('Home', $this->clientFolders()->rename($call, $own, $folder->id, 'Home')->name);
            $item = $this->clientItems()->create($call, $own, VaultItemType::Login, 'Mail', self::PAYLOAD, $folder->id, ['tag ' . $request]);
            self::assertSame([$own, $folder->id, ['tag ' . $request]], [$item->ownerKey, $item->folderId, $item->tagNames]);
            $this->clientItems()->view($call, $own, $item->id);
            self::assertSame('REDACTED-TEST', $this->clientItems()->reveal($call, $own, $item->id, 'password', 'reveal')->get());
            self::assertSame('REDACTED-TEST', $this->clientItems()->reveal($call, $own, $item->id, 'password', 'copy')->get());
            $this->clientItems()->patch($call, $own, $item->id, $item->editToken, VaultItemPatch::none()->withTitle('Mail 2')->withFolder(null));
            $grant = $this->clientGrants()->grantItem($call, $own, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
            $this->clientGrants()->grantItem($call, $own, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Write);
            self::assertCount(1, $this->clientGrants()->listForItem($call, $own, $item->id));
            self::assertTrue($this->clientGrants()->revoke($call, $own, $grant->id));
            $this->clientItems()->moveToTrash($call, $own, $item->id);
            $this->clientItems()->restore($call, $own, $item->id);
            self::assertSame(0, $this->clientFolders()->moveToTrash($call, $own, $folder->id));
            self::assertFalse($this->clientFolders()->restore($call, $own, $folder->id)->isTrashed());
        };

        foreach (['r-A', 'r-B'] as $request) {
            $this->events = [];
            $run($request);
            self::assertNull($this->origins()->current());
            $names = array_unique(array_map(static fn (array $entry): string => $entry[0], $this->events));
            foreach ([VaultEvents::ITEM_ACCESS_CHECK, VaultEvents::ITEM_READ_ONLY_RESOLVE, VaultEvents::FOLDER_ACCESS_CHECK, VaultEvents::ITEM_CREATE_CHECK, VaultEvents::ITEM_FIELD_REVEAL_CHECK, VaultEvents::ITEM_REVEALED, VaultEvents::ITEM_COPIED, VaultEvents::GRANT_LIST_QUERY, VaultEvents::GRANT_POLICY_CHECK, VaultEvents::GRANT_CREATED, VaultEvents::GRANT_UPDATED, VaultEvents::GRANT_REVOKED, VaultEvents::ITEM_CHANGED, VaultEvents::FOLDER_CHANGED, VaultEvents::TAG_CHANGED] as $expected) {
                self::assertContains($expected, $names);
            }
            foreach ($this->events as [$name, $event]) {
                self::assertSame($request, self::originOf($event)?->requestId, $name);
            }
            foreach ($this->eventsNamed(VaultEvents::FOLDER_CHANGED) as $event) {
                assert($event instanceof VaultFolderChangeEvent);
                self::assertSame($this->id('alice'), $event->getActorId());
            }

            // A web page and a 2.1 command in the same process, without a kernel reset, see no origin.
            $this->events = [];
            assert(self::$kernel instanceof VariantKernel);
            $browser = new KernelBrowser(self::$kernel);
            $browser->disableReboot();
            $browser->loginUser($this->users['alice']);
            $browser->request('GET', '/tools/vault/items');
            self::assertSame(200, $browser->getResponse()->getStatusCode());
            $this->items()->create($this->ref('alice'), VaultItemType::SecureNote, 'Web', ['content' => 'x']);
            self::assertNotSame([], $this->eventsNamed(VaultEvents::ITEM_CHANGED));
            self::assertNotSame([], $this->eventsNamed(VaultEvents::ITEM_LIST_QUERY));
            foreach ($this->events as [$name, $event]) {
                self::assertNull(self::originOf($event), $name);
            }
        }
    }

    #[Test]
    public function anExceptionLeavesNoOrigin(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $item  = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'Mail', self::PAYLOAD);
        $fails = static fn (VaultItemAccessCheckEvent $event): never => throw new RuntimeException('listener');
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, $fails);
        $this->assertThrows(RuntimeException::class, fn (): VaultItemDetailView => $this->clientItems()->view($this->call('alice'), $this->own('alice'), $item->id));
        self::assertNull($this->origins()->current());
        $this->dispatcher()->removeListener(VaultEvents::ITEM_ACCESS_CHECK, $fails);

        $this->events = [];
        $this->items()->moveToTrash($this->ref('alice'), $item->id);
        foreach ($this->events as [$name, $event]) {
            self::assertNull(self::originOf($event), $name);
        }
    }

    #[Test]
    #[DataProvider('variants')]
    public function anotherOwnerKeyIsAnsweredLikeAnUnknownId(string $variant): void
    {
        $this->bootClientVariant($variant);
        $alice    = $this->ref('alice');
        $own      = $this->own('alice');
        $folder   = $this->folders()->create($alice, 'Mine');
        $scoped   = $this->folders()->createInScope($alice, 'org-1', 'Ops');
        $trashedF = $this->folders()->create($alice, 'Old');
        $this->folders()->moveToTrash($alice, $trashedF->id);
        $personal = $this->items()->create($alice, VaultItemType::Login, 'P', self::PAYLOAD);
        $shared   = $this->items()->createInScope($alice, 'org-1', VaultItemType::Login, 'S', self::PAYLOAD);
        $trashed  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $this->items()->moveToTrash($alice, $trashed->id);
        $grant       = $this->grants()->grant($alice, VaultResourceType::Item, $personal->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $folderGrant = $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $call        = $this->call('alice');
        $items       = $this->clientItems();
        $folders     = $this->clientFolders();
        $grants      = $this->clientGrants();
        $title       = VaultItemPatch::none()->withTitle('X');

        /** @var array<string, callable(string, string): mixed> $methods method => (owner key, id) */
        $methods = [
            'view'        => static fn (string $key, string $id): mixed => $items->view($call, $key, $id),
            'reveal'      => static fn (string $key, string $id): mixed => $items->reveal($call, $key, $id, 'password', 'reveal'),
            'patch'       => static fn (string $key, string $id): mixed => $items->patch($call, $key, $id, $personal->editToken, $title),
            'trash'       => static fn (string $key, string $id): mixed => $items->moveToTrash($call, $key, $id),
            'restore'     => static fn (string $key, string $id): mixed => $items->restore($call, $key, $id),
            'list grants' => static fn (string $key, string $id): mixed => $grants->listForItem($call, $key, $id),
            'grant'       => fn (string $key, string $id): mixed => $grants->grantItem($call, $key, $id, GranteeType::User, $this->id('carol'), VaultPermission::Read),
        ];
        foreach ($methods as $method => $run) {
            $cases = [
                'scope key for a personal item' => ['scope:org-1', $personal->id],
                'own key for a scope item'      => [$own, $shared->id],
                'key of another person'         => [$this->own('bob'), $personal->id],
                'no key'                        => ['', $personal->id],
                'unknown id'                    => [$own, '7d1e0000-0000-4000-8000-000000000000'],
                'empty id'                      => [$own, ''],
            ];
            if ($method !== 'restore' && $method !== 'trash') {
                $cases['trashed'] = [$own, $trashed->id];
            }
            foreach ($cases as $case => [$key, $id]) {
                $this->assertUnknown(static fn (): mixed => $run($key, $id), $method . ', ' . $case);
            }
        }
        foreach ([
            'other key'    => ['scope:org-1', $grant->id],
            'unknown'      => [$own, '7d1e0000-0000-4000-8000-000000000000'],
            'empty'        => [$own, ''],
            'folder grant' => [$own, $folderGrant->id],
        ] as $case => [$key, $id]) {
            $this->assertUnknown(static fn (): mixed => $grants->revoke($call, $key, $id), 'revoke, ' . $case);
        }
        foreach ([
            'rename'  => static fn (string $key, string $id): mixed => $folders->rename($call, $key, $id, 'X'),
            'trash'   => static fn (string $key, string $id): mixed => $folders->moveToTrash($call, $key, $id),
            'restore' => static fn (string $key, string $id): mixed => $folders->restore($call, $key, $id),
        ] as $method => $run) {
            foreach ([['scope:org-1', $folder->id], [$own, $scoped->id], [$own, 'nope'], [$own, '']] as [$key, $id]) {
                $this->assertUnknown(static fn (): mixed => $run($key, $id), 'folder ' . $method);
            }
        }
        $this->assertUnknown(static fn (): mixed => $folders->rename($call, $own, $trashedF->id, 'X'), 'rename a trashed folder');

        // The vault or folder a new row goes to.
        foreach ([$this->own('bob'), 'user:', 'scope:nope', 'scope:Org-1', 'scope:', 'org-1', ''] as $key) {
            $this->assertUnknown(static fn (): mixed => $items->create($call, $key, VaultItemType::Login, 'N', []), 'create in ' . $key);
            $this->assertUnknown(static fn (): mixed => $folders->create($call, $key, 'N'), 'create folder in ' . $key);
        }
        foreach ([$scoped->id, $trashedF->id, 'nope', ''] as $folderId) {
            $this->assertUnknown(static fn (): mixed => $items->create($call, $own, VaultItemType::Login, 'N', [], $folderId), 'create, folder');
            $this->assertUnknown(static fn (): mixed => $folders->create($call, $own, 'N', $folderId), 'create folder, parent');
            $this->assertUnknown(static fn (): mixed => $items->patch($call, $own, $personal->id, $personal->editToken, VaultItemPatch::none()->withFolder($folderId)), 'patch, folder');
        }
        $this->assertUnknown(static fn (): mixed => $items->create($call, 'scope:org-1', VaultItemType::Login, 'N', [], $folder->id), 'scope item in a personal folder');
        // dave is in the scope but may not create there; erin sees nothing of a folder she has no item in.
        $this->assertThrows(VaultActionForbiddenException::class, fn (): mixed => $items->create($this->call('dave'), 'scope:org-1', VaultItemType::Login, 'N', []));
        $this->assertThrows(VaultActionForbiddenException::class, fn (): mixed => $folders->create($this->call('dave'), 'scope:org-1', 'N'));

        self::assertSame('P', $this->query()->findById($personal->id)?->title);
        self::assertCount(1, $grants->listForItem($call, $own, $personal->id));
    }

    #[Test]
    public function everyMethodWorksInAScope(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $call   = $this->call('alice');
        $scope  = 'scope:org-1';
        $parent = $this->clientFolders()->create($call, $scope, 'Ops');
        $folder = $this->clientFolders()->create($call, $scope, 'Dev', $parent->id);
        self::assertSame([$scope, $parent->id], [$folder->ownerKey, $folder->parentId]);
        $item = $this->clientItems()->create($call, $scope, VaultItemType::Login, 'S', self::PAYLOAD, $folder->id, ['team']);
        self::assertSame([$scope, $folder->id, ['team']], [$item->ownerKey, $item->folderId, $item->tagNames]);
        $moved = $this->clientItems()->patch($call, $scope, $item->id, $item->editToken, VaultItemPatch::none()->withFolder($parent->id));
        self::assertSame($parent->id, $moved->folderId);
        self::assertSame(1, $this->clientFolders()->moveToTrash($call, $scope, $parent->id));

        // A folder the person cannot choose on the page (no baseline, no item in it) is unknown.
        $this->grants()->grant($this->ref('alice'), VaultResourceType::Item, $item->id, GranteeType::User, $this->id('erin'), VaultPermission::Admin);
        $token = $this->clientItems()->view($this->call('erin'), $scope, $item->id)->item->editToken;
        $this->assertUnknown(fn (): mixed => $this->clientItems()->patch($this->call('erin'), $scope, $item->id, $token, VaultItemPatch::none()->withFolder($folder->id)), 'erin');
        $token = $this->clientItems()->patch($call, $scope, $item->id, $token, VaultItemPatch::none()->withFolder($folder->id))->editToken;
        self::assertNull($this->clientItems()->patch($this->call('erin'), $scope, $item->id, $token, VaultItemPatch::none()->withFolder(null))->folderId, 'an Admin grantee of a scope item organises it');
    }

    /**
     * What each person may do with a personal item of alice in one of her folders: bob Read, carol Write through her
     * team, frank Admin through the folder, dave an expired grant, erin nothing.
     */
    #[Test]
    #[DataProvider('variants')]
    public function theTwoRefusalsFollowTheViewRight(string $variant): void
    {
        $this->bootClientVariant($variant);
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'P', self::PAYLOAD, $folder->id, ['t']);
        $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::Team, 'team-1', VaultPermission::Write);
        $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('frank'), VaultPermission::Admin);
        $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('dave'), VaultPermission::Admin);
        $this->sql('UPDATE vault_grants SET expires_at = ? WHERE grantee_id = ?', ['2020-01-01 00:00:00', $this->id('dave')]);

        $expected = [
            //          view   reveal patch  tags   folder patch0 grants grant  trash  restore rename trashF
            'alice' => ['ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok'],
            'bob'   => ['ok', 'ok', 'no', 'no', 'no', 'no', 'no', 'no', 'no', '-', '-', '-'],
            'carol' => ['ok', 'ok', 'ok', 'no', 'no', 'ok', 'no', 'no', 'no', 'ok', '-', '-'],
            'frank' => ['ok', 'ok', 'ok', 'no', 'no', 'ok', 'ok', 'ok', 'ok', 'ok', 'no', 'ok'],
            'dave'  => ['-', '-', '-', '-', '-', '-', '-', '-', '-', '-', '-', '-'],
            'erin'  => ['-', '-', '-', '-', '-', '-', '-', '-', '-', '-', '-', '-'],
        ];
        foreach (array_keys($expected) as $name) {
            $call   = $this->call($name);
            $token  = fn (): string => (string) $this->query()->findById($item->id)?->editToken;
            $seen   = [];
            $checks = [
                fn (): mixed => $this->clientItems()->view($call, $own, $item->id),
                fn (): mixed => $this->clientItems()->reveal($call, $own, $item->id, 'password', 'reveal'),
                fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $token(), VaultItemPatch::none()->withTitle('P ' . $name)->withFields(['username' => $name])),
                fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $token(), VaultItemPatch::none()->withTags(['t', $name])),
                fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $token(), VaultItemPatch::none()->withFolder($folder->id)),
                fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $token(), VaultItemPatch::none()),
                fn (): mixed => $this->clientGrants()->listForItem($call, $own, $item->id),
                fn (): mixed => $this->clientGrants()->grantItem($call, $own, $item->id, GranteeType::Team, 'team-of-' . $name, VaultPermission::Read),
                fn (): mixed => $this->clientItems()->moveToTrash($call, $own, $item->id),
                fn (): mixed => $this->clientItems()->restore($call, $own, $item->id, true),
                fn (): mixed => $this->clientFolders()->rename($call, $own, $folder->id, 'F ' . $name),
                fn (): mixed => $this->clientFolders()->moveToTrash($call, $own, $folder->id),
            ];
            foreach ($checks as $check) {
                $seen[] = $this->outcome($check);
            }
            self::assertSame($expected[$name], $seen, $name);
            // As before for the next person.
            $this->sql('UPDATE vault_folders SET deleted_at = NULL WHERE id = ?', [$folder->id]);
            $this->sql('UPDATE vault_items SET folder_id = ? WHERE id = ?', [$folder->id, $item->id]);
        }
    }

    #[Test]
    public function aReadOnlyItemIsVisibleAndNotEditable(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $own  = $this->own('alice');
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'P', self::PAYLOAD);
        $this->dispatcher()->addListener(VaultEvents::ITEM_READ_ONLY_RESOLVE, static fn (VaultItemReadOnlyEvent $event) => $event->markReadOnly());

        $view = $this->clientItems()->view($this->call('alice'), $own, $item->id);
        self::assertSame([true, false, false, false, false], [$view->canReveal, $view->canEdit, $view->canOrganise, $view->canTrash, $view->canShare]);
        $this->assertThrows(VaultActionForbiddenException::class, fn (): mixed => $this->clientItems()->patch($this->call('alice'), $own, $item->id, $item->editToken, VaultItemPatch::none()->withTitle('X')));
        $this->assertThrows(VaultActionForbiddenException::class, fn (): mixed => $this->clientItems()->moveToTrash($this->call('alice'), $own, $item->id));
        self::assertSame('P', $this->query()->findById($item->id)?->title);
    }

    #[Test]
    public function revealNeedsViewAndKeepsTheVetoOfTheHost(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $own  = $this->own('alice');
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'P', self::PAYLOAD);
        $call = $this->call('alice');

        $this->assertUnknown(fn (): mixed => $this->clientItems()->reveal($this->call('bob'), $own, $item->id, 'password', 'other'), 'access before the purpose');
        self::assertSame([], $this->eventsNamed(VaultEvents::ITEM_FIELD_REVEAL_CHECK), 'the revealer was not asked');
        $this->assertThrows(InvalidArgumentException::class, fn (): mixed => $this->clientItems()->reveal($call, $own, $item->id, 'password', 'other'));
        $this->assertThrows(VaultRevealRefusedException::class, fn (): mixed => $this->clientItems()->reveal($call, $own, $item->id, 'username', 'reveal'));

        $this->clientItems()->reveal($call, $own, $item->id, 'password', 'copy');
        $checks  = $this->eventsNamed(VaultEvents::ITEM_FIELD_REVEAL_CHECK);
        $reveals = $this->eventsNamed(VaultEvents::ITEM_COPIED);
        self::assertCount(1, $reveals);
        self::assertInstanceOf(VaultFieldRevealCheckEvent::class, $checks[count($checks) - 1]);
        self::assertInstanceOf(VaultItemRevealedEvent::class, $reveals[0]);
        self::assertSame(['desktop', 'desktop', 'copy'], [$checks[count($checks) - 1]->getChannel(), $reveals[0]->getChannel(), $reveals[0]->getPurpose()]);

        $this->dispatcher()->addListener(VaultEvents::ITEM_FIELD_REVEAL_CHECK, static function (VaultFieldRevealCheckEvent $event): void {
            if ($event->getClientOrigin() instanceof VaultClientOrigin) {
                $event->deny();
            }
        });
        $this->assertThrows(VaultRevealRefusedException::class, fn (): mixed => $this->clientItems()->reveal($call, $own, $item->id, 'password', 'reveal'));
    }

    #[Test]
    public function trashAndRestoreCanBeRepeated(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $call   = $this->call('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'P', self::PAYLOAD, $folder->id);
        $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);

        $this->events = [];
        self::assertTrue($this->clientItems()->moveToTrash($call, $own, $item->id)->isTrashed());
        self::assertTrue($this->clientItems()->moveToTrash($call, $own, $item->id)->isTrashed());
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_CHANGED));
        // bob can read the active item; the trash is not his to see.
        $this->assertUnknown(fn (): mixed => $this->clientItems()->moveToTrash($this->call('bob'), $own, $item->id), 'bob, trash');
        $this->assertUnknown(fn (): mixed => $this->clientItems()->restore($this->call('bob'), $own, $item->id), 'bob, restore');
        $this->events = [];
        self::assertFalse($this->clientItems()->restore($call, $own, $item->id, true)->isTrashed());
        self::assertFalse($this->clientItems()->restore($call, $own, $item->id)->isTrashed());
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_CHANGED));

        $this->events = [];
        self::assertSame(1, $this->clientFolders()->moveToTrash($call, $own, $folder->id));
        self::assertSame(0, $this->clientFolders()->moveToTrash($call, $own, $folder->id));
        self::assertCount(1, $this->eventsNamed(VaultEvents::FOLDER_CHANGED));
        $this->assertUnknown(fn (): mixed => $this->clientFolders()->moveToTrash($this->call('bob'), $own, $folder->id), 'bob, folder');
        $this->assertUnknown(fn (): mixed => $this->clientFolders()->restore($this->call('bob'), $own, $folder->id), 'bob, folder restore');
        $this->events = [];
        self::assertFalse($this->clientFolders()->restore($call, $own, $folder->id)->isTrashed());
        self::assertFalse($this->clientFolders()->restore($call, $own, $folder->id)->isTrashed());
        self::assertCount(1, $this->eventsNamed(VaultEvents::FOLDER_CHANGED));
        $this->assertThrows(VaultActionForbiddenException::class, fn (): mixed => $this->clientFolders()->moveToTrash($this->call('bob'), $own, $folder->id));
    }

    #[Test]
    public function grantsKeepTheRulesOfTheVault(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $own   = $this->own('alice');
        $item  = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'P', self::PAYLOAD);
        $grant = $this->clientGrants()->grantItem($this->call('alice'), $own, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        self::assertSame([$item->id, $this->id('alice')], [$grant->resourceId, $grant->createdById]);
        $this->assertThrows(VaultGrantRefusedException::class, fn (): VaultGrantView => $this->clientGrants()->grantItem($this->call('alice'), $own, $item->id, GranteeType::User, $this->id('alice'), VaultPermission::Read));
        $this->assertThrows(VaultActionForbiddenException::class, fn (): bool => $this->clientGrants()->revoke($this->call('bob'), $own, $grant->id));
        self::assertCount(1, $this->clientGrants()->listForItem($this->call('alice'), $own, $item->id));
        self::assertTrue($this->clientGrants()->revoke($this->call('alice'), $own, $grant->id));
        $this->assertUnknown(fn (): bool => $this->clientGrants()->revoke($this->call('alice'), $own, $grant->id), 'revoked');
    }

    /**
     * The answer for an unknown id: the same class, message and code, no previous exception, and no change event.
     *
     * @param callable(): mixed $call
     */
    private function assertUnknown(callable $call, string $case): void
    {
        $before = $this->changeCount();
        try {
            $call();
            self::fail($case . ': not refused');
        } catch (VaultAccessDeniedException $exception) {
            $reference = new VaultAccessDeniedException();
            self::assertSame([$reference->getMessage(), $reference->getCode(), null], [$exception->getMessage(), $exception->getCode(), $exception->getPrevious()], $case);
        }
        self::assertSame($before, $this->changeCount(), $case);
        self::assertNull($this->origins()->current(), $case);
    }

    /**
     * @param callable(): mixed $call
     */
    private function outcome(callable $call): string
    {
        try {
            $result = $call();

            return $result instanceof VaultItemView || $result !== null ? 'ok' : 'null';
        } catch (Throwable $exception) {
            return match ($exception::class) {
                VaultActionForbiddenException::class => 'no',
                VaultAccessDeniedException::class    => '-',
                default                              => $exception::class . ' ' . $exception->getMessage(),
            };
        }
    }
}
