<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Exception\VaultItemChangedException;
use Nowo\VaultBundle\Exception\VaultMoveSharesItemException;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\Tests\Support\ConcurrentWriter;
use Nowo\VaultBundle\View\VaultFolderView;
use Nowo\VaultBundle\View\VaultItemView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

use function getenv;
use function is_string;
use function microtime;

/**
 * 2.9.0 (REQ-RUNTIME-003): a client call passes its first check, waits for a row that a second connection holds, and
 * decides again on what that connection committed. MySQL, MariaDB and PostgreSQL (`make test-with-db`).
 */
#[Group('database')]
final class ConcurrentClientCallsDatabaseTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST'];

    /** Seconds the other connection keeps its locks. */
    private const HOLD = 1.5;

    private string $url = '';

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    protected function setUp(): void
    {
        $url = getenv('VAULT_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Set VAULT_TEST_DATABASE_URL to run the two-connection tests on a database server.');
        }
        $this->url = $url;
        $this->bootClientVariant('private_relation_new_worker');
    }

    #[Test]
    public function ofTwoPatchesWithOneTokenOnlyOneWins(): void
    {
        $item  = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD, null, ['old']);
        $patch = VaultItemPatch::none()->withFields(['username' => 'second'])->withTags(['second']);
        $this->whileHeld([['UPDATE vault_items SET title = ? WHERE id = ?', ['First', $item->id]]], VaultItemChangedException::class, fn (): VaultItemView => $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $item->id, $item->editToken, $patch));

        $now = $this->query()->findById($item->id);
        self::assertSame(['First', ['old']], [$now?->title, $now?->tagNames]);
        self::assertSame('u', $this->payload($item->id)['username']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function withdrawals(): iterable
    {
        foreach (['patch', 'trash', 'list and grant', 'revoke'] as $method) {
            foreach (['deleted', 'lowered', 'expired'] as $how) {
                yield $method . ', grant ' . $how => [$method, $how];
            }
        }
    }

    #[Test]
    #[DataProvider('withdrawals')]
    public function aGrantWithdrawnWhileTheCallWaitsNoLongerCounts(string $method, string $how): void
    {
        $alice = $this->ref('alice');
        $own   = $this->own('alice');
        $item  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $grant = $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Admin);
        $other = $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('erin'), VaultPermission::Read);
        $bob   = $this->call('bob');
        // bob may do all of it now, and the vault has read his grant.
        self::assertTrue($this->clientItems()->view($bob, $own, $item->id)->canShare);

        $this->whileHeld([
            ['UPDATE vault_items SET title = ? WHERE id = ?', ['Held', $item->id]],
            match ($how) {
                'deleted' => ['DELETE FROM vault_grants WHERE id = ?', [$grant->id]],
                'lowered' => ['UPDATE vault_grants SET permission = ? WHERE id = ?', ['read', $grant->id]],
                default   => ['UPDATE vault_grants SET expires_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $grant->id]],
            },
        ], $how === 'lowered' ? VaultActionForbiddenException::class : VaultAccessDeniedException::class, fn (): mixed => match ($method) {
            'patch'  => $this->clientItems()->patch($bob, $own, $item->id, $item->editToken, VaultItemPatch::none()->withTitle('Lost')),
            'trash'  => $this->clientItems()->moveToTrash($bob, $own, $item->id),
            'revoke' => $this->clientGrants()->revoke($bob, $own, $other->id),
            default  => $this->clientGrants()->grantItem($bob, $own, $item->id, GranteeType::User, $this->id('carol'), VaultPermission::Read),
        });

        $now = $this->query()->findById($item->id);
        self::assertSame(['Held', false], [$now?->title, $now?->isTrashed()]);
        self::assertCount($how === 'deleted' ? 1 : 2, $this->clientGrants()->listForItem($this->call('alice'), $own, $item->id), 'no grant written or revoked');
    }

    #[Test]
    #[DataProvider('folderWithdrawals')]
    public function aFolderGrantLoweredWhileTheCallWaitsNoLongerCounts(string $method): void
    {
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD, $folder->id);
        $grant  = $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('bob'), VaultPermission::Admin);
        $bob    = $this->call('bob');
        if ($method === 'folder restore') {
            $this->folders()->moveToTrash($alice, $folder->id);
        }
        $held = $method === 'item patch' ? ['UPDATE vault_items SET title = ? WHERE id = ?', ['Held', $item->id]] : ['UPDATE vault_folders SET name = ? WHERE id = ?', ['Held', $folder->id]];

        $this->whileHeld([$held, ['UPDATE vault_grants SET permission = ? WHERE id = ?', ['read', $grant->id]]], $method === 'folder restore' ? VaultAccessDeniedException::class : VaultActionForbiddenException::class, fn (): mixed => match ($method) {
            'folder trash'   => $this->clientFolders()->moveToTrash($bob, $own, $folder->id),
            'folder restore' => $this->clientFolders()->restore($bob, $own, $folder->id),
            default          => $this->clientItems()->patch($bob, $own, $item->id, $item->editToken, VaultItemPatch::none()->withTitle('Lost')),
        });
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function folderWithdrawals(): iterable
    {
        yield 'item patch' => ['item patch'];
        yield 'folder trash' => ['folder trash'];
        yield 'folder restore' => ['folder restore'];
    }

    #[Test]
    public function aFolderSharedWhileTheMoveWaitsIsNoticed(): void
    {
        $alice  = $this->ref('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $grant  = $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $this->sql('UPDATE vault_grants SET expires_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $grant->id]);

        $this->whileHeld([
            ['UPDATE vault_folders SET name = ? WHERE id = ?', ['Held', $folder->id]],
            ['UPDATE vault_grants SET expires_at = NULL WHERE id = ?', [$grant->id]],
        ], VaultMoveSharesItemException::class, fn (): VaultItemView => $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $item->id, $item->editToken, VaultItemPatch::none()->withFolder($folder->id)));
        self::assertNull($this->query()->findById($item->id)?->folderId);
    }

    #[Test]
    public function aRowThatChangesHandsOrDisappearsIsUnknown(): void
    {
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $folder = $this->folders()->create($alice, 'F');
        $target = $this->folders()->create($alice, 'Target');

        // The other connection gives the item to a scope where alice is Admin: she may use it, but not with this key.
        $this->whileHeld([['UPDATE vault_items SET creator_id = NULL, owner_scope = ? WHERE id = ?', ['org-1', $item->id]]], VaultAccessDeniedException::class, fn (): VaultItemView => $this->clientItems()->moveToTrash($this->call('alice'), $own, $item->id));
        self::assertFalse($this->clientItems()->view($this->call('alice'), 'scope:org-1', $item->id)->item->isTrashed());

        $this->whileHeld([['DELETE FROM vault_folders WHERE id = ?', [$folder->id]]], VaultAccessDeniedException::class, fn (): VaultFolderView => $this->clientFolders()->rename($this->call('alice'), $own, $folder->id, 'Lost'));
        $mine = $this->items()->create($alice, VaultItemType::Login, 'M', self::PAYLOAD);
        $this->whileHeld([['UPDATE vault_folders SET deleted_at = ? WHERE id = ?', ['2026-01-01 00:00:00', $target->id]]], VaultAccessDeniedException::class, fn (): VaultItemView => $this->clientItems()->patch($this->call('alice'), $own, $mine->id, $mine->editToken, VaultItemPatch::none()->withFolder($target->id)));
        self::assertNull($this->query()->findById($mine->id)?->folderId);
    }

    #[Test]
    public function aGrantRevokedByAnotherConnectionIsReportedAsGone(): void
    {
        $alice = $this->ref('alice');
        $item  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $grant = $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);

        $this->events = [];
        $writer       = ConcurrentWriter::start($this->url, [['UPDATE vault_items SET title = ? WHERE id = ?', ['Held', $item->id]], ['DELETE FROM vault_grants WHERE id = ?', [$grant->id]]], self::HOLD);
        self::assertFalse($this->clientGrants()->revoke($this->call('alice'), $this->own('alice'), $grant->id));
        self::assertSame(0, $writer->finish());
        self::assertSame(0, $this->changeCount());
    }

    /**
     * Runs the call while a second process holds the rows; it must wait for the commit, refuse, and announce nothing.
     *
     * @param list<array{0: string, 1: list<mixed>}> $statements
     * @param class-string<Throwable> $refusal
     * @param callable(): mixed $call
     */
    private function whileHeld(array $statements, string $refusal, callable $call): void
    {
        $this->events = [];
        $writer       = ConcurrentWriter::start($this->url, $statements, self::HOLD);
        $start        = microtime(true);
        $this->assertThrows($refusal, $call);
        self::assertGreaterThan(self::HOLD / 3, microtime(true) - $start, 'the call passed its first check and waited for the row');
        self::assertSame(0, $writer->finish(), 'the other connection committed');
        self::assertSame(0, $this->changeCount(), 'a refused call announces nothing');
        self::assertNull($this->origins()->current());
    }
}
