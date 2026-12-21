<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Nowo\VaultBundle\Doctrine\VaultEntityManager;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Service\VaultClientFoldersInterface;
use Nowo\VaultBundle\Service\VaultClientGrantsInterface;
use Nowo\VaultBundle\Service\VaultClientItemsInterface;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function count;
use function is_string;
use function method_exists;

/**
 * The 2.9 client services in a variant kernel, with every vault event recorded.
 */
trait ClientServicesSupport
{
    use HostPortsSupport;

    /** @var list<array{0: string, 1: object}> event name and event, in order */
    private array $events = [];

    private function bootClientVariant(string $variant): void
    {
        $this->bootVariant($variant);
        $this->events = [];
        foreach ((new ReflectionClass(VaultEvents::class))->getConstants() as $name) {
            assert(is_string($name));
            $this->dispatcher()->addListener($name, function (object $event) use ($name): void {
                $this->events[] = [$name, $event];
            }, -1000);
        }
    }

    private function call(string $name, string $request = 'r-1'): VaultClientCall
    {
        return new VaultClientCall($this->ref($name), new VaultClientOrigin('desktop', 'token-1', 'org-1', $request));
    }

    /** Owner key of a person's own vault. */
    private function own(string $name): string
    {
        return 'user:' . $this->id($name);
    }

    private function clientItems(): VaultClientItemsInterface
    {
        $port = $this->container->get('test.port.' . VaultClientItemsInterface::class);
        assert($port instanceof VaultClientItemsInterface);

        return $port;
    }

    private function clientFolders(): VaultClientFoldersInterface
    {
        $port = $this->container->get('test.port.' . VaultClientFoldersInterface::class);
        assert($port instanceof VaultClientFoldersInterface);

        return $port;
    }

    private function clientGrants(): VaultClientGrantsInterface
    {
        $port = $this->container->get('test.port.' . VaultClientGrantsInterface::class);
        assert($port instanceof VaultClientGrantsInterface);

        return $port;
    }

    private function origins(): VaultClientOriginStack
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

    /**
     * The recorded events with this name, oldest first.
     *
     * @return list<object>
     */
    private function eventsNamed(string $name): array
    {
        return array_values(array_map(static fn (array $entry): object => $entry[1], array_filter($this->events, static fn (array $entry): bool => $entry[0] === $name)));
    }

    /**
     * How many change events (not questions) were recorded.
     */
    private function changeCount(): int
    {
        $changes = [VaultEvents::ITEM_CHANGED, VaultEvents::FOLDER_CHANGED, VaultEvents::TAG_CHANGED, VaultEvents::GRANT_CREATED, VaultEvents::GRANT_UPDATED, VaultEvents::GRANT_REVOKED, VaultEvents::ITEM_REVEALED, VaultEvents::ITEM_COPIED];
        $count   = 0;
        foreach ($changes as $name) {
            $count += count($this->eventsNamed($name));
        }

        return $count;
    }

    private static function originOf(object $event): ?VaultClientOrigin
    {
        assert(method_exists($event, 'getClientOrigin'));
        $origin = $event->getClientOrigin();
        assert($origin === null || $origin instanceof VaultClientOrigin);

        return $origin;
    }

    /**
     * The decrypted payload as it is stored now.
     *
     * @return array<string, mixed>
     */
    private function payload(string $itemId): array
    {
        $crypto = $this->container->get(VaultPayloadCryptographerInterface::class);
        assert($crypto instanceof VaultPayloadCryptographerInterface);

        return $crypto->decrypt($this->ciphertext($itemId));
    }

    private function ciphertext(string $itemId): string
    {
        $value = self::hostManager($this->container)->getConnection()->fetchOne('SELECT ciphertext FROM vault_items WHERE id = ?', [$itemId]);
        assert(is_string($value));

        return $value;
    }

    /**
     * Changes a row behind the vault's back and forgets what it had loaded.
     *
     * @param list<mixed> $parameters
     */
    private function sql(string $statement, array $parameters): void
    {
        self::hostManager($this->container)->getConnection()->executeStatement($statement, $parameters);
        $manager = $this->container->get(VaultEntityManager::class);
        assert($manager instanceof VaultEntityManager);
        $manager->clear();
    }

    private function stored(string $itemId): VaultItem
    {
        $manager = $this->container->get(VaultEntityManager::class);
        assert($manager instanceof VaultEntityManager);
        $manager->clear();
        $item = $manager->find(VaultItem::class, $itemId);
        assert($item instanceof VaultItem);

        return $item;
    }

    /**
     * Whether a transaction that waited for a row somebody else changed is lost (MariaDB 11.6.2 and later, error 1020).
     */
    private function hasSnapshotIsolation(): bool
    {
        $connection = self::hostManager($this->container)->getConnection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return false;
        }
        $variable = $connection->fetchNumeric("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");

        return $variable !== false && $variable[1] === 'ON';
    }

    /**
     * What an application does after a call of the vault failed in its transaction. The transaction must still be open,
     * except where the server has dropped it.
     */
    private function rollBackIfOpen(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        } else {
            self::assertTrue($this->hasSnapshotIsolation(), 'the transaction of the application is gone');
        }
        self::assertFalse($connection->isTransactionActive());
    }
}
