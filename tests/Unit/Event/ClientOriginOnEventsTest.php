<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Event;

use DateTimeImmutable;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultFieldRevealCheckEvent;
use Nowo\VaultBundle\Event\VaultFolderChangeEvent;
use Nowo\VaultBundle\Event\VaultGrantPolicyCheckEvent;
use Nowo\VaultBundle\Event\VaultHealthAccessCheckEvent;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Event\VaultRevealThrottledEvent;
use Nowo\VaultBundle\Event\VaultSearchScopesEvent;
use Nowo\VaultBundle\Event\VaultTagChangeEvent;
use Nowo\VaultBundle\Internal\DeferredVaultEventDispatcher;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Repository\VaultFolderRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultScopeTagRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultTagRepositoryInterface;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Service\VaultFieldRevealer;
use Nowo\VaultBundle\Service\VaultFolderService;
use Nowo\VaultBundle\Service\VaultTagService;
use Nowo\VaultBundle\Service\VaultTrashService;
use Nowo\VaultBundle\Support\VaultRevealedValue;
use Nowo\VaultBundle\Tests\Stub\TestUser;
use Nowo\VaultBundle\Tests\Support\RecordingLogger;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Nowo\VaultBundle\ValueObject\VaultUserRef;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_map;
use function basename;
use function glob;
use function sort;

/**
 * 2.9.0: every event says whether an API client caused it, and folder and tag events name the acting user.
 */
final class ClientOriginOnEventsTest extends TestCase
{
    /** Events that carry the origin of a client call. */
    private const WITH_ORIGIN = [
        'VaultClientDeniedEvent', 'VaultClientLimitReachedEvent', 'VaultClientLoggedOutEvent',
        'VaultFieldRevealCheckEvent', 'VaultFolderAccessCheckEvent', 'VaultFolderChangeEvent', 'VaultGrantChangeEvent',
        'VaultGrantListQueryEvent', 'VaultGrantPolicyCheckEvent', 'VaultHealthAccessCheckEvent', 'VaultItemAccessCheckEvent',
        'VaultItemChangeEvent', 'VaultItemCreateCheckEvent', 'VaultItemListQueryEvent', 'VaultItemListResultEvent',
        'VaultItemReadOnlyEvent', 'VaultItemRevealedEvent', 'VaultRevealFailedEvent', 'VaultRevealThrottledEvent',
        'VaultSearchScopesEvent', 'VaultTagChangeEvent',
    ];

    /** Events of features no client call reaches. Decide here when you add an event class. */
    private const WITHOUT_ORIGIN = [
        'VaultBrowserExtensionAuthEvent', 'VaultCatalogueAccessCheckEvent', 'VaultExtensionTokenRevokedEvent',
        'VaultHealthReportGeneratedEvent', 'VaultItemsExportedEvent', 'VaultPersonalDataErasedEvent',
    ];

