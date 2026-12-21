<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemAccessCheckEvent;
use Nowo\VaultBundle\Event\VaultItemListQueryEvent;
use Nowo\VaultBundle\Event\VaultItemListResultEvent;
use Nowo\VaultBundle\ValueObject\VaultUserRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_column;
use function array_combine;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function base64_encode;
use function count;
use function hash;
use function in_array;
use function json_encode;
use function range;
use function sort;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.10.0: what each person reads through the client API in each context, and that no list or item says more.
 */
#[Group('database')]
final class ClientApiReadKernelTest extends KernelTestCase
{
    use ClientApiSupport;

    private const UNKNOWN = '00000000-0000-4000-8000-000000000000';

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function mappings(): iterable
    {
        yield 'user relation' => ['private_relation_new_worker_api'];
        yield 'user id' => ['private_id_new_worker_api'];
    }

    #[Test]
    #[DataProvider('mappings')]
    public function theVaultsOfAContext(string $variant): void
    {
        $this->bootApi($variant);
        $list = fn (string $name, string $context = 'org-1'): array => array_map(static fn (array $vault): array => [$vault['key'], $vault['kind'], $vault['label'], $vault['can']['create']], self::json($this->api($name, 'GET', '/vaults', null, ['X-Org-Id' => $context]))['vaults']);

        self::assertSame([['personal', 'personal', 'Personal', true], ['shared', 'shared', 'Shared with me', false], ['org-1', 'scope', 'Organization One', true]], $list('alice'));
        self::assertSame([['personal', 'personal', 'Personal', false], ['shared', 'shared', 'Shared with me', false], ['org-1', 'scope', 'Organization One', false]], $list('dave'));
        self::assertSame(['personal', 'shared'], array_column($list('bob'), 0), 'not a member of the scope');
        self::assertSame([['shared', 'shared', 'Shared with me', false]], $list('alice', 'org-2'));
    }

