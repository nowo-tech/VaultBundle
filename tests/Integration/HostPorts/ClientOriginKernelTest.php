<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultFolderChangeEvent;
use Nowo\VaultBundle\Event\VaultItemAccessCheckEvent;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Nowo\VaultBundle\View\VaultItemView;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function assert;
use function method_exists;

/**
 * 2.9.0: the compiled container gives the origin stack to the services that build events, and without a kernel reset
 * (FrankenPHP worker mode) nothing of a client call stays for the next one.
 */
final class ClientOriginKernelTest extends KernelTestCase
{
    use HostPortsSupport;

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    #[Test]
    public function eventsCarryTheOriginOnlyWhileTheCallRuns(): void
    {
        $this->bootVariant('private_id_new_worker');
        $alice  = $this->ref('alice');
        $origin = new VaultClientOrigin('desktop', 't-1', 'c-1', 'r-1');
        $stack  = $this->stack();
        $seen   = [];
        foreach ([VaultEvents::ITEM_CREATE_CHECK, VaultEvents::ITEM_ACCESS_CHECK, VaultEvents::FOLDER_ACCESS_CHECK, VaultEvents::ITEM_READ_ONLY_RESOLVE, VaultEvents::FOLDER_CHANGED, VaultEvents::TAG_CHANGED, VaultEvents::ITEM_CHANGED] as $name) {
            $this->dispatcher()->addListener($name, static function (object $event) use (&$seen, $name): void {
                assert(method_exists($event, 'getClientOrigin'));
                $seen[$name][] = $event->getClientOrigin();
            });
        }
        $calls = function (string $suffix) use ($alice): void {
            $folder = $this->folders()->create($alice, 'F' . $suffix);
            $item   = $this->items()->create($alice, VaultItemType::SecureNote, 'N', ['notes' => 'x'], $folder->id, ['tag' . $suffix]);
            $this->folders()->rename($alice, $folder->id, 'G' . $suffix);
            $this->items()->moveToTrash($alice, $item->id);
            $this->folders()->moveToTrash($alice, $folder->id);
        };

        $stack->run($origin, static fn () => $calls('1'));
        self::assertNull($stack->current());
        self::assertArrayHasKey(VaultEvents::ITEM_CREATE_CHECK, $seen);
        self::assertArrayHasKey(VaultEvents::ITEM_ACCESS_CHECK, $seen);
        self::assertArrayHasKey(VaultEvents::FOLDER_ACCESS_CHECK, $seen);
        self::assertArrayHasKey(VaultEvents::FOLDER_CHANGED, $seen);
        self::assertArrayHasKey(VaultEvents::TAG_CHANGED, $seen);
        self::assertArrayHasKey(VaultEvents::ITEM_CHANGED, $seen);
        foreach ($seen as $name => $origins) {
            foreach ($origins as $found) {
                self::assertSame($origin, $found, $name);
            }
        }

        $seen = [];
        $calls('2');
        self::assertNotSame([], $seen);
        foreach ($seen as $name => $origins) {
            foreach ($origins as $found) {
                self::assertNull($found, $name);
            }
        }
    }

    #[Test]
    public function aFailingListenerLeavesNoOriginAndFolderEventsNameThePerson(): void
    {
        $this->bootVariant('private_id_new_worker');
        $alice  = $this->ref('alice');
        $item   = $this->items()->create($alice, VaultItemType::SecureNote, 'N', ['notes' => 'x']);
        $stack  = $this->stack();
        $fails  = static fn (VaultItemAccessCheckEvent $event): never => throw new RuntimeException('listener');
        $actors = [];
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, $fails);
        $this->assertThrows(RuntimeException::class, fn (): VaultItemView => $stack->run(new VaultClientOrigin('desktop', 't', 'c', 'r'), fn (): VaultItemView => $this->items()->moveToTrash($alice, $item->id)));
        self::assertNull($stack->current());

        $this->dispatcher()->addListener(VaultEvents::FOLDER_CHANGED, static function (VaultFolderChangeEvent $event) use (&$actors): void {
            $actors[$event->getKind()] = $event->getActorId();
        });
        $folder = $this->folders()->create($alice, 'F');
        $this->folders()->rename($alice, $folder->id, 'G');
        $this->folders()->moveToTrash($alice, $folder->id);
        $this->folders()->restore($alice, $folder->id);
        $this->folders()->moveToTrash($alice, $folder->id);
        $this->folders()->purge($alice, $folder->id);
        $id = $this->id('alice');
        self::assertSame(['created' => $id, 'renamed' => $id, 'trashed' => $id, 'restored' => $id, 'purged' => $id], $actors);
    }

    private function stack(): VaultClientOriginStack
    {
        $stack = $this->container->get('test.client_origins');
        assert($stack instanceof VaultClientOriginStack);

        return $stack;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->container->get('event_dispatcher');
        assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }
}
