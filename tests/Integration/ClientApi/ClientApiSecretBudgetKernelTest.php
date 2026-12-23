<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultRevealThrottledEvent;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Service\VaultFieldRevealer;
use Nowo\VaultBundle\Service\VaultPersonalDataExporter;
use Nowo\VaultBundle\Support\VaultRevealedValue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_column;
use function array_fill;
use function array_map;
use function assert;
use function count;
use function ksort;

/**
 * 2.11.0: `client_api.secret_access_rate_limit`: requests of clients that open values have a budget of their own (here 3 a
 * minute), exact and per person, and the web budget (here 4 a minute) is not spent by them, nor theirs by the web.
 */
#[Group('database')]
final class ClientApiSecretBudgetKernelTest extends KernelTestCase
{
    use ClientApiSupport;

    private const VARIANT = 'private_id_new_worker_api_apisecret';

    #[Test]
    public function everyClientRequestCountsAndARefusedOneCountsNothing(): void
    {
        $this->bootApi(self::VARIANT);
        $id = $this->login('alice', 'T', ['password' => 'FAKE-FIXTURE']);
        // The same item again counts too: the budget is of requests, the item limit of items.
        self::json($this->reveal('alice', $id));
        self::json($this->reveal('alice', $id, purpose: 'copy'));
        self::json($this->reveal('alice', $id, 'details'));
        $refused = $this->reveal('alice', $id);
        self::assertError(429, 'rate_limited', $refused);
        self::assertSame('60', $refused->headers->get('Retry-After'));
        self::assertSame(3, $this->budgetRows('alice'));
        self::assertSame(1, $this->itemRows('alice'));

        $throttled = $this->eventsNamed(VaultEvents::REVEAL_THROTTLED);
        self::assertCount(1, $throttled);
        self::assertInstanceOf(VaultRevealThrottledEvent::class, $throttled[0]);
        self::assertSame([$this->id('alice'), $id, VaultRevealThrottledEvent::WINDOW_CLIENT_SECRET_ACCESS, 'org-1', 'session-alice', 'desktop'], [
            $throttled[0]->getActorId(),
            $throttled[0]->getItemId(),
            $throttled[0]->getWindow(),
            $throttled[0]->getClientOrigin()?->contextKey,
            $throttled[0]->getClientOrigin()?->tokenId,
            $throttled[0]->getClientOrigin()?->channel,
        ]);
        self::assertSame([2, 1], [count($this->eventsNamed(VaultEvents::ITEM_REVEALED)), count($this->eventsNamed(VaultEvents::ITEM_COPIED))]);

        // A listener that throws changes nothing.
        $this->dispatcher()->addListener(VaultEvents::REVEAL_THROTTLED, static function (): never { throw new RuntimeException('listener'); });
        self::assertError(429, 'rate_limited', $this->reveal('alice', $id));
        self::assertSame(3, $this->budgetRows('alice'));

        // Another person has a budget of their own; the window moves on.
        self::json($this->reveal('bob', $this->login('bob', 'B')));
        $this->clock()->modify('+59 seconds');
        self::assertSame('1', $this->reveal('alice', $id)->headers->get('Retry-After'));
        $this->clock()->modify('+1 second');
        self::json($this->reveal('alice', $id));
        self::assertSame(1, $this->budgetRows('alice'), 'rows outside the window are deleted');
    }

    #[Test]
    public function theWebAndTheClientsDoNotSpendEachOthersBudget(): void
    {
        $this->bootApi(self::VARIANT);
        $id       = $this->login('alice', 'T', ['password' => 'FAKE-FIXTURE']);
        $revealer = $this->container->get(VaultFieldRevealer::class);
        assert($revealer instanceof VaultFieldRevealer);
        $web = fn (): VaultRevealedValue => $revealer->reveal($this->users['alice'], $this->stored($id), 'password');

        for ($i = 0; $i < 3; ++$i) {
            self::json($this->reveal('alice', $id));
        }
        // Requests the client budget refuses spend nothing of the web either (`reveal.rate_limit` is 4 a minute here too).
        for ($i = 0; $i < 5; ++$i) {
            self::assertError(429, 'rate_limited', $this->reveal('alice', $id));
        }
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('FAKE-FIXTURE', $web()->get());
        }
        try {
            $web();
            self::fail('The web budget is spent.');
        } catch (VaultRevealRefusedException $refused) {
            self::assertSame([VaultRevealRefusedException::THROTTLED, VaultRevealThrottledEvent::WINDOW_SECRET_ACCESS], [$refused->getReason(), $refused->getWindow()]);
        }
        self::assertError(429, 'rate_limited', $this->reveal('alice', $id));
        $windows = array_map(static fn (object $event): string => $event instanceof VaultRevealThrottledEvent ? $event->getWindow() : '', $this->eventsNamed(VaultEvents::REVEAL_THROTTLED));
        self::assertSame([...array_fill(0, 5, VaultRevealThrottledEvent::WINDOW_CLIENT_SECRET_ACCESS), VaultRevealThrottledEvent::WINDOW_SECRET_ACCESS, VaultRevealThrottledEvent::WINDOW_CLIENT_SECRET_ACCESS], $windows);

        // A client call of the application itself is a client call: its own budget, not the web one.
        $this->clock()->modify('+60 seconds');
        $cache = $this->container->get('cache.app');
        assert($cache instanceof CacheItemPoolInterface);
        $cache->clear();
        for ($i = 0; $i < 3; ++$i) {
            $this->clientItems()->reveal($this->call('alice'), $this->own('alice'), $id, 'password', 'reveal');
        }
        self::assertSame(3, $this->budgetRows('alice'));
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('FAKE-FIXTURE', $web()->get());
        }
    }

    #[Test]
    public function thePersonalDataServicesKnowTheBudgetRowsWithoutAnItem(): void
    {
        $this->bootApi(self::VARIANT);
        $id = $this->login('alice', 'T');
        self::json($this->reveal('alice', $id));
        $exporter = $this->container->get('test.personal_data_exporter');
        assert($exporter instanceof VaultPersonalDataExporter);
        $uses = $exporter->export($this->id('alice'))['client_item_uses'];
        self::assertCount(2, $uses);
        $byKind = array_column($uses, 'item_id', 'kind');
        ksort($byKind);
        self::assertSame(['read' => $id, VaultClientTables::KIND_SECRET_ACCESS => ''], $byKind);
    }

    private function budgetRows(string $name): int
    {
        return (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_client_item_uses WHERE person_key = ? AND kind = ?', [VaultClientTables::personKey($this->id($name)), VaultClientTables::KIND_SECRET_ACCESS]);
    }

    private function itemRows(string $name): int
    {
        return (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_client_item_uses WHERE person_key = ? AND kind = ?', [VaultClientTables::personKey($this->id($name)), 'read']);
    }
}
