<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Tests\App\Worker\NoopServicesResetter;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function assert;
use function gc_collect_cycles;
use function memory_get_usage;

/**
 * Test plan 23: one worker process, no kernel reset, two people and two contexts mixed with failures; nobody sees anything of
 * the request before, and the memory stays flat.
 */
final class ClientApiWorkerKernelTest extends KernelTestCase
{
    use ClientApiSupport;

    #[Test]
    public function aThousandRequestsInOneProcess(): void
    {
        $this->bootApi();
        self::assertInstanceOf(NoopServicesResetter::class, $this->container->get('services_resetter'));
        $items = ['alice' => $this->login('alice', 'Of alice', ['password' => 'VALUE-alice']), 'bob' => $this->login('bob', 'Of bob', ['password' => 'VALUE-bob'])];
        $fail  = false;
        $this->dispatcher()->addListener(VaultEvents::ITEM_FIELD_REVEAL_CHECK, static function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('host');
            }
        });

        $base = 0;
        for ($i = 0; $i < 1000; ++$i) {
            $name  = $i % 2 === 0 ? 'alice' : 'bob';
            $other = $i % 2 === 0 ? 'bob' : 'alice';
            match ($i % 7) {
                0 => self::assertSame(['Of ' . $name], $this->titles($name, 'vault=personal')),
                1 => self::assertError(404, 'not_found', $this->api($name, 'GET', '/items/' . $items[$other])),
                2 => self::assertError(404, 'not_found', $this->api($name, 'GET', '/items/' . $items[$name], null, ['X-Org-Id' => 'org-2'])),
                3 => (function () use (&$fail, $name, $items): void {
                    $fail = true;
                    self::assertError(500, 'server_error', $this->reveal($name, $items[$name]));
                    $fail = false;
                })(),
                4       => self::assertSame('VALUE-' . $name, self::json($this->reveal($name, $items[$name]))['value']),
                5       => self::assertError(403, 'recent_check_required', $this->reveal($name, $items[$name], secret: $this->proof($other))),
                default => self::assertSame($name . '@example.com', self::json($this->api($name, 'GET', '/me', null, ['X-Request-Id' => 'request-' . $i]))['user']['name']),
            };
            self::assertNull($this->origins()->current(), 'no origin is left');
            $this->events       = [];
            $this->host->asked  = [];
            $this->host->proofs = [];
            if ($i === 300) {
                gc_collect_cycles();
                $base = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan(1_500_000, memory_get_usage() - $base, 'flat memory over 700 requests');

        // Nothing of the API waits in an open transaction, and the counts are the two items.
        $connection = self::hostManager($this->container)->getConnection();
        self::assertFalse($connection->isTransactionActive());
        $tables = $this->container->get(VaultClientTables::class);
        assert($tables instanceof VaultClientTables);
        self::assertCount(1, $tables->rowsOf($connection, $this->id('alice')));
        self::assertCount(1, $tables->rowsOf($connection, $this->id('bob')));
    }
}
