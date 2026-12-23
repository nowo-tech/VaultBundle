<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use InvalidArgumentException;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultClientDeniedEvent;
use Nowo\VaultBundle\Event\VaultClientLimitReachedEvent;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultFieldRevealCheckEvent;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Event\VaultRevealFailedEvent;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Service\VaultPersonalDataEraser;
use Nowo\VaultBundle\Service\VaultPersonalDataExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

use function array_column;
use function array_diff;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function in_array;
use function range;
use function str_repeat;
use function strtotime;

/**
 * 2.10.0: `POST /items/{id}/reveal`: one value or the fields that are not secret, the exact item limit, and no value anywhere
 * when a step fails.
 */
#[Group('database')]
final class ClientApiRevealKernelTest extends KernelTestCase
{
    use ClientApiSupport;

    #[Test]
    public function oneFieldIsShownOrCopiedAndAudited(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T', ['password' => 'VALUE-1', 'websites' => ['https://a.example']]);
        self::assertSame(['ok' => true, 'field' => 'password', 'purpose' => 'show', 'value' => 'VALUE-1'], self::json($this->reveal('alice', $id)));
        self::assertSame(['ok' => true, 'field' => 'password', 'purpose' => 'copy', 'value' => 'VALUE-1'], self::json($this->reveal('alice', $id, purpose: 'copy')));

        $shown  = $this->eventsNamed(VaultEvents::ITEM_REVEALED);
        $copied = $this->eventsNamed(VaultEvents::ITEM_COPIED);
        self::assertCount(1, $shown);
        self::assertCount(1, $copied);
        foreach ([[$shown[0], 'reveal'], [$copied[0], 'copy']] as [$event, $purpose]) {
            self::assertInstanceOf(VaultItemRevealedEvent::class, $event);
            self::assertSame([['password'], $purpose, 'desktop'], [$event->getFields(), $event->getPurpose(), $event->getChannel()]);
            self::assertSame(['desktop', 'session-alice', 'org-1', 'request-1', null], array_values((array) self::originOf($event)));
        }
    }

    #[Test]
    public function aFieldThatIsNotRevealableIsNotFound(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T');
        foreach (['username', 'nothing', 'attachmentContent', 'attachment'] as $field) {
            self::assertError(404, 'not_found', $this->reveal('alice', $id, $field));
        }
        self::assertSame(1, $this->changeCount(), 'only the creation');
        self::assertSame([], $this->uses());
    }

    #[Test]
    public function theBodyIsChecked(): void
    {
        $this->bootApi();
        $id    = $this->login('alice', 'T');
        $check = ['X-Vault-Check' => $this->proof('alice')];
        $path  = '/items/' . $id . '/reveal';
        foreach ([
            [['field' => 'password', 'purpose' => 'show', 'reason' => 'x'], 422, 'unknown_field', ['reason']],
            [['purpose' => 'show'], 422, 'validation_failed', ['field']],
            [['field' => ['password'], 'purpose' => 'view'], 422, 'validation_failed', ['field', 'purpose']],
            [['field' => ''], 422, 'validation_failed', ['field', 'purpose']],
            ['', 422, 'validation_failed', ['field', 'purpose']],
            ['{', 400, 'invalid_json', null],
            ['["password"]', 400, 'invalid_json', null],
            ['{"field":"' . str_repeat('a', 5000) . '"}', 413, 'payload_too_large', null],
        ] as [$body, $status, $error, $fields]) {
            $response = $this->api('alice', 'POST', $path, $body, $check);
            self::assertError($status, $error, $response);
            self::assertSame($fields, self::json($response, $status)['fields'] ?? null);
        }
        self::assertError(415, 'unsupported_media_type', $this->api('alice', 'POST', $path, 'field=password', $check + ['Content-Type' => 'application/x-www-form-urlencoded']));
        self::assertError(422, 'unknown_field', $this->api('alice', 'POST', $path . '?field=password', ['field' => 'password', 'purpose' => 'show'], $check));
        self::assertSame(1, $this->changeCount(), 'only the creation');
    }

