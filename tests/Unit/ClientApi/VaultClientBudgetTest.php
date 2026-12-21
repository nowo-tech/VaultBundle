<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\ClientApi;

use DateTimeImmutable;
use Nowo\VaultBundle\ClientApi\VaultClientBudget;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

use function array_keys;
use function implode;
use function time;

final class VaultClientBudgetTest extends TestCase
{
    #[Test]
    public function eachAddressAndSessionHasItsOwnMinute(): void
    {
        $clock  = new MockClock('@' . time());
        $budget = new VaultClientBudget(new ArrayAdapter(), 2, 3, $clock);
        self::assertSame([null, null, 60], [$budget->spendAddress('192.0.2.1'), $budget->spendAddress('192.0.2.1'), $budget->spendAddress('192.0.2.1')]);
        self::assertNull($budget->spendAddress('192.0.2.2'));
        self::assertSame([null, null, null, 60], [$budget->spendToken('s'), $budget->spendToken('s'), $budget->spendToken('s'), $budget->spendToken('s')]);
        self::assertNull($budget->spendToken('S'));
        $clock->sleep(45);
        self::assertSame(15, $budget->spendAddress('192.0.2.1'));
        $clock->sleep(15);
        self::assertNull($budget->spendAddress('192.0.2.1'));
    }

    #[Test]
    public function anIpv6NetworkAndAMappedAddressAreOneAddress(): void
    {
        $budget = new VaultClientBudget(new ArrayAdapter(), 1, 1);
        self::assertNull($budget->spendAddress('2001:db8:0:1::1'));
        self::assertNotNull($budget->spendAddress('2001:db8:0:1:ffff::2'));
        self::assertNull($budget->spendAddress('2001:db8:0:2::1'));
        self::assertNull($budget->spendAddress('192.0.2.1'));
        self::assertNotNull($budget->spendAddress('::ffff:192.0.2.1'));
        self::assertNull($budget->spendAddress(null));
        self::assertNotNull($budget->spendAddress('not an address'));
    }

    #[Test]
    public function theCacheHoldsNoAddressAndABrokenEntryStartsAgain(): void
    {
        $cache  = new ArrayAdapter();
        $budget = new VaultClientBudget($cache, 1, 1, new MockClock(new DateTimeImmutable('@' . time())));
        $budget->spendToken('session-1');
        $keys = array_keys($cache->getValues());
        self::assertCount(1, $keys);
        self::assertStringNotContainsString('session-1', implode('', $keys));
        $cache->save($cache->getItem($keys[0])->set(['count' => 'many']));
        self::assertNull($budget->spendToken('session-1'));
        self::assertNotNull($budget->spendToken('session-1'));
    }
}
