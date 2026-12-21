<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Service;

use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultItemChangeEvent;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Service\VaultItemUpdater;
use Nowo\VaultBundle\Tests\Stub\TestUser;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * 2.9.0: ITEM_CHANGED names the fields a full save changed, never a value and never a name the vault does not know.
 */
final class VaultItemUpdaterChangedFieldsTest extends TestCase
{
    /**
     * @return iterable<string, array{0: VaultItemType, 1: array<string, mixed>, 2: array<string, mixed>, 3: list<string>|null}>
     */
    public static function payloads(): iterable
    {
        yield 'the same' => [VaultItemType::Login, ['username' => 'u', 'websites' => ['a', 'b']], ['username' => 'u', 'websites' => ['a', 'b']], []];
        yield 'a missing field is an empty one' => [VaultItemType::Login, ['username' => 'u'], ['note' => '', 'username' => 'u', 'password' => null, 'websites' => ['']], []];
        yield 'order of websites' => [VaultItemType::Login, ['websites' => ['a', 'b']], ['websites' => ['b', 'a']], ['websites']];
        yield 'several' => [VaultItemType::Login, ['username' => 'u', 'password' => 'p'], ['username' => 'v', 'password' => 'q', 'note' => 'n'], ['note', 'username', 'password']];
        yield 'a number stored by the host' => [VaultItemType::CreditCard, ['cvv' => 123], ['cvv' => '123'], []];
        yield 'file name' => [VaultItemType::Document, ['attachmentName' => 'a', 'attachmentContent' => 'eA=='], ['attachmentName' => 'b', 'attachmentContent' => 'eA=='], ['attachment']];
        yield 'file content and a field' => [VaultItemType::Document, ['attachmentName' => 'a', 'attachmentContent' => 'eA=='], ['issuedBy' => 'x', 'attachmentName' => 'a', 'attachmentContent' => 'eQ=='], ['issuedBy', 'attachment']];
        yield 'an unknown name that stays' => [VaultItemType::SecureNote, ['SECRET-NAME' => 'x', 'content' => 'a'], ['SECRET-NAME' => 'x', 'content' => 'b'], ['content']];
        yield 'an unknown name that changes' => [VaultItemType::SecureNote, ['SECRET-NAME' => 'x'], ['SECRET-NAME' => 'y'], null];
        yield 'an unknown name that goes' => [VaultItemType::SecureNote, ['SECRET-NAME' => 'x'], [], null];
        yield 'a structure under an unknown name' => [VaultItemType::SecureNote, [], ['SECRET-NAME' => (object) ['k' => 'v']], null];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $payload
     * @param list<string>|null $expected
     */
    #[Test]
    #[DataProvider('payloads')]
    public function changedFields(VaultItemType $type, array $stored, array $payload, ?array $expected): void
    {
        $crypto = $this->createMock(VaultPayloadCryptographerInterface::class);
        $crypto->expects(self::once())->method('decrypt')->willReturn($stored);
        $crypto->method('encrypt')->willReturn('new');
        $dispatcher = new EventDispatcher();
        $events     = [];
        $dispatcher->addListener('nowo_vault.item_changed', static function (VaultItemChangeEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $origin  = new VaultClientOrigin('desktop', 't', 'c', 'r');
        $stack   = new VaultClientOriginStack();
        $user    = new TestUser('u-1');
        $item    = new VaultItem($type, 'T', $user, 'old');
        $updater = new VaultItemUpdater($this->createMock(VaultItemRepositoryInterface::class), $crypto, $dispatcher, null, $stack);

        $stack->run($origin, static fn (): VaultItem => $updater->update($item, 'T', $payload, null, $user));

        self::assertCount(1, $events);
        self::assertSame($expected, $events[0]->getChangedFields());
        self::assertSame($origin, $events[0]->getClientOrigin());
    }
}