    /**
     * @return iterable<string, array{0: VaultItemType}>
     */
    public static function types(): iterable
    {
        foreach (VaultItemType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    /**
     * Test plan 6: `details` of every type.
     */
    #[Test]
    #[DataProvider('types')]
    public function detailsNeverHaveASecretField(VaultItemType $type): void
    {
        $this->bootApi();
        $names   = VaultItemFormData::payloadFields($type);
        $secret  = VaultItemFormData::secretPayloadFields($type);
        $open    = array_values(array_diff($names, $secret));
        $payload = [];
        foreach ($names as $name) {
            $payload[$name] = $name === 'websites' ? ['https://a.example'] : (in_array($name, $secret, true) ? 'SECRET' : 'open ' . $name);
        }
        $id       = $this->items()->create($this->ref('alice'), $type, 'T', $payload)->id;
        $response = $this->reveal('alice', $id, 'details');
        self::assertStringNotContainsString('SECRET', (string) $response->getContent());
        if ($open === []) {
            self::assertError(404, 'not_found', $response);
            self::assertSame(1, $this->changeCount(), 'only the creation');

            return;
        }
        $expected = [];
        foreach ($open as $name) {
            $expected[$name] = $payload[$name];
        }
        self::assertSame(['ok' => true, 'field' => 'details', 'purpose' => 'show', 'values' => $expected], self::json($response));
        $audit = $this->eventsNamed(VaultEvents::ITEM_REVEALED);
        self::assertCount(1, $audit);
        self::assertInstanceOf(VaultItemRevealedEvent::class, $audit[0]);
        self::assertSame($open, $audit[0]->getFields());
        self::assertCount(1, $this->uses());
    }

    #[Test]
    public function aVetoTakesOneFieldOutOfTheDetails(): void
    {
        $this->bootApi();
        $id     = $this->login('alice', 'T');
        $vetoed = ['username'];
        $this->dispatcher()->addListener(VaultEvents::ITEM_FIELD_REVEAL_CHECK, static function (VaultFieldRevealCheckEvent $event) use (&$vetoed): void {
            if (in_array($event->getField(), $vetoed, true)) {
                $event->deny();
            }
        });
        $response = $this->reveal('alice', $id, 'details', 'copy');
        self::assertSame(['websites' => []], self::json($response)['values']);
        self::assertStringContainsString('"values":{"websites":[]}', (string) $response->getContent());
        $audit = $this->eventsNamed(VaultEvents::ITEM_COPIED);
        self::assertInstanceOf(VaultItemRevealedEvent::class, $audit[0] ?? null);
        self::assertSame(['websites'], $audit[0]->getFields());

        $vetoed = ['username', 'websites', 'password'];
        self::assertError(404, 'not_found', $this->reveal('alice', $id, 'details'));
        self::assertError(404, 'not_found', $this->reveal('alice', $id));
        self::assertCount(1, [...$this->eventsNamed(VaultEvents::ITEM_COPIED), ...$this->eventsNamed(VaultEvents::ITEM_REVEALED)]);
    }

    /**
     * Test plan 14.
     */
    #[Test]
    public function theLimitsOfTheVaultCountToo(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T');
        for ($i = 0; $i < 200; ++$i) {
            self::json($this->reveal('alice', $id));
        }
        $refused = $this->reveal('alice', $id);
        self::assertError(429, 'rate_limited', $refused);
        self::assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        self::assertCount(1, $this->eventsNamed(VaultEvents::REVEAL_THROTTLED));
    }

    #[Test]
    public function twentyDifferentItemsAnHourForAPerson(): void
    {
        $this->bootApi();
        $ids = array_map(fn (int $i): string => $this->login('alice', 'T' . $i), range(1, 22));
        for ($i = 0; $i < 20; ++$i) {
            self::json($this->reveal('alice', $ids[$i]));
        }
        $refused = $this->reveal('alice', $ids[20]);
        self::assertError(429, 'item_limit', $refused);
        self::assertSame(['read', '3600'], [self::json($refused, 429)['kind'], $refused->headers->get('Retry-After')]);
        $events = $this->eventsNamed(VaultEvents::CLIENT_LIMIT_REACHED);
        self::assertCount(1, $events);
        self::assertInstanceOf(VaultClientLimitReachedEvent::class, $events[0]);
        self::assertSame([$this->id('alice'), 'read', 'hour', 20, 3600, 'org-1'], [$events[0]->getUserId(), $events[0]->getKind(), $events[0]->getWindow(), $events[0]->getLimit(), $events[0]->getRetryAfter(), $events[0]->getClientOrigin()?->contextKey]);
        self::assertCount(20, $this->eventsNamed(VaultEvents::ITEM_REVEALED));

        // An item that is already counted stays open, field after field.
        self::json($this->reveal('alice', $ids[3], 'details'));

        // A new session and an empty cache change nothing; another person has an own count.
        $this->host->sessions['token-new'] = new VaultClientPrincipal($this->id('alice'), 'public-alice', 'session-new', 'desktop', self::SCOPES);
        $cache                             = $this->container->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
        self::assertError(429, 'item_limit', $this->reveal('new', $ids[20], secret: $this->host->prove($this->id('alice'), 'session-new', $this->clock()->now())));
        self::json($this->reveal('bob', $this->login('bob', 'B')));

        // A listener that throws does not open the item.
        $this->dispatcher()->addListener(VaultEvents::CLIENT_LIMIT_REACHED, static function (): never { throw new RuntimeException('listener'); });
        self::assertError(429, 'item_limit', $this->reveal('alice', $ids[21]));

        $this->clock()->modify('+3599 seconds');
        self::assertSame('1', $this->reveal('alice', $ids[20])->headers->get('Retry-After'));
        $this->clock()->modify('+1 second');
        self::json($this->reveal('alice', $ids[20]));
    }

    #[Test]
    public function sixtyDifferentItemsADay(): void
    {
        $this->bootApi();
        $ids  = array_map(fn (int $i): string => $this->login('alice', 'T' . $i), range(1, 61));
        $next = 0;
        for ($hour = 0; $hour < 3; ++$hour) {
            for ($i = 0; $i < 20; ++$i) {
                self::json($this->reveal('alice', $ids[$next++]));
            }
            $this->clock()->modify('+3600 seconds');
        }
        $refused = $this->reveal('alice', $ids[60]);
        self::assertError(429, 'item_limit', $refused);
        self::assertSame((string) (86400 - 3 * 3600), $refused->headers->get('Retry-After'));
        $this->clock()->modify('+' . (86400 - 3 * 3600) . ' seconds');
        self::json($this->reveal('alice', $ids[60]));
        self::assertCount(41, $this->uses(), 'the first twenty are a day old and gone');
    }

    #[Test]
    public function theLimitCountsBeforeTheItemIsOpenedAndForEveryClientCall(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T');
        $this->sql('UPDATE vault_items SET ciphertext = ? WHERE id = ?', ['broken', $id]);
        self::assertError(503, 'unavailable', $this->reveal('alice', $id));
        self::assertCount(1, $this->uses(), 'work that fails still counts');

        $other = $this->login('bob', 'B');
        $this->clientItems()->reveal($this->call('bob'), $this->own('bob'), $other, 'password', VaultItemRevealedEvent::PURPOSE_REVEAL);
        self::assertCount(2, $this->uses(), 'also a call of the application itself');

        $connection = self::hostManager($this->container)->getConnection();
        $connection->beginTransaction();
        try {
            $this->clientItems()->reveal($this->call('bob'), $this->own('bob'), $other, 'password', VaultItemRevealedEvent::PURPOSE_REVEAL);
            self::fail('A count that the application could roll back is refused.');
        } catch (VaultItemLimitUnavailableException) {
            self::assertTrue($connection->isTransactionActive(), 'and its transaction is left alone');
        } finally {
            $connection->rollBack();
        }
    }

    #[Test]
    public function aLimitThatCannotBeCountedRefuses(): void
    {
        $this->bootApi();
        $id         = $this->login('alice', 'T', ['password' => 'MARKER']);
        $connection = self::hostManager($this->container)->getConnection();
        $connection->executeStatement('ALTER TABLE vault_client_item_uses RENAME TO away');
        try {
            $response = $this->reveal('alice', $id);
        } finally {
            $connection->executeStatement('ALTER TABLE away RENAME TO vault_client_item_uses');
        }
        self::assertError(503, 'unavailable', $response);
        self::assertSame(1, $this->changeCount(), 'only the creation');
        self::assertFalse($connection->isTransactionActive());
        self::json($this->reveal('alice', $id));
    }

    /**
     * Test plan 7 and 3: at each step an exception, and neither the value nor the token nor the check secret is in what the
     * client or the events get.
     */
    #[Test]
    public function aFailureAtAnyStepLeaksNothing(): void
    {
        $cloner = new VarCloner();
        $cloner->setMaxItems(5000);
        $dump = static fn (mixed $events): string => (string) (new CliDumper())->dump($cloner->cloneVar($events), true);
        foreach ([VaultEvents::ITEM_FIELD_REVEAL_CHECK => 500, VaultEvents::ITEM_REVEALED => 503] as $step => $status) {
            $this->bootApi();
            $id = $this->login('alice', 'T', ['password' => 'MARKER-VALUE', 'username' => 'MARKER-NAME']);
            $this->dispatcher()->addListener($step, static function (): never { throw new RuntimeException('MARKER-MESSAGE'); });
            foreach (['password', 'details'] as $field) {
                $secret   = $this->proof('alice');
                $response = $this->reveal('alice', $id, $field, secret: $secret);
                self::assertError($status, $status === 500 ? 'server_error' : 'unavailable', $response);
                $seen = $response->headers . $response->getContent() . $dump(array_column($this->events, 1));
                foreach (['MARKER-VALUE', 'MARKER-NAME', 'MARKER-MESSAGE', $secret, 'token-alice'] as $marker) {
                    self::assertStringNotContainsString($marker, $seen);
                }
            }
        }
    }

    /**
     * 2.11.0: every 503 of a known person sends CLIENT_DENIED with its reason and the origin of the call; one that passed
     * every check of a reveal also sends REVEAL_FAILED, with the channel of the client. Neither holds a value.
     */
    #[Test]
    public function everyUnavailableLeavesADenialWithItsOrigin(): void
    {
        $denials = function (): array {
            return array_map(static function (object $event): array {
                assert($event instanceof VaultClientDeniedEvent);

                return [$event->getError(), $event->getReason(), $event->getRoute(), $event->getChannel(), $event->getTokenId(), $event->getClientOrigin()?->contextKey, $event->getClientOrigin()?->requestId];
            }, $this->eventsNamed(VaultEvents::CLIENT_DENIED));
        };
        $failures = function (): array {
            return array_map(static function (object $event): array {
                assert($event instanceof VaultRevealFailedEvent);

                // The field names last.
                return [$event->getReason(), $event->getChannel(), $event->getPurpose(), $event->getClientOrigin()?->contextKey, $event->getClientOrigin()?->tokenId, $event->getFields()];
            }, $this->eventsNamed(VaultEvents::REVEAL_FAILED));
        };
        $denied = static fn (string $reason, string $route = 'reveal'): array => ['unavailable', $reason, $route, 'desktop', 'session-alice', 'org-1', 'request-1'];

        // The value does not decrypt: on the item view and on a reveal.
        $this->bootApi();
        $id = $this->login('alice', 'T', ['password' => 'MARKER-VALUE']);
        $this->sql('UPDATE vault_items SET ciphertext = ? WHERE id = ?', ['broken', $id]);
        self::assertError(503, 'unavailable', $this->api('alice', 'GET', '/items/' . $id));
        self::assertSame([$denied(VaultClientDeniedEvent::DECRYPTION_FAILED, 'item')], $denials());
        self::assertSame([], $failures(), 'the item view opens no value');
        $this->events = [];
        self::assertError(503, 'unavailable', $this->reveal('alice', $id, purpose: 'copy'));
        self::assertSame([$denied(VaultClientDeniedEvent::DECRYPTION_FAILED)], $denials());
        self::assertSame([[VaultRevealFailedEvent::REASON_DECRYPTION_FAILED, 'desktop', 'copy', 'org-1', 'session-alice', ['password']]], $failures());
        $failed = $this->eventsNamed(VaultEvents::REVEAL_FAILED)[0];
        assert($failed instanceof VaultRevealFailedEvent);
        self::assertSame([$this->id('alice'), $id, VaultItemType::Login, $this->own('alice'), $this->clock()->now()->getTimestamp()], [$failed->getUserId(), $failed->getItemId(), $failed->getItemType(), $failed->getOwnerKey(), $failed->getOccurredAt()->getTimestamp()]);
        self::assertSame([$id], array_map(static fn (object $event): ?string => $event instanceof VaultClientDeniedEvent ? $event->getTargetId() : null, $this->eventsNamed(VaultEvents::CLIENT_DENIED)));

        // The audit fails: no value, and a listener of the failure that throws changes nothing.
        $this->bootApi();
        $id = $this->login('alice', 'T');
        $this->dispatcher()->addListener(VaultEvents::ITEM_REVEALED, static function (): never { throw new RuntimeException('audit'); });
        // After the listener that records the events.
        $this->dispatcher()->addListener(VaultEvents::REVEAL_FAILED, static function (): never { throw new RuntimeException('listener'); }, -2000);
        self::assertError(503, 'unavailable', $this->reveal('alice', $id, 'details'));
        self::assertSame([$denied(VaultClientDeniedEvent::AUDIT_FAILED)], $denials());
        self::assertSame(VaultRevealFailedEvent::REASON_AUDIT_FAILED, $failures()[0][0] ?? null);

        // The item limit cannot be counted.
        $this->bootApi();
        $id         = $this->login('alice', 'T');
        $connection = self::hostManager($this->container)->getConnection();
        $connection->executeStatement('ALTER TABLE vault_client_item_uses RENAME TO away');
        try {
            self::assertError(503, 'unavailable', $this->reveal('alice', $id));
        } finally {
            $connection->executeStatement('ALTER TABLE away RENAME TO vault_client_item_uses');
        }
        self::assertSame([$denied(VaultClientDeniedEvent::LIMIT_UNAVAILABLE)], $denials());
        self::assertSame([[VaultRevealFailedEvent::REASON_LIMIT_UNAVAILABLE, 'desktop', 'reveal', 'org-1', 'session-alice', ['password']]], $failures());

        // The application's proof storage fails: before the item is read, so no target and no failed reveal.
        $this->events           = [];
        $this->host->checksFail = true;
        self::assertError(503, 'unavailable', $this->reveal('alice', $id));
        self::assertSame([$denied(VaultClientDeniedEvent::CHECK_UNAVAILABLE)], $denials());
        self::assertSame([], $failures());
        $check = $this->eventsNamed(VaultEvents::CLIENT_DENIED)[0];
        assert($check instanceof VaultClientDeniedEvent);
        self::assertNull($check->getTargetId());
    }

    /**
     * 2.11.0: the token family the resolver gives is on CLIENT_DENIED and REVEAL_FAILED (and the origin); null without.
     */
    #[Test]
    public function theTokenFamilyOfThePrincipalIsOnTheEvents(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T');
        $this->sql('UPDATE vault_items SET ciphertext = ? WHERE id = ?', ['broken', $id]);
        self::assertError(503, 'unavailable', $this->reveal('alice', $id));
        $denied = $this->eventsNamed(VaultEvents::CLIENT_DENIED)[0];
        $failed = $this->eventsNamed(VaultEvents::REVEAL_FAILED)[0];
        assert($denied instanceof VaultClientDeniedEvent && $failed instanceof VaultRevealFailedEvent);
        self::assertSame([null, null, null], [$denied->getFamily(), $failed->getFamily(), $denied->getClientOrigin()?->family]);

        $this->events                        = [];
        $this->host->sessions['token-alice'] = new VaultClientPrincipal($this->id('alice'), 'public-alice', 'session-alice', 'desktop', self::SCOPES, family: 'vault');
        self::assertError(503, 'unavailable', $this->reveal('alice', $id));
        $denied = $this->eventsNamed(VaultEvents::CLIENT_DENIED)[0];
        $failed = $this->eventsNamed(VaultEvents::REVEAL_FAILED)[0];
        assert($denied instanceof VaultClientDeniedEvent && $failed instanceof VaultRevealFailedEvent);
        self::assertSame(['vault', 'vault', 'vault'], [$denied->getFamily(), $failed->getFamily(), $denied->getClientOrigin()?->family]);

        // Known before the context too.
        $this->events = [];
        self::assertError(400, 'context_required', $this->api('alice', 'GET', '/vaults', null, ['X-Org-Id' => null]));
        $denied = $this->eventsNamed(VaultEvents::CLIENT_DENIED)[0];
        assert($denied instanceof VaultClientDeniedEvent);
        self::assertSame(['vault', null], [$denied->getFamily(), $denied->getClientOrigin()]);

        foreach (['Vault', '', 'web'] as $bad) {
            try {
                new VaultClientPrincipal('u', 'p', 't', 'desktop', [], family: $bad);
                self::assertSame('web', $bad, 'the family follows the rules of a channel, web and extension included');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('web', $bad);
                self::assertSame('Invalid vault client origin: family.', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function thePersonalDataServicesKnowTheUses(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T');
        self::json($this->reveal('alice', $id));
        self::json($this->reveal('bob', $this->login('bob', 'B')));

        $exporter = $this->container->get('test.personal_data_exporter');
        $eraser   = $this->container->get('test.personal_data_eraser');
        assert($exporter instanceof VaultPersonalDataExporter && $eraser instanceof VaultPersonalDataEraser);
        $uses = $exporter->export($this->id('alice'))['client_item_uses'];
        self::assertSame([[$id, 'read', $this->clock()->now()->getTimestamp()]], array_map(static fn (array $use): array => [$use['item_id'], $use['kind'], strtotime($use['used_at'])], $uses));

        self::assertSame(1, $eraser->erase($this->id('alice'))->clientItemUses);
        self::assertSame(0, $eraser->erase($this->id('alice'))->clientItemUses);
        self::assertSame([], $exporter->export($this->id('alice'))['client_item_uses']);
        self::assertCount(1, $this->uses(), 'the other person keeps theirs');
        self::assertSame(1, (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_client_limit_locks'));
        self::json($this->reveal('alice', $this->login('alice', 'Again')));
    }

    #[Test]
    public function thePurgeCommandDeletesWhatNoLimitCounts(): void
    {
        $this->bootApi();
        self::json($this->reveal('alice', $this->login('alice', 'T')));
        assert(self::$kernel instanceof KernelInterface);
        $command = new CommandTester((new Application(self::$kernel))->find('nowo:vault:client-api:purge'));
        $this->clock()->modify('+86399 seconds');
        $command->execute([]);
        self::assertStringContainsString('Deleted 0 ', $command->getDisplay());
        $this->clock()->modify('+1 second');
        $command->execute([]);
        self::assertStringContainsString('Deleted 1 ', $command->getDisplay());
        self::assertSame([], $this->uses());
    }

    /**
     * Ids and times only.
     *
     * @return list<array<string, mixed>>
     */
    private function uses(): array
    {
        $rows = self::hostManager($this->container)->getConnection()->fetchAllAssociative('SELECT * FROM vault_client_item_uses');
        foreach ($rows as $row) {
            self::assertSame(['person_key', 'kind', 'item_id', 'used_at'], array_keys($row));
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', (string) $row['person_key']);
        }

        return $rows;
    }
}
