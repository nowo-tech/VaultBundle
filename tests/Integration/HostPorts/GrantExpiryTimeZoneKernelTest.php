<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultGrantChangeEvent;
use Nowo\VaultBundle\Event\VaultGrantPolicyCheckEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Repository\VaultGrantExpiryRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultGrantRepositoryInterface;
use Nowo\VaultBundle\Service\VaultGrantResult;
use Nowo\VaultBundle\Service\VaultGrantService;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function assert;
use function date_default_timezone_get;
use function date_default_timezone_set;

/**
 * 2.10.0 (audit ZOF-I3): a grant ends at the instant the caller gave, whatever zone the caller and the server use. The
 * column has no zone, so an expiry in another zone used to move by the offset between the two.
 */
#[Group('database')]
final class GrantExpiryTimeZoneKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private string $serverZone = '';

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    protected function setUp(): void
    {
        $this->serverZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->serverZone);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: VaultResourceType}>
     */
    public static function calls(): iterable
    {
        // Server zone and zone of the caller, both sides of UTC.
        foreach ([['UTC', '+09:00'], ['UTC', '-10:00'], ['Asia/Tokyo', 'UTC'], ['Pacific/Honolulu', 'UTC'], ['Asia/Kolkata', '-08:00'], ['America/Los_Angeles', '+05:30']] as [$server, $caller]) {
            foreach (['service', 'commands', 'client'] as $via) {
                yield $server . ' server, ' . $caller . ' caller, item, ' . $via => [$server, $caller, $via, VaultResourceType::Item];
            }
            foreach (['service', 'commands'] as $via) {
                yield $server . ' server, ' . $caller . ' caller, folder, ' . $via => [$server, $caller, $via, VaultResourceType::Folder];
            }
        }
    }

    #[Test]
    #[DataProvider('calls')]
    public function theGrantEndsAtTheInstantTheCallerGave(string $server, string $caller, string $via, VaultResourceType $type): void
    {
        date_default_timezone_set($server);
        $this->bootClientVariant('private_id_new_worker');
        $folder  = $this->folders()->create($this->ref('alice'), 'F');
        $item    = $this->items()->create($this->ref('alice'), VaultItemType::SecureNote, 'N', ['content' => 'x'], $folder->id);
        $target  = $type === VaultResourceType::Item ? $item->id : $folder->id;
        $service = $this->container->get(VaultGrantService::class);
        assert($service instanceof VaultGrantService);
        $grant = fn (DateTimeImmutable $expiresAt): VaultGrantResult => match ($via) {
            'commands' => $this->grants()->grant($this->ref('alice'), $type, $target, GranteeType::User, $this->id('bob'), VaultPermission::Read, $expiresAt)->result
                ?? throw new VaultAccessDeniedException(),
            'client' => $this->clientGrants()->grantItem($this->call('alice'), $this->own('alice'), $target, GranteeType::User, $this->id('bob'), VaultPermission::Read, $expiresAt)->result
                ?? throw new VaultAccessDeniedException(),
            default => $service->grantAs($this->users['alice'], $type, $target, GranteeType::User, $this->id('bob'), VaultPermission::Read, $expiresAt),
        };

        $now       = (new DateTimeImmutable())->setTime((int) (new DateTimeImmutable())->format('H'), (int) (new DateTimeImmutable())->format('i'));
        $expiresAt = $now->modify('+2 hours')->setTimezone(new DateTimeZone($caller));
        self::assertSame(VaultGrantResult::Created, $grant($expiresAt));

        $rows = $this->container->get(VaultGrantRepositoryInterface::class);
        assert($rows instanceof VaultGrantRepositoryInterface && $rows instanceof VaultGrantExpiryRepositoryInterface);
        // Read the row again, not the object in memory.
        $this->sql('UPDATE vault_grants SET id = id WHERE id = ?', ['none']);
        $stored = $rows->findByResource($type, $target)[0] ?? null;
        self::assertSame($expiresAt->getTimestamp(), $stored?->getExpiresAt()?->getTimestamp(), 'the same instant');
        self::assertSame(VaultGrantResult::Unchanged, $grant($expiresAt), 'the same instant again changes nothing');
        self::assertSame(VaultGrantResult::Unchanged, $grant($expiresAt->setTimezone(new DateTimeZone('+01:00'))), 'nor does the same instant written in another zone');

        // The host rule and the notification see that instant too.
        $check   = $this->eventsNamed(VaultEvents::GRANT_POLICY_CHECK)[0] ?? null;
        $created = $this->eventsNamed(VaultEvents::GRANT_CREATED)[0] ?? null;
        assert($check instanceof VaultGrantPolicyCheckEvent && $created instanceof VaultGrantChangeEvent);
        self::assertSame($expiresAt->getTimestamp(), $check->getExpiresAt()?->getTimestamp());

        // The queries compare the instant, whatever zone the clock answers in.
        foreach (['UTC', $server, $caller] as $zone) {
            $clock = new DateTimeZone($zone);
            self::assertSame(0, $rows->countExpired($expiresAt->modify('-1 minute')->setTimezone($clock)), $zone);
            self::assertSame(1, $rows->countExpired($expiresAt->modify('+1 minute')->setTimezone($clock)), $zone);
            self::assertCount(1, $rows->findExpired($expiresAt->modify('+1 minute')->setTimezone($clock), 10), $zone);
            self::assertFalse($rows->deleteExpired($stored->getId(), $expiresAt->modify('-1 minute')->setTimezone($clock)), $zone);
        }

        // It opens the item now, and no longer once that instant has passed.
        self::assertSame($item->id, $this->clientItems()->view($this->call('bob'), $this->own('alice'), $item->id)->item->id);
        $this->sql('UPDATE vault_grants SET expires_at = ? WHERE id = ?', [(new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $stored->getId()]);
        $this->assertThrows(VaultAccessDeniedException::class, fn (): mixed => $this->clientItems()->view($this->call('bob'), $this->own('alice'), $item->id));
        self::assertTrue($rows->deleteExpired($stored->getId(), (new DateTimeImmutable())->setTimezone(new DateTimeZone($caller))));
    }
}
