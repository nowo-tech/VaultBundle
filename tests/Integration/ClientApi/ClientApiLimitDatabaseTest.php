<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\Service\VaultPersonalDataEraser;
use Nowo\VaultBundle\Tests\Support\ConcurrentWriter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_count_values;
use function array_map;
use function fclose;
use function fgets;
use function fwrite;
use function getenv;
use function is_resource;
use function is_string;
use function json_encode;
use function ksort;
use function proc_close;
use function proc_open;
use function range;
use function stream_get_contents;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Test plan 15 (REQ-RUNTIME-003): parallel requests of one person, the first ones ever, on MySQL, MariaDB and PostgreSQL:
 * exactly as many items as the limit says are counted.
 */
#[Group('database')]
final class ClientApiLimitDatabaseTest extends KernelTestCase
{
    use ClientApiSupport;

    private string $url = '';

    protected function setUp(): void
    {
        $url = getenv('VAULT_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Set VAULT_TEST_DATABASE_URL to run the two-connection tests on a database server.');
        }
        $this->url = $url;
        $this->bootApi();
    }

    #[Test]
    public function ofThirtyParallelFirstRequestsExactlyTwentyPass(): void
    {
        $processes = [];
        foreach (range(1, 30) as $i) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/../../Support/concurrent-item-uses.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertTrue(is_resource($process));
            // Everybody starts when the last one is there (the script reads to the end of its input).
            $processes[] = [$process, $pipes, json_encode(['url' => $this->url, 'user' => 'person', 'item' => 'item-' . $i], JSON_THROW_ON_ERROR)];
        }
        foreach ($processes as [, $pipes]) {
            self::assertSame("READY\n", fgets($pipes[1]));
        }
        foreach ($processes as [, $pipes, $input]) {
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        $answers = array_map(static function (array $entry): string {
            [$process, $pipes] = $entry;
            $answer            = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            return $answer;
        }, $processes);
        $counts = array_count_values($answers);
        ksort($counts);
        self::assertSame(['counted' => 20, 'limit' => 10], $counts);
        $connection = self::hostManager($this->container)->getConnection();
        self::assertSame(20, (int) $connection->fetchOne('SELECT COUNT(*) FROM vault_client_item_uses WHERE person_key = ?', [VaultClientTables::personKey('person')]));
    }

    /**
     * 2.11.0: the client budget of requests that open values, in the same count. Two people at once, eight requests each
     * for different items, a budget of five: exactly five pass for each, and neither waits for the other's budget.
     */
    #[Test]
    public function ofEightParallelRequestsOfTwoPeopleExactlyFiveEachPassTheBudget(): void
    {
        $processes = [];
        foreach (['carol', 'dan'] as $person) {
            foreach (range(1, 8) as $i) {
                $process = proc_open([PHP_BINARY, __DIR__ . '/../../Support/concurrent-item-uses.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertTrue(is_resource($process));
                $processes[] = [$process, $pipes, json_encode(['url' => $this->url, 'user' => $person, 'item' => 'item-' . $i, 'budget' => 5], JSON_THROW_ON_ERROR), $person];
            }
        }
        foreach ($processes as [, $pipes]) {
            self::assertSame("READY\n", fgets($pipes[1]));
        }
        foreach ($processes as [, $pipes, $input]) {
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        $answers = [];
        foreach ($processes as [$process, $pipes, , $person]) {
            $answers[$person][] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        $connection = self::hostManager($this->container)->getConnection();
        foreach (['carol', 'dan'] as $person) {
            $counts = array_count_values($answers[$person]);
            ksort($counts);
            self::assertSame(['counted' => 5, 'throttled' => 3], $counts, $person);
            $key = VaultClientTables::personKey($person);
            self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM vault_client_item_uses WHERE person_key = ? AND kind = ?', [$key, 'read']), $person);
            self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM vault_client_item_uses WHERE person_key = ? AND kind = ?', [$key, VaultClientTables::KIND_SECRET_ACCESS]), $person);
        }
    }

    /**
     * A request that waited for the lock counts what the other one saved, not what it saw before it waited.
     */
    #[Test]
    public function aRequestThatWaitedCountsTheOtherOne(): void
    {
        $ids = array_map(fn (int $i): string => $this->login('alice', 'T' . $i), range(1, 21));
        for ($i = 0; $i < 19; ++$i) {
            self::json($this->reveal('alice', $ids[$i]));
        }
        $person = VaultClientTables::personKey($this->id('alice'));
        $writer = ConcurrentWriter::start($this->url, [
            ['UPDATE vault_client_limit_locks SET version = version + 1 WHERE person_key = ?', [$person]],
            ['INSERT INTO vault_client_item_uses (person_key, kind, item_id, used_at) VALUES (?, ?, ?, ?)', [$person, 'read', $ids[19], $this->clock()->now()->getTimestamp()]],
        ], 1.0);
        self::assertError(429, 'item_limit', $this->reveal('alice', $ids[20]));
        self::assertSame(0, $writer->finish());
    }

    #[Test]
    public function aLockThatNeverComesRefuses(): void
    {
        $id = $this->login('alice', 'T');
        self::json($this->reveal('alice', $id));
        $connection = self::hostManager($this->container)->getConnection();
        ConcurrentWriter::setLockTimeout($connection, 1);
        $other = ConcurrentWriter::hold($this->url);
        $other->executeStatement('UPDATE vault_client_limit_locks SET version = version + 1');
        $this->events = [];
        self::assertError(503, 'unavailable', $this->reveal('alice', $id));
        self::assertSame(0, $this->changeCount());
        $other->rollBack();
        $other->close();
        self::assertFalse($connection->isTransactionActive());
        self::json($this->reveal('alice', $id));
    }

    /**
     * Audit ZOK-L4: an erasure waits for the request that is counting and then takes what that request saved too.
     */
    #[Test]
    public function anErasureTakesTheUseThatIsBeingSaved(): void
    {
        $id = $this->login('alice', 'T');
        self::json($this->reveal('alice', $id));
        $person = VaultClientTables::personKey($this->id('alice'));
        $writer = ConcurrentWriter::start($this->url, [
            ['UPDATE vault_client_limit_locks SET version = version + 1 WHERE person_key = ?', [$person]],
            ['INSERT INTO vault_client_item_uses (person_key, kind, item_id, used_at) VALUES (?, ?, ?, ?)', [$person, 'read', 'being-saved', $this->clock()->now()->getTimestamp()]],
        ], 1.0);
        $eraser = $this->container->get('test.personal_data_eraser');
        self::assertInstanceOf(VaultPersonalDataEraser::class, $eraser);
        self::assertSame(2, $eraser->erase($this->id('alice'))->clientItemUses);
        self::assertSame(0, $writer->finish());
        $connection = self::hostManager($this->container)->getConnection();
        foreach (['vault_client_item_uses', 'vault_client_limit_locks'] as $table) {
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE person_key = ?', [$person]), $table);
        }
    }

    /**
     * The same a moment earlier: the request has the lock and has not saved its use yet. In the other order PostgreSQL kept
     * the use, and MySQL and MariaDB ended one of the two with a deadlock.
     */
    #[Test]
    public function anErasureWaitsForARequestThatIsStillCounting(): void
    {
        $user    = $this->id('alice');
        $process = proc_open([PHP_BINARY, __DIR__ . '/../../Support/concurrent-item-uses.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertTrue(is_resource($process));
        self::assertSame("READY\n", fgets($pipes[1]));
        fwrite($pipes[0], json_encode(['url' => $this->url, 'user' => $user, 'item' => 'late', 'pause' => 1.0], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        self::assertSame("LOCKED\n", fgets($pipes[1]));

        $eraser = $this->container->get('test.personal_data_eraser');
        self::assertInstanceOf(VaultPersonalDataEraser::class, $eraser);
        $erased = $eraser->erase($user)->clientItemUses;
        self::assertSame('counted', stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
        proc_close($process);
        self::assertSame(1, $erased);
        self::assertSame(0, (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_client_item_uses WHERE person_key = ?', [VaultClientTables::personKey($user)]));
    }
}