    #[Test]
    public function everyEventClassIsDecided(): void
    {
        $classes = array_map(static fn (string $file): string => basename($file, '.php'), glob(__DIR__ . '/../../../src/Event/*Event.php') ?: []);
        $decided = [...self::WITH_ORIGIN, ...self::WITHOUT_ORIGIN];
        sort($classes);
        sort($decided);
        self::assertSame($decided, $classes, 'A new event class needs a decision about the client origin.');

        foreach (self::WITH_ORIGIN as $name) {
            /** @var class-string $class */
            $class     = 'Nowo\\VaultBundle\\Event\\' . $name;
            $parameter = null;
            foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $candidate) {
                $parameter = $candidate->getName() === 'clientOrigin' ? $candidate : $parameter;
            }
            self::assertNotNull($parameter, $name);
            self::assertTrue($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null, $name . ': optional, null by default');
            $type = $parameter->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            self::assertSame(VaultClientOrigin::class, $type->getName());
        }
    }

    #[Test]
    public function folderAndTagEventsNameTheActorAndTheOrigin(): void
    {
        $actor      = new TestUser('u-2');
        $origin     = new VaultClientOrigin('desktop', 't', 'c', 'r');
        $stack      = new VaultClientOriginStack();
        $dispatcher = new EventDispatcher();
        $seen       = [];
        $record     = static function (VaultFolderChangeEvent|VaultTagChangeEvent $event) use (&$seen): void {
            $seen[] = [$event->getKind(), $event->getActorId(), $event->getOwnerKey(), $event->getClientOrigin()];
        };
        $dispatcher->addListener('nowo_vault.folder_changed', $record);
        $dispatcher->addListener('nowo_vault.tag_changed', $record);

        $folders = new VaultFolderService($this->createMock(VaultFolderRepositoryInterface::class), null, $dispatcher, null, $stack);
        $trash   = new VaultTrashService($this->createMock(VaultItemRepositoryInterface::class), $this->createMock(VaultFolderRepositoryInterface::class), eventDispatcher: $dispatcher, origins: $stack);
        $tags    = new VaultTagService($this->createMockForIntersectionOfInterfaces([VaultTagRepositoryInterface::class, VaultScopeTagRepositoryInterface::class]), $this->createMock(VaultItemRepositoryInterface::class), $dispatcher, null, $stack);
        $folder  = $folders->create('F', new TestUser('u-1'));

        $seen = [];
        $stack->run($origin, static function () use ($folders, $trash, $tags, $folder, $actor): void {
            $folders->rename($folder, 'G', $actor);
            $trash->moveFolderToTrash($folder, $actor);
            $trash->restoreFolder($folder, $actor);
            $trash->purgeFolder($folder, $actor);
            $tags->findOrCreateInScope('org-1', 'work', $actor);
        });
        $folders->rename($folder, 'H', $actor);

        self::assertSame([
            ['renamed', 'u-2', 'user:u-1', $origin],
            ['trashed', 'u-2', 'user:u-1', $origin],
            ['restored', 'u-2', 'user:u-1', $origin],
            ['purged', 'u-2', 'user:u-1', $origin],
            ['created', 'u-2', 'scope:org-1', $origin],
            ['renamed', 'u-2', 'user:u-1', null],
        ], $seen);
    }

    #[Test]
    public function aHeldEventKeepsTheOriginItWasBuiltWith(): void
    {
        $origin     = new VaultClientOrigin('desktop', 't', 'c', 'r');
        $stack      = new VaultClientOriginStack();
        $dispatcher = new EventDispatcher();
        $deferred   = new DeferredVaultEventDispatcher($dispatcher);
        $seen       = [];
        $dispatcher->addListener('nowo_vault.folder_changed', static function (VaultFolderChangeEvent $event) use (&$seen, $stack): void {
            $seen[] = [$event->getClientOrigin(), $stack->current()];
        });
        $folders = new VaultFolderService($this->createMock(VaultFolderRepositoryInterface::class), null, $deferred, null, $stack);

        $deferred->deferWhile(static fn (): VaultFolder => $stack->run($origin, static fn (): VaultFolder => $folders->create('F', new TestUser('u-1'))));

        self::assertSame([[$origin, null]], $seen, 'sent after the call ended, with its origin');
    }

    #[Test]
    public function theRevealerUsesTheChannelOfTheCall(): void
    {
        $crypto = $this->createMock(VaultPayloadCryptographerInterface::class);
        $crypto->method('decrypt')->willReturn(['password' => 'REDACTED-TEST']);
        $user       = new TestUser('u-1');
        $item       = new VaultItem(VaultItemType::Login, 'T', $user, 'c');
        $origin     = new VaultClientOrigin('desktop', 't', 'c', 'r');
        $stack      = new VaultClientOriginStack();
        $logger     = new RecordingLogger();
        $dispatcher = new EventDispatcher();
        $seen       = [];
        $record     = static function (VaultFieldRevealCheckEvent|VaultItemRevealedEvent $event) use (&$seen): void {
            $seen[] = [$event->getChannel(), $event->getClientOrigin()];
        };
        $dispatcher->addListener('nowo_vault.item_field_reveal_check', $record);
        $dispatcher->addListener('nowo_vault.item_revealed', $record);
        $revealer = new VaultFieldRevealer($crypto, $dispatcher, logger: $logger, origins: $stack);

        $stack->run($origin, static fn (): VaultRevealedValue => $revealer->reveal($user, $item, 'password'));
        $revealer->reveal($user, $item, 'password');

        self::assertSame([['desktop', $origin], ['desktop', $origin], ['web', null], ['web', null]], $seen);
        self::assertSame(['desktop', 'web'], array_map(static fn (array $record): mixed => $record['context']['channel'], $logger->records));
    }

    #[Test]
    public function anEventBuiltByAHostHasNoOrigin(): void
    {
        $event = new VaultGrantPolicyCheckEvent(new TestUser('u-1'), VaultResourceType::Item, 'i', GranteeType::User, 'g', VaultPermission::Read, null);
        self::assertNull($event->getClientOrigin());
        self::assertNull((new VaultTagChangeEvent(null, 't', 'scope:x', 'created', new DateTimeImmutable()))->getClientOrigin());
    }

    #[Test]
    public function healthThrottleAndSearchEventsGiveTheirOrigin(): void
    {
        foreach ([null, new VaultClientOrigin('desktop', 't', 'c', 'r')] as $origin) {
            self::assertSame($origin, (new VaultHealthAccessCheckEvent(new TestUser('u-1'), 'scope:x', false, $origin))->getClientOrigin());
            self::assertSame($origin, (new VaultRevealThrottledEvent('u-1', 'i', 'minute', $origin))->getClientOrigin());
            self::assertSame($origin, (new VaultSearchScopesEvent(VaultUserRef::ofId('u-1'), $origin))->getClientOrigin());
        }
    }
}
