<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\VaultBundle\Doctrine\VaultEntityManager;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Internal\DeferredVaultEventDispatcher;
use Nowo\VaultBundle\Service\VaultItemCommandsInterface;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;

use function assert;

/**
 * 2.10.0 (audit ZOF-v-L1): a host listener runs a console command or a main request while a vault write unit is open. The
 * boundary it reaches used to drop the manager the unit was writing with, and the write failed.
 */
#[Group('database')]
final class WriteUnitNestedWorkKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function writes(): iterable
    {
        foreach (['private_id_new_worker', 'private_id_new', 'private_relation_new_worker'] as $variant) {
            foreach (['command', 'main request'] as $work) {
                foreach (['client patch', 'client trash', 'client restore', 'update', 'trash'] as $write) {
                    yield $write . ', ' . $work . ', ' . $variant => [$variant, $work, $write];
                }
            }
        }
    }

    #[Test]
    #[DataProvider('writes')]
    public function theWriteIsStoredAndAnnouncedOnce(string $variant, string $work, string $write): void
    {
        $this->bootClientVariant($variant);
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'Before', ['username' => 'u', 'password' => 'REDACTED-TEST']);
        if ($write === 'client restore') {
            $this->items()->moveToTrash($this->ref('alice'), $item->id);
        }
        $before = $this->connectionLevel();
        $inUnit = $this->nestIn(VaultEvents::ITEM_ACCESS_CHECK, $work);

        $this->events = [];
        $this->write($write, $item->id, $item->editToken);

        self::assertGreaterThan(0, $inUnit(), 'the nested work ran while the unit was open');
        self::assertSame($before, $this->connectionLevel());
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_CHANGED), 'announced exactly once');
        $stored = $this->stored($item->id);
        self::assertSame($write === 'client patch' || $write === 'update' ? 'After' : 'Before', $stored->getTitle());
        self::assertSame($write === 'client trash' || $write === 'trash', $stored->isTrashed());

        // Nothing of the unit stays behind: a boundary drops the manager again, and the next write works.
        $manager = $this->container->get(VaultEntityManager::class);
        assert($manager instanceof VaultEntityManager);
        self::assertTrue($manager->isCreated());
        $manager->reset();
        self::assertFalse($manager->isCreated());
        $this->events = [];
        self::assertSame('Next', $this->items()->create($this->ref('alice'), VaultItemType::SecureNote, 'Next', ['content' => 'x'])->title);
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_CHANGED));
    }

    #[Test]
    public function aBoundaryInsideAUnitIsMadeUpForWhenTheUnitEnds(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $manager = $this->container->get(VaultEntityManager::class);
        assert($manager instanceof VaultEntityManager);
        $first = $manager->live();
        $manager->keepWhile(static function () use ($manager, $first): void {
            $manager->keepWhile(static fn () => $manager->reset());
            self::assertSame($first, $manager->live(), 'an inner unit is not the end');
        });
        self::assertFalse($manager->isCreated(), 'dropped at the end of the outermost unit');

        $second = $manager->live();
        $manager->keepWhile(static fn (): bool => true);
        self::assertSame($second, $manager->live(), 'no boundary, nothing dropped');

        try {
            $manager->keepWhile(static function () use ($manager): never {
                $manager->reset();

                throw new RuntimeException('unit');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('unit', $exception->getMessage());
        }
        self::assertFalse($manager->isCreated(), 'a failed unit too');
    }

    #[Test]
    #[DataProvider('writes')]
    public function aRefusalAfterTheNestedWorkStoresAndAnnouncesNothing(string $variant, string $work, string $write): void
    {
        $this->bootClientVariant($variant);
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'Before', ['username' => 'u', 'password' => 'REDACTED-TEST']);
        if ($write === 'client restore') {
            $this->items()->moveToTrash($this->ref('alice'), $item->id);
        }
        $trashed = $write === 'client restore';
        $this->nestIn(VaultEvents::ITEM_ACCESS_CHECK, $work);
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, function (): void {
            if ($this->connectionLevel() > 0) {
                throw new RuntimeException('host refused');
            }
        }, 500);

        $this->events = [];
        $this->assertThrows(RuntimeException::class, fn () => $this->write($write, $item->id, $item->editToken));
        self::assertSame(0, $this->changeCount());
        self::assertSame(0, $this->connectionLevel());
        self::assertSame(['Before', $trashed], [$this->stored($item->id)->getTitle(), $this->stored($item->id)->isTrashed()]);
        $held = $this->container->get('test.deferred_events');
        assert($held instanceof DeferredVaultEventDispatcher);
        self::assertSame(0, $held->pendingCount());
    }

    private function write(string $write, string $id, string $token): void
    {
        $commands = $this->items();
        assert($commands instanceof VaultItemCommandsInterface);
        match ($write) {
            'client patch'   => $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $id, $token, VaultItemPatch::none()->withTitle('After')),
            'client trash'   => $this->clientItems()->moveToTrash($this->call('alice'), $this->own('alice'), $id),
            'client restore' => $this->clientItems()->restore($this->call('alice'), $this->own('alice'), $id),
            'update'         => $commands->update($this->ref('alice'), $id, 'After', ['username' => 'v', 'password' => 'REDACTED-TEST']),
            default          => $commands->moveToTrash($this->ref('alice'), $id),
        };
    }

    /**
     * Runs the work at every such event inside a transaction; returns a counter of the runs.
     *
     * @return callable(): int
     */
    private function nestIn(string $eventName, string $work): callable
    {
        $runs    = 0;
        $running = false;
        $this->dispatcher()->addListener($eventName, function () use ($work, &$runs, &$running): void {
            if ($running || $this->connectionLevel() === 0) {
                return;
            }
            $running = true;
            ++$runs;
            $kernel = self::$kernel;
            assert($kernel instanceof VariantKernel);
            if ($work === 'main request') {
                $request  = Request::create('/no-such-page');
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                self::assertSame(404, $response->getStatusCode());
            } else {
                $application = new Application($kernel);
                $application->setAutoExit(false);
                self::assertSame(0, $application->run(new ArrayInput(['command' => 'about']), new NullOutput()));
            }
            $running = false;
        }, 1000);

        return static function () use (&$runs): int {
            return $runs;
        };
    }

    private function connectionLevel(): int
    {
        return self::hostManager($this->container)->getConnection()->getTransactionNestingLevel();
    }
}
