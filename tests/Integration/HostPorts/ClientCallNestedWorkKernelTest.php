<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function assert;

/**
 * 2.9.0: a host listener runs a console command or a main request inside a client call. Both are boundaries for the
 * vault's memos, but the call goes on afterwards and keeps its origin; the next call sees nothing of it.
 */
final class ClientCallNestedWorkKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function nestedWork(): iterable
    {
        foreach (['command', 'main request', 'failing command'] as $work) {
            yield $work . ', no kernel reset' => ['private_id_new_worker', $work];
            yield $work . ', kernel reset' => ['private_id_new', $work];
        }
    }

    #[Test]
    #[DataProvider('nestedWork')]
    public function theCallKeepsItsOrigin(string $variant, string $work): void
    {
        $this->bootClientVariant($variant);
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', ['password' => 'REDACTED-TEST']);
        $runs = 0;
        $nest = function () use ($work, &$runs): void {
            ++$runs;
            $this->nested($work);
        };
        // The first question of the call: every later event comes after the nested work.
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, $nest, 1000);

        $this->events = [];
        self::assertSame('REDACTED-TEST', $this->clientItems()->reveal($this->call('alice', 'r-1'), $this->own('alice'), $item->id, 'password', 'reveal')->get());
        $this->dispatcher()->removeListener(VaultEvents::ITEM_ACCESS_CHECK, $nest);
        self::assertGreaterThan(0, $runs);
        self::assertNull($this->origins()->current());
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_FIELD_REVEAL_CHECK));
        foreach ([...$this->eventsNamed(VaultEvents::ITEM_FIELD_REVEAL_CHECK), ...$this->eventsNamed(VaultEvents::ITEM_REVEALED)] as $event) {
            self::assertSame('r-1', self::originOf($event)?->requestId);
        }
        $revealed = $this->eventsNamed(VaultEvents::ITEM_REVEALED)[0] ?? null;
        assert($revealed instanceof VaultItemRevealedEvent);
        self::assertSame('desktop', $revealed->getChannel());

        // The next call has its own origin, and code outside a call has none.
        $this->events = [];
        $this->clientItems()->view($this->call('alice', 'r-2'), $this->own('alice'), $item->id);
        foreach ($this->events as [$name, $event]) {
            self::assertSame('r-2', self::originOf($event)?->requestId, $name);
        }
        $this->events = [];
        $this->items()->moveToTrash($this->ref('alice'), $item->id);
        self::assertNotSame([], $this->events);
        foreach ($this->events as [$name, $event]) {
            self::assertNull(self::originOf($event), $name);
        }
    }

    private function nested(string $work): void
    {
        $kernel = self::$kernel;
        assert($kernel instanceof VariantKernel);
        if ($work === 'main request') {
            // Twice: the kernel resets its services before the second main request.
            foreach ([1, 2] as $_) {
                $request  = Request::create('/no-such-page');
                $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST);
                $kernel->terminate($request, $response);
                self::assertSame(404, $response->getStatusCode());
            }

            return;
        }

        $application = new Application($kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        try {
            self::assertSame(0, $application->run(new ArrayInput($work === 'command' ? ['command' => 'about'] : ['command' => 'about', '--no-such-option' => true]), new NullOutput()));
        } catch (InvalidOptionException $exception) {
            self::assertSame('failing command', $work, $exception->getMessage());
        }
    }
}