    #[Test]
    #[DataProvider('mappings')]
    public function eachListShowsOneVaultOnly(string $variant): void
    {
        $this->bootApi($variant);
        $own    = $this->login('alice', 'Own');
        $bobs   = $this->login('bob', 'Of Bob');
        $scoped = $this->scopeItem('alice', 'Scoped');
        $this->shareItem('bob', $bobs, 'alice');
        $this->shareItem('alice', $scoped, 'erin');
        $this->scopeItem('alice', 'Hidden from Erin');

        self::assertSame(['Own'], $this->titles('alice', 'vault=personal'));
        self::assertSame(['Of Bob'], $this->titles('alice', 'vault=shared'));
        self::assertSame(['Hidden from Erin', 'Scoped'], $this->titles('alice', 'vault=org-1'));
        self::assertSame(['Hidden from Erin', 'Scoped'], $this->titles('dave', 'vault=org-1'));
        self::assertSame(['Scoped'], $this->titles('erin', 'vault=org-1'), 'only what was shared with her');
        self::assertSame([], $this->titles('erin', 'vault=shared'), 'a scope item belongs to its scope');
        self::assertSame([], $this->titles('dave', 'vault=personal'));

        foreach (['bob' => 'org-1', 'alice' => 'org-2'] as $name => $vault) {
            self::assertError(404, 'not_found', $this->api($name, 'GET', '/items?vault=' . $vault));
        }
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=personal', null, ['X-Org-Id' => 'org-2']));

        $row = self::json($this->api('alice', 'GET', '/items?vault=shared'))['items'][0];
        self::assertSame(['id', 'vault', 'type', 'title', 'folderId', 'tags', 'updatedAt', 'deletedAt', 'permission'], array_keys($row));
        self::assertSame([$bobs, 'shared', 'login', 'Of Bob', null, [], null, 'read'], [$row['id'], $row['vault'], $row['type'], $row['title'], $row['folderId'], $row['tags'], $row['deletedAt'], $row['permission']]);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $row['updatedAt']);
        self::assertSame('admin', self::json($this->api('alice', 'GET', '/items/' . $own))['item']['permission']);
    }

    /**
     * Test plan 8: one item, everybody who could have a right to it.
     */
    #[Test]
    #[DataProvider('mappings')]
    public function whoOpensAnItem(string $variant): void
    {
        $this->bootApi($variant);
        $folder = $this->folders()->create($this->ref('alice'), 'F');
        $item   = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', ['username' => 'n', 'password' => 'REDACTED-TEST'], $folder->id)->id;
        $this->shareItem('alice', $item, 'bob');
        $this->shareItem('alice', $item, 'dave', VaultPermission::Write);
        $this->grants()->grant($this->ref('alice'), VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('frank'), VaultPermission::Admin);
        $expired = $this->shareItem('alice', $item, 'erin');
        $this->sql('UPDATE vault_grants SET expires_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $expired]);

        $rights = [];
        foreach (['alice', 'bob', 'dave', 'frank'] as $name) {
            $view          = self::json($this->api($name, 'GET', '/items/' . $item))['item'];
            $rights[$name] = [$view['vault'], $view['permission'], $view['can']];
        }
        $can = static fn (bool $edit, bool $organise, bool $trash, bool $share): array => ['reveal' => true, 'edit' => $edit, 'organise' => $organise, 'trash' => $trash, 'share' => $share];
        self::assertSame(['personal', 'admin', $can(true, true, true, true)], $rights['alice']);
        self::assertSame(['shared', 'read', $can(false, false, false, false)], $rights['bob']);
        self::assertSame(['shared', 'write'], [$rights['dave'][0], $rights['dave'][1]]);
        self::assertTrue($rights['dave'][2]['edit']);
        self::assertFalse($rights['dave'][2]['organise']);
        self::assertSame(['shared', 'admin'], [$rights['frank'][0], $rights['frank'][1]]);

        $answers = [];
        foreach ([['carol', $item], ['erin', $item], ['alice', self::UNKNOWN], ['alice', 'x'], ['alice', '%ff']] as [$name, $id]) {
            foreach ([$this->api($name, 'GET', '/items/' . $id), $this->reveal($name, $id)] as $response) {
                self::assertSame(404, $response->getStatusCode());
                $answers[] = (string) $response->getContent();
            }
        }
        self::assertSame(['{"ok":false,"error":"not_found","requestId":"request-1"}'], array_values(array_unique($answers)));
        self::assertCount(8, $this->eventsNamed(VaultEvents::CLIENT_DENIED), 'one event for each; the router refuses bytes that are not text');

        $this->items()->moveToTrash($this->ref('alice'), $item);
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . $item));
        self::assertError(404, 'not_found', $this->reveal('alice', $item));
        self::assertSame([], $this->titles('alice', 'vault=personal'));
        self::assertSame([], $this->titles('bob', 'vault=shared'));
    }

    /**
     * A grant that is revoked between the check of the item and the answer.
     */
    #[Test]
    public function aGrantRevokedMeanwhileGivesNothing(): void
    {
        $this->bootApi();
        self::assertSame([], $this->titles('erin', 'vault=org-1'));
        $item  = $this->login('alice', 'T');
        $grant = $this->shareItem('alice', $item, 'bob');
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, function (VaultItemAccessCheckEvent $event) use ($grant): void {
            if ($event->getAction() === VaultAccessAction::Share) {
                self::hostManager($this->container)->getConnection()->executeStatement('DELETE FROM vault_grants WHERE id = ?', [$grant]);
            }
        });
        self::assertError(404, 'not_found', $this->api('bob', 'GET', '/items/' . $item));
    }

    /**
     * Test plan 9 and 10.
     */
    #[Test]
    #[DataProvider('mappings')]
    public function anItemOfAnotherContextIsNotFoundByAnyId(string $variant): void
    {
        $this->bootApi($variant);
        $own    = $this->login('alice', 'Own');
        $scoped = $this->scopeItem('alice', 'Scoped');
        $bobs   = $this->login('bob', 'Of Bob');
        $this->shareItem('bob', $bobs, 'alice');
        foreach ([$own, $scoped, $bobs] as $id) {
            self::json($this->api('alice', 'GET', '/items/' . $id));
            self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . $id, null, ['X-Org-Id' => 'org-2']));
            self::assertError(404, 'not_found', $this->api('alice', 'POST', '/items/' . $id . '/reveal', ['field' => 'password', 'purpose' => 'show'], ['X-Org-Id' => 'org-2', 'X-Vault-Check' => $this->proof('alice')]));
        }
        self::assertSame(0, count($this->eventsNamed(VaultEvents::ITEM_REVEALED)));

        // Bob leaves the organization: closed at the next request, in the list and by id.
        $this->host->colleagues['org-1'] = [$this->id('alice')];
        self::assertSame([], $this->titles('alice', 'vault=shared'));
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . $bobs));
        self::assertError(404, 'not_found', $this->reveal('alice', $bobs));

        // The shared list itself can be closed.
        $this->host->contexts['org-1']   = new VaultClientVaults(true, false, ['org-1' => 'One'], [VaultClientVaults::FEATURE_REVEAL]);
        $this->host->colleagues['org-1'] = [$this->id('bob')];
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . $bobs));
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=shared'));
    }

    #[Test]
    public function aColleagueIsAskedAboutOncePerRequest(): void
    {
        $this->bootApi();
        for ($i = 0; $i < 3; ++$i) {
            $this->shareItem('bob', $this->login('bob', 'B' . $i), 'alice');
        }
        $this->host->colleagueQuestions = 0;
        self::assertCount(3, $this->titles('alice', 'vault=shared'));
        self::assertSame(1, $this->host->colleagueQuestions);
        $this->titles('alice', 'vault=shared');
        self::assertSame(2, $this->host->colleagueQuestions, 'and again at the next one');
    }

    #[Test]
    #[DataProvider('mappings')]
    public function searchFiltersAndPages(string $variant): void
    {
        $this->bootApi($variant);
        $alice  = $this->ref('alice');
        $folder = $this->folders()->create($alice, 'F')->id;
        $this->items()->create($alice, VaultItemType::Login, 'Bank 100% safe', ['password' => 'REDACTED-TEST'], $folder, ['money', 'work_x']);
        $this->items()->create($alice, VaultItemType::SecureNote, 'Bank note', ['note' => 'REDACTED-TEST'], null, ['money']);
        $this->items()->create($alice, VaultItemType::Login, 'Mail!', ['password' => 'REDACTED-TEST']);
        $tags = array_column(self::json($this->api('alice', 'GET', '/tags?vault=personal'))['tags'], 'id', 'name');

        self::assertSame(['Bank 100% safe', 'Bank note'], $this->titles('alice', 'vault=personal&q=BANK'));
        self::assertSame(['Bank 100% safe', 'Bank note'], $this->titles('alice', 'vault=personal&q=mone'), 'by tag name');
        self::assertSame(['Bank 100% safe'], $this->titles('alice', 'vault=personal&q=0%25'), 'a percent sign is a percent sign');
        self::assertSame([], $this->titles('alice', 'vault=personal&q=__'));
        self::assertSame(['Bank 100% safe'], $this->titles('alice', 'vault=personal&q=k_x'));
        self::assertSame(['Mail!'], $this->titles('alice', 'vault=personal&q=l!'));
        self::assertSame(['Bank note'], $this->titles('alice', 'vault=personal&type=secure_note'));
        self::assertSame(['Bank 100% safe'], $this->titles('alice', 'vault=personal&folder=' . $folder));
        self::assertSame(['Bank 100% safe', 'Bank note'], $this->titles('alice', 'vault=personal&tag=' . $tags['money']));
        self::assertSame(['Bank 100% safe'], $this->titles('alice', 'vault=personal&state=active&tag=' . $tags['money'] . '&folder=' . $folder));
        $row = self::json($this->api('alice', 'GET', '/items?vault=personal&folder=' . $folder))['items'][0];
        self::assertSame([$folder, ['money', 'work_x']], [$row['folderId'], $row['tags']]);

        $seen = [];
        foreach (range(1, 4) as $page) {
            $answer = self::json($this->api('alice', 'GET', '/items?vault=personal&pageSize=1&page=' . $page));
            self::assertSame([$page, 1, $page < 3], [$answer['page'], $answer['pageSize'], $answer['hasMore']]);
            self::assertArrayNotHasKey('total', $answer);
            $seen[] = array_column($answer['items'], 'id');
        }
        self::assertCount(3, array_unique(array_merge(...$seen)));
        self::assertSame([], $seen[3]);

        foreach ([
            ''                            => ['vault'], 'vault=personal&q=a' => ['q'], 'vault=personal&q=' . str_repeat('a', 101) => ['q'], 'vault=personal&q=%ff%ff' => ['q'],
            'vault=personal&q=a%00b'      => ['q'], 'vault=personal&type=nope' => ['type'], 'vault=personal&state=trashed' => ['state'], 'vault=personal&page=0' => ['page'],
            'vault=personal&page=9999999' => ['page'], 'vault=personal&pageSize=101&page=x' => ['page', 'pageSize'], 'vault[]=a' => ['vault'],
        ] as $query => $fields) {
            $response = $this->api('alice', 'GET', '/items?' . $query);
            self::assertError(422, 'validation_failed', $response);
            self::assertSame($fields, self::json($response, 422)['fields'], (string) $query);
        }
        self::assertError(422, 'unknown_field', $this->api('alice', 'GET', '/items?vault=personal&sort=title'));
    }

    #[Test]
    #[DataProvider('mappings')]
    public function sharedItemsAreSearchedAndPagedToo(string $variant): void
    {
        $this->bootApi($variant);
        foreach (['Alpha', 'Beta', 'Alphabet'] as $title) {
            $this->shareItem('bob', $this->login('bob', $title), 'alice');
        }
        self::assertSame(['Alpha', 'Alphabet'], $this->titles('alice', 'vault=shared&q=ALPHA'));
        self::assertSame([], $this->titles('alice', 'vault=shared&type=credit_card'));
        $first = self::json($this->api('alice', 'GET', '/items?vault=shared&pageSize=2'));
        self::assertSame([2, true], [count($first['items']), $first['hasMore']]);
        $second = self::json($this->api('alice', 'GET', '/items?vault=shared&pageSize=2&page=2'));
        self::assertSame([1, false], [count($second['items']), $second['hasMore']]);
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=shared&folder=' . self::UNKNOWN));
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=shared&tag=' . self::UNKNOWN));
    }

    /**
     * Test plan 9: the filters are ids too.
     */
    #[Test]
    #[DataProvider('mappings')]
    public function aFolderOrTagOfAnotherVaultIsNotFound(string $variant): void
    {
        $this->bootApi($variant);
        $folders = [
            'own'     => $this->folders()->create($this->ref('alice'), 'Own')->id,
            'bob'     => $this->folders()->create($this->ref('bob'), 'Of Bob')->id,
            'scope'   => $this->folders()->createInScope($this->ref('alice'), 'org-1', 'Scope')->id,
            'trashed' => $this->folders()->create($this->ref('alice'), 'Trashed')->id,
        ];
        $this->folders()->moveToTrash($this->ref('alice'), $folders['trashed']);
        $this->items()->create($this->ref('alice'), VaultItemType::Login, 'A', ['password' => 'REDACTED-TEST'], null, ['tag-a']);
        $this->items()->create($this->ref('bob'), VaultItemType::Login, 'B', ['password' => 'REDACTED-TEST'], null, ['tag-b']);
        $tag = fn (string $name): string => self::json($this->api($name, 'GET', '/tags?vault=personal'))['tags'][0]['id'];

        $this->titles('alice', 'vault=personal&folder=' . $folders['own']);
        $this->titles('alice', 'vault=org-1&folder=' . $folders['scope']);
        foreach (['personal' => ['bob', 'scope', 'trashed'], 'org-1' => ['own', 'bob']] as $vault => $names) {
            foreach ([...array_map(static fn (string $name): string => $folders[$name], $names), self::UNKNOWN, 'x'] as $id) {
                self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=' . $vault . '&folder=' . $id));
            }
            foreach ([$tag('bob'), self::UNKNOWN, 'x'] as $id) {
                self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=' . $vault . '&tag=' . $id));
            }
        }
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items?vault=org-1&tag=' . $tag('alice')));
        // Erin has no right to the scope folder.
        self::assertError(404, 'not_found', $this->api('erin', 'GET', '/items?vault=org-1&folder=' . $folders['scope']));
    }

    #[Test]
    #[DataProvider('mappings')]
    public function foldersAndTagsFollowTheWeb(string $variant): void
    {
        $this->bootApi($variant);
        $alice  = $this->ref('alice');
        $parent = $this->folders()->create($alice, 'Parent')->id;
        $child  = $this->folders()->create($alice, 'Child', $parent)->id;
        $this->grants()->grant($alice, VaultResourceType::Folder, $child, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $list = fn (string $name, string $vault): array => self::json($this->api($name, 'GET', '/folders?vault=' . $vault))['folders'];

        $own = array_column($list('alice', 'personal'), null, 'name');
        self::assertSame(['id' => $child, 'name' => 'Child', 'parentId' => $parent, 'shared' => true, 'can' => ['organise' => true, 'trash' => true]], $own['Child']);
        self::assertSame([null, false], [$own['Parent']['parentId'], $own['Parent']['shared']]);
        self::assertSame([], $list('bob', 'personal'), 'a folder of a colleague is not shown');
        self::assertSame([], $list('bob', 'shared'));
        self::assertSame([], self::json($this->api('bob', 'GET', '/tags?vault=shared'))['tags']);

        $scopeParent = $this->folders()->createInScope($alice, 'org-1', 'Scope parent')->id;
        $scopeChild  = $this->folders()->createInScope($alice, 'org-1', 'Scope child', $scopeParent)->id;
        self::assertCount(2, $list('alice', 'org-1'));
        self::assertSame([false, false], array_values(array_column($list('dave', 'org-1'), 'can')[0]));
        self::assertSame([], $list('erin', 'org-1'));
        $this->grants()->grant($alice, VaultResourceType::Folder, $scopeChild, GranteeType::User, $this->id('erin'), VaultPermission::Read);
        self::assertSame([], $list('erin', 'org-1'), 'like on the web, a folder without an item she can see is not listed');
        $this->items()->createInScope($alice, 'org-1', VaultItemType::Login, 'In child', ['password' => 'REDACTED-TEST'], $scopeChild);
        self::assertSame([['id' => $scopeChild, 'name' => 'Scope child', 'parentId' => null, 'shared' => true, 'can' => ['organise' => false, 'trash' => false]]], $list('erin', 'org-1'), 'the parent she cannot see is not named');

        $tagged = $this->scopeItem('alice', 'Tagged');
        $this->items()->retag($alice, $tagged, ['seen']);
        $this->items()->retag($alice, $this->scopeItem('alice', 'Other'), ['unseen']);
        $tags = function (string $name): array {
            $names = array_column(self::json($this->api($name, 'GET', '/tags?vault=org-1'))['tags'], 'name');
            sort($names);

            return $names;
        };
        self::assertSame(['seen', 'unseen'], $tags('alice'));
        self::assertSame([], $tags('erin'));
        $this->shareItem('alice', $tagged, 'erin');
        self::assertSame(['seen'], $tags('erin'), 'a tag name of a hidden item stays hidden');
        $ids = array_column(self::json($this->api('alice', 'GET', '/tags?vault=org-1'))['tags'], 'id', 'name');
        self::assertSame(['Tagged'], $this->titles('erin', 'vault=org-1&tag=' . $ids['seen']));
        self::assertError(404, 'not_found', $this->api('erin', 'GET', '/items?vault=org-1&tag=' . $ids['unseen']));

        foreach (['/folders', '/tags'] as $path) {
            self::assertError(422, 'validation_failed', $this->api('alice', 'GET', $path));
            self::assertError(404, 'not_found', $this->api('bob', 'GET', $path . '?vault=org-1'));
        }
    }

    #[Test]
    public function theItemViewSaysWhichFieldsAreFilled(): void
    {
        $this->bootApi();
        $id   = $this->login('alice', 'T', ['websites' => ['https://example.com']]);
        $item = self::json($this->api('alice', 'GET', '/items/' . $id))['item'];
        self::assertSame(['id', 'vault', 'type', 'title', 'folderId', 'tags', 'updatedAt', 'deletedAt', 'permission', 'editToken', 'secretChangedAt', 'fields', 'attachment', 'can'], array_keys($item));
        $fields = array_combine(array_column($item['fields'], 'name'), $item['fields']);
        self::assertSame(['name' => 'password', 'secret' => true, 'filled' => true], $fields['password']);
        self::assertSame(VaultItemFormData::payloadFields(VaultItemType::Login), array_column($item['fields'], 'name'));
        self::assertSame(['filled' => false, 'approxBytes' => null], $item['attachment']);

        $this->sql('UPDATE vault_items SET ciphertext = ? WHERE id = ?', ['broken', $id]);
        self::assertError(503, 'unavailable', $this->api('alice', 'GET', '/items/' . $id));
    }

    /**
     * Test plan 5: a marker in every field of every type is nowhere but in a reveal.
     */
    #[Test]
    public function noReadingRouteGivesAValueOrItsHash(): void
    {
        $this->bootApi();
        $markers = [];
        $ids     = [];
        foreach (VaultItemType::cases() as $type) {
            $payload = [];
            foreach (VaultItemFormData::payloadFields($type) as $name) {
                $marker         = 'MARKER' . count($markers) . 'x' . $type->value;
                $markers[]      = $marker;
                $payload[$name] = $name === 'websites' ? ['https://' . $marker . '.example'] : $marker;
            }
            $markers[] = $file = base64_encode('MARKER-FILE-' . $type->value);
            $extra     = in_array($type, VaultItemType::documentTypes(), true) ? ['attachmentName' => 'MARKER-NAME-' . $type->value, 'attachmentContent' => $file] : [];
            $ids[]     = $this->items()->create($this->ref('alice'), $type, 'Title ' . $type->value, $payload + $extra)->id;
        }
        $this->events = [];
        $all          = '';
        foreach (['/me', '/vaults', '/items?vault=personal', '/folders?vault=personal', '/tags?vault=personal', ...array_map(static fn (string $id): string => '/items/' . $id, $ids)] as $path) {
            $response = $this->api('alice', 'GET', $path);
            self::json($response);
            $all .= $response->headers . $response->getContent();
        }
        self::assertStringNotContainsStringIgnoringCase('marker', $all);
        foreach ($markers as $marker) {
            foreach (['md5', 'sha1', 'sha256'] as $algorithm) {
                self::assertStringNotContainsString(hash($algorithm, $marker), $all);
            }
        }
        self::assertStringNotContainsString($this->id('alice'), $all, 'no internal id');
        self::assertSame(0, $this->changeCount());
        $rows = self::hostManager($this->container)->getConnection()->fetchAllAssociative('SELECT * FROM vault_client_item_uses');
        self::assertSame([], $rows, 'reading names is not opening items');
    }

    /**
     * Test plan 12 and 13: the application's list questions, with the origin, cannot add a row of somebody else.
     */
    #[Test]
    public function theListEventsAreAskedAndCheckedAgain(): void
    {
        $this->bootApi();
        $own  = $this->login('alice', 'Own');
        $two  = $this->login('alice', 'Second');
        $bobs = $this->login('bob', 'Of Bob');
        $this->shareItem('bob', $bobs, 'alice');
        $trashed = $this->login('alice', 'Trashed');
        $this->items()->moveToTrash($this->ref('alice'), $trashed);

        $everything = fn (): array => array_map($this->stored(...), [$own, $two, $bobs, $trashed]);
        $rows       = $everything();
        $override   = static fn (VaultItemListQueryEvent $event) => $event->overrideResult($rows, 4);
        $this->dispatcher()->addListener(VaultEvents::ITEM_LIST_QUERY, $override);
        self::assertSame(['Own', 'Second'], $this->titles('alice', 'vault=personal'));
        self::assertSame(['Of Bob'], $this->titles('alice', 'vault=shared'));
        $this->dispatcher()->removeListener(VaultEvents::ITEM_LIST_QUERY, $override);

        $hide = static fn (VaultItemListResultEvent $event) => $event->setItems(array_values(array_filter($event->getItems(), static fn (object $item): bool => $item->getTitle() !== 'Own')));
        $this->dispatcher()->addListener(VaultEvents::ITEM_LIST_RESULT, $hide);
        self::assertSame(['Second'], $this->titles('alice', 'vault=personal'));
        $this->dispatcher()->removeListener(VaultEvents::ITEM_LIST_RESULT, $hide);

        $asBob = fn (VaultItemListQueryEvent $event) => $event->setListSubjectRef(VaultUserRef::ofId($this->id('bob')));
        $this->dispatcher()->addListener(VaultEvents::ITEM_LIST_QUERY, $asBob);
        self::assertSame([], $this->titles('alice', 'vault=personal'), 'a list of somebody else is empty here');
        $this->dispatcher()->removeListener(VaultEvents::ITEM_LIST_QUERY, $asBob);

        foreach ([VaultEvents::ITEM_LIST_QUERY, VaultEvents::ITEM_LIST_RESULT] as $name) {
            $events = $this->eventsNamed($name);
            self::assertCount(4, $events);
            foreach ($events as $event) {
                self::assertSame(['desktop', 'session-alice', 'org-1', 'request-1'], array_values((array) self::originOf($event)));
            }
        }
        self::assertStringNotContainsString('Trashed', json_encode(self::json($this->api('alice', 'GET', '/items?vault=personal')), JSON_THROW_ON_ERROR));
    }
}
