<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Exception\VaultMoveSharesItemException;
use Nowo\VaultBundle\Service\VaultGrantResult;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\Tests\Support\ConcurrentGrants;
use Nowo\VaultBundle\Tests\Support\ConcurrentWriter;
use Nowo\VaultBundle\View\VaultGrantView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_column;
use function array_diff;
use function getenv;
use function is_string;
use function microtime;
use function usleep;

/**
 * 2.9.0 (REQ-RUNTIME-003): grants that meet another grant, a revoke or a move, with a second connection or a second
 * process that runs the vault's own code. MySQL, MariaDB and PostgreSQL (`make test-with-db`).
 */
#[Group('database')]
final class ConcurrentGrantsDatabaseTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const VARIANT = 'private_relation_new_worker';

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST'];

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
        $this->bootClientVariant(self::VARIANT);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool, 2: VaultGrantResult}>
     */
    public static function meetings(): iterable
    {
        foreach ([true, false] as $rowOfItem) {
            $held = $rowOfItem ? ', item locked too' : '';
            yield 'raised to the same meanwhile' . $held => ['UPDATE vault_grants SET permission = \'write\' WHERE id = ?', $rowOfItem, VaultGrantResult::Unchanged];
            yield 'lowered meanwhile' . $held => ['UPDATE vault_grants SET permission = \'admin\' WHERE id = ?', $rowOfItem, VaultGrantResult::Updated];
            yield 'revoked meanwhile' . $held => ['DELETE FROM vault_grants WHERE id = ?', $rowOfItem, VaultGrantResult::Created];
        }
    }

    #[Test]
    #[DataProvider('meetings')]
    public function aRepeatedGrantDecidesOnTheRowAsCommitted(string $statement, bool $itemLocked, VaultGrantResult $expected): void
    {
        $alice = $this->ref('alice');
        $item  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $grant = $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::Team, 'team-9', $expected === VaultGrantResult::Unchanged ? VaultPermission::Read : VaultPermission::Write);

        $this->events = [];
        $writer       = ConcurrentWriter::start($this->url, [...($itemLocked ? [['UPDATE vault_items SET title = ? WHERE id = ?', ['Held', $item->id]]] : []), [$statement, [$grant->id]]], 1.5);
        $start        = microtime(true);
        $call         = fn (): VaultGrantView => $this->clientGrants()->grantItem($this->call('alice'), $this->own('alice'), $item->id, GranteeType::Team, 'team-9', VaultPermission::Write);
        try {
            $result = $call();
        } catch (TransientStorageFailure $e) {
            // MariaDB 11.6.2 and later refuse a row that changed while the statement waited: nothing is written, and
            // the repeated call decides on the row as committed.
            self::assertTrue($this->hasSnapshotIsolation(), 'only there: ' . $e->getMessage());
            self::assertSame(0, $this->changeCount());
            $result = $call();
        }
        self::assertGreaterThan(0.5, microtime(true) - $start, 'waited for the other connection');
        self::assertSame(0, $writer->finish());

        self::assertSame([$expected, VaultPermission::Write], [$result->result, $result->permission]);
        self::assertSame($expected === VaultGrantResult::Unchanged ? 0 : 1, $this->changeCount());
        $listed = $this->clientGrants()->listForItem($this->call('alice'), $this->own('alice'), $item->id);
        self::assertCount(1, $listed);
        self::assertSame(VaultPermission::Write, $listed[0]->permission);
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function folderGrants(): iterable
    {
        foreach (['commands', 'service'] as $via) {
            yield $via . ', new grant' => [$via, false];
            yield $via . ', expired grant given again' => [$via, true];
        }
    }

    /**
     * The move holds the folder and has seen no grant. A grant must not become active before the move is saved: nobody
     * would have asked the person who moves the item.
     */
    #[Test]
    #[DataProvider('folderGrants')]
    public function aFolderGrantWaitsForTheMoveThatIsRunning(string $via, bool $expired): void
    {
        $alice  = $this->ref('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        if ($expired) {
            $grant = $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::Team, 'team-9', VaultPermission::Read);
            $this->sql('UPDATE vault_grants SET expires_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $grant->id]);
        }

        $process    = null;
        $released   = 0.0;
        $connection = self::hostManager($this->container)->getConnection();
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, function () use (&$process, &$released, $connection, $folder, $via): void {
            // The first question under the locks of the move.
            if (!$process instanceof ConcurrentGrants && $connection->isTransactionActive()) {
                $process = ConcurrentGrants::start(self::VARIANT . '_db', $this->id('alice'), $via, [['type' => 'folder', 'id' => $folder->id, 'team' => 'team-9', 'permission' => 'read']]);
                usleep(1_200_000);
                $released = microtime(true);
            }
        });
        $moved = $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $item->id, $item->editToken, VaultItemPatch::none()->withFolder($folder->id));

        self::assertInstanceOf(ConcurrentGrants::class, $process);
        $grants = $process->finish();
        self::assertSame([$expired ? 'updated' : 'created'], array_column($grants, 'result'));
        self::assertGreaterThan($released, $grants[0]['at'], 'the grant waited for the move');
        self::assertSame($folder->id, $moved->folderId);
    }

    #[Test]
    public function aFolderGrantThatComesFirstStopsTheMove(): void
    {
        $alice  = $this->ref('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $writer = ConcurrentWriter::start($this->url, [
            ['UPDATE vault_folders SET name = ? WHERE id = ?', ['Held', $folder->id]],
            ['INSERT INTO vault_grants (id, resource_type, resource_id, grantee_type, grantee_id, permission, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', ['grant-1', 'folder', $folder->id, 'team', 'team-9', 'read', '2026-01-01 00:00:00']],
        ], 1.5);
        $this->assertThrows(VaultMoveSharesItemException::class, fn (): mixed => $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $item->id, $item->editToken, VaultItemPatch::none()->withFolder($folder->id)));
        self::assertSame(0, $writer->finish());
        self::assertNull($this->query()->findById($item->id)?->folderId);
    }

    /**
     * Many grants and revokes on the folder and the item in one process, moves in and out in the other: every call ends
     * with its normal answer, none with a deadlock or a lock timeout.
     */
    #[Test]
    #[DataProvider('vias')]
    public function grantsAndMovesThatCrossDoNotDeadlock(string $via): void
    {
        $alice  = $this->ref('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $calls  = [];
        for ($i = 0; $i < 60; ++$i) {
            foreach (['folder' => $folder->id, 'item' => $item->id] as $type => $id) {
                $calls[] = ['type' => $type, 'id' => $id, 'team' => 'team-9', 'permission' => 'read'];
                $calls[] = ['type' => $type, 'id' => $id, 'team' => 'team-9', 'permission' => 'write'];
                $calls[] = ['type' => $type, 'id' => $id, 'team' => 'team-9', 'revoke' => true];
            }
        }
        $process = ConcurrentGrants::start(self::VARIANT . '_db', $this->id('alice'), $via, $calls);

        $token  = $item->editToken;
        $inside = false;
        $moves  = 0;
        $end    = microtime(true) + 4;
        while (microtime(true) < $end) {
            try {
                $view   = $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $item->id, $token, VaultItemPatch::none()->withFolder($inside ? null : $folder->id));
                $token  = $view->editToken;
                $inside = !$inside;
                ++$moves;
            } catch (VaultMoveSharesItemException) {
                // Shared at this moment: the normal answer.
            }
        }

        $results = array_column($process->finish(), 'result');
        self::assertCount(360, $results);
        self::assertSame([], array_diff($results, ['created', 'updated', 'revoked']));
        self::assertGreaterThan(10, $moves);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function vias(): iterable
    {
        yield 'commands' => ['commands'];
        yield 'service' => ['service'];
    }
}
