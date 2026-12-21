<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\VaultBundle\Doctrine\VaultEntityManager;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Dto\VaultPasswordPolicy;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemChangeEvent;
use Nowo\VaultBundle\Event\VaultTagChangeEvent;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Exception\VaultInvalidFieldsException;
use Nowo\VaultBundle\Exception\VaultItemChangedException;
use Nowo\VaultBundle\Exception\VaultMoveSharesItemException;
use Nowo\VaultBundle\Tests\App\Ports\SwitchablePasswordPolicies;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\Validator\VaultPasswordPolicyConstraint;
use Nowo\VaultBundle\View\VaultItemView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validation;
use Throwable;

use function array_column;
use function array_diff_key;
use function array_map;
use function assert;
use function base64_encode;
use function count;
use function in_array;
use function serialize;
use function str_repeat;

/**
 * 2.9.0: `patch()`, `create()` and `view()` of the client items: what is kept, cleared and refused, the names of changed
 * fields, the password policy, moves into a shared folder, and that no value leaves the vault.
 */
#[Group('database')]
final class ClientItemsPatchKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST', 'websites' => ['https://example.com']];

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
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

    #[Test]
    #[DataProvider('types')]
    public function everyFieldOfEveryTypeIsKeptClearedOrRefused(VaultItemType $type): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $call  = $this->call('alice');
        $own   = $this->own('alice');
        $names = VaultItemFormData::payloadFields($type);
        $full  = [];
        foreach ($names as $name) {
            $full[$name] = $name === 'websites' ? ['https://a.example', 'https://b.example'] : 'value of ' . $name;
        }
        $file = in_array($type, VaultItemType::documentTypes(), true) ? ['attachmentName' => 'scan.pdf', 'attachmentContent' => base64_encode('scan')] : [];
        $item = $this->items()->create($this->ref('alice'), $type, 'T', $full + $file);

        $view = $this->clientItems()->view($call, $own, $item->id);
        self::assertSame($names, array_column($view->fields, 'name'));
        self::assertSame($file === [] ? null : 10_240, $view->attachmentBytesRounded);
        $secret = VaultItemFormData::secretPayloadFields($type);
        foreach ($view->fields as $field) {
            self::assertTrue($field['filled']);
            self::assertSame(in_array($field['name'], $secret, true), $field['secret']);
        }

        $expected = $full + $file;
        foreach ($names as $name) {
            $this->assertRefused([$name => ['empty']], fn (): mixed => $this->patchFields($item->id, [$name => '']));
            $this->assertRefused([$name => ['invalid']], fn (): mixed => $this->patchFields($item->id, [$name => 7]));
            self::assertEquals($expected, $this->payload($item->id), 'a refused patch saves nothing');

            $this->events = [];
            $this->patchFields($item->id, [$name => null]);
            $expected[$name] = $name === 'websites' ? [] : '';
            self::assertEquals($expected, $this->payload($item->id), $name . ' cleared, the others and the attachment stay');
            $change = $this->eventsNamed(VaultEvents::ITEM_CHANGED);
            self::assertCount(1, $change);
            self::assertInstanceOf(VaultItemChangeEvent::class, $change[0]);
            self::assertSame([['name' => $name, 'secret' => in_array($name, $secret, true)]], [['name' => $change[0]->getChangedFields()[0] ?? null, 'secret' => $change[0]->isSecretChanged()]]);

            $this->patchFields($item->id, [$name => $full[$name]]);
            $expected[$name] = $full[$name];
            self::assertEquals($expected, $this->payload($item->id));
        }
        foreach (['attachmentName', 'attachmentContent', 'attachment', 'title', 'nope', 0] as $name) {
            $this->assertRefused([(string) $name => ['unknown']], fn (): mixed => $this->patchFields($item->id, [$name => 'x']));
            $this->assertRefused([(string) $name => ['unknown']], fn (): mixed => $this->clientItems()->create($call, $own, $type, 'T', [$name => '']));
        }

        $empty = $this->clientItems()->create($call, $own, $type, 'Empty', [$names[0] => null, $names[1] => '']);
        self::assertEquals((new VaultItemFormData($type))->toPayload(), $this->payload($empty->id), 'the shape the item form stores');
        foreach ($this->clientItems()->view($call, $own, $empty->id)->fields as $field) {
            self::assertFalse($field['filled']);
        }
    }

    #[Test]
    public function badTextIsRefusedByNameOnly(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $call  = $this->call('alice');
        $own   = $this->own('alice');
        $item  = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD);
        $patch = VaultItemPatch::none();
        foreach (['', '  ', str_repeat('x', 256), "\xFF", "a\0b"] as $title) {
            $this->assertRefused(['title' => ['invalid']], fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $item->editToken, $patch->withTitle($title)));
            $this->assertRefused(['title' => ['invalid']], fn (): mixed => $this->clientItems()->create($call, $own, VaultItemType::Login, $title, []));
            $this->assertRefused(['name' => ['invalid']], fn (): mixed => $this->clientFolders()->create($call, $own, $title));
        }
        foreach ([["\xFF"], [7], ["a\0b"]] as $tags) {
            $this->assertRefused(['tags' => ['invalid']], fn (): mixed => $this->clientItems()->create($call, $own, VaultItemType::Login, 'T', [], null, $tags));
        }
        foreach ([[['https://a.example', '']], [['']], [[]]] as [$websites]) {
            $this->assertRefused(['websites' => ['empty']], fn (): mixed => $this->patchFields($item->id, ['websites' => $websites]));
        }
        foreach (['text', ['k' => 'v'], [7], ["\xFF"]] as $websites) {
            $this->assertRefused(['websites' => ['invalid']], fn (): mixed => $this->patchFields($item->id, ['websites' => $websites]));
        }
        $this->assertRefused(['nope' => ['unknown'], 'username' => ['invalid'], 'password' => ['empty']], fn (): mixed => $this->patchFields($item->id, ['nope' => 'x', 'username' => "\xFF", 'password' => '', 'note' => 'fine']));
        self::assertSame($item->editToken, $this->query()->findById($item->id)?->editToken);
    }

    #[Test]
    public function oneSaveAndOneEventWithTheNamesOfWhatChanged(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $own    = $this->own('alice');
        $folder = $this->folders()->create($this->ref('alice'), 'F');
        $item   = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD, null, ['old']);
        $none   = VaultItemPatch::none();
        $cases  = [
            'nothing set'     => [$none, []],
            'the same values' => [$none->withTitle('T')->withFields(['username' => 'u', 'websites' => ['https://example.com']])->withFolder(null)->withTags([' old ', 'old', '']), []],
            'tags'            => [$none->withTags(['new']), [['updated', ['tags'], false]]],
            'folder'          => [$none->withFolder($folder->id), [['updated', ['folder'], false], ['moved', ['folder'], false]]],
            'title'           => [$none->withTitle('T2'), [['updated', ['title'], false]]],
            'not a secret'    => [$none->withFields(['username' => 'v']), [['updated', ['username'], false]]],
            'everything'      => [$none->withTitle('T3')->withFields(['websites' => ['https://b.example'], 'password' => 'OTHER-REDACTED'])->withFolder(null)->withTags([]), [['updated', ['title', 'password', 'websites', 'folder', 'tags'], true], ['moved', ['folder'], false]]],
        ];
        foreach ($cases as $case => [$patch, $expected]) {
            $before       = $this->ciphertext($item->id);
            $secretAt     = $this->stored($item->id)->getSecretChangedAt();
            $this->events = [];
            $after        = $this->clientItems()->patch($this->call('alice'), $own, $item->id, $this->token($item->id), $patch);
            self::assertSame($expected, array_map(static function (object $event): array {
                assert($event instanceof VaultItemChangeEvent);

                return [$event->getKind(), $event->getChangedFields(), $event->isSecretChanged()];
            }, $this->eventsNamed(VaultEvents::ITEM_CHANGED)), $case);
            $encrypted = in_array($case, ['not a secret', 'everything'], true);
            self::assertSame(!$encrypted, $before === $this->ciphertext($item->id), $case . ': encrypted again only when a field changed');
            self::assertSame($this->token($item->id), $after->editToken, $case . ': the token of the saved item');
            if ($case !== 'everything') {
                self::assertEquals($secretAt, $this->stored($item->id)->getSecretChangedAt(), $case);
            }
        }
        $view = $this->query()->findById($item->id);
        self::assertSame(['T3', null, []], [$view?->title, $view?->folderId, $view?->tagNames]);
        self::assertSame(['note' => '', 'username' => 'v', 'password' => 'OTHER-REDACTED', 'websites' => ['https://b.example']], ['note' => ''] + $this->payload($item->id));
    }

    #[Test]
    public function allOrNothing(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $own  = $this->own('alice');
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD, null, ['old']);
        $this->grants()->grant($this->ref('alice'), VaultResourceType::Item, $item->id, GranteeType::Team, 'team-1', VaultPermission::Write);
        $patch  = VaultItemPatch::none()->withTitle('Lost')->withFields(['username' => 'lost'])->withTags(['lost']);
        $before = $this->ciphertext($item->id);
        $check  = function (string $case) use ($item, $before): void {
            $now = $this->query()->findById($item->id);
            self::assertSame(['T', ['old'], $item->editToken, $before], [$now?->title, $now?->tagNames, $now?->editToken, $this->ciphertext($item->id)], $case);
            self::assertSame([], $this->eventsNamed(VaultEvents::ITEM_CHANGED), $case);
            self::assertSame([], $this->eventsNamed(VaultEvents::TAG_CHANGED), $case);
        };

        $this->events = [];
        foreach (['', 'wrong', str_repeat('0', 64)] as $token) {
            $this->assertThrows(VaultItemChangedException::class, fn (): mixed => $this->clientItems()->patch($this->call('alice'), $own, $item->id, $token, $patch));
        }
        $check('wrong token');
        $this->assertThrows(VaultActionForbiddenException::class, fn (): mixed => $this->clientItems()->patch($this->call('carol'), $own, $item->id, $item->editToken, $patch));
        $check('a Write person sends title and tags');

        // The content cannot be decrypted, after the tags were already written in the unit.
        $this->sql('UPDATE vault_items SET ciphertext = ? WHERE id = ?', ['MARKER-broken', $item->id]);
        $this->events = [];
        try {
            $this->clientItems()->patch($this->call('alice'), $own, $item->id, $this->token($item->id), $patch);
            self::fail('Not refused.');
        } catch (VaultDecryptionFailedException $exception) {
            self::assertNull($exception->getPrevious());
        }
        self::assertSame([], $this->eventsNamed(VaultEvents::ITEM_CHANGED));
        self::assertSame([], $this->eventsNamed(VaultEvents::TAG_CHANGED));
        self::assertSame(['old'], $this->query()->findById($item->id)?->tagNames);
        try {
            $this->clientItems()->view($this->call('alice'), $own, $item->id);
            self::fail('Not refused.');
        } catch (VaultDecryptionFailedException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('MARKER', (string) $exception);
        }
        // Title, folder and tags do not need the content.
        self::assertSame('Renamed', $this->clientItems()->patch($this->call('alice'), $own, $item->id, $this->token($item->id), VaultItemPatch::none()->withTitle('Renamed'))->title);
        // The 2.1 command replaces the content: the changed names are not known.
        $this->events = [];
        $this->items()->update($this->ref('alice'), $item->id, 'Replaced', self::PAYLOAD);
        $event = $this->eventsNamed(VaultEvents::ITEM_CHANGED)[0] ?? null;
        self::assertInstanceOf(VaultItemChangeEvent::class, $event);
        self::assertNull($event->getChangedFields());
        self::assertTrue($event->isSecretChanged());
    }

    #[Test]
    public function aFailingTagEventSavesNothing(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $item  = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD);
        $fails = static fn (VaultTagChangeEvent $event): never => throw new RuntimeException('listener');
        // A question asked inside the unit fails: here, the last access check.
        $asked = 0;
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, static function () use (&$asked): void {
            if (++$asked > 3) {
                throw new RuntimeException('listener');
            }
        });
        $this->assertThrows(RuntimeException::class, fn (): mixed => $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $item->id, $item->editToken, VaultItemPatch::none()->withTitle('Lost')->withTags(['lost'])));
        self::assertSame(['T', []], [$this->query()->findById($item->id)?->title, $this->query()->findById($item->id)?->tagNames]);
        self::assertNull($this->origins()->current());
        unset($fails);
    }

    #[Test]
    public function aMoveIntoASharedFolderMustBeAllowed(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $call   = $this->call('alice');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $shared = $this->folders()->create($alice, 'Shared');
        $this->grants()->grant($alice, VaultResourceType::Folder, $shared->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $move = VaultItemPatch::none()->withTitle('Moved')->withFolder($shared->id);

        $this->events = [];
        $this->assertThrows(VaultMoveSharesItemException::class, fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $item->editToken, $move));
        self::assertSame($item->editToken, $this->token($item->id), 'nothing saved');
        self::assertSame([], $this->eventsNamed(VaultEvents::ITEM_CHANGED));
        self::assertSame($shared->id, $this->clientItems()->patch($call, $own, $item->id, $item->editToken, $move, true)->folderId);
        // Already there: no move.
        self::assertSame('Again', $this->clientItems()->patch($call, $own, $item->id, $this->token($item->id), $move->withTitle('Again'))->title);
        self::assertNull($this->clientItems()->patch($call, $own, $item->id, $this->token($item->id), VaultItemPatch::none()->withFolder(null))->folderId);

        $this->sql('UPDATE vault_grants SET expires_at = ? WHERE resource_id = ?', ['2020-01-01 00:00:00', $shared->id]);
        self::assertSame($shared->id, $this->clientItems()->patch($call, $own, $item->id, $this->token($item->id), $move)->folderId, 'an expired grant shares nothing');
    }

    /**
     * The same passwords through the rule of the item form and through the client services.
     */
    #[Test]
    public function thePasswordPolicyIsTheOneOfTheItemForm(): void
    {
        $this->bootClientVariant('private_id_new_worker_policy');
        $own      = $this->own('alice');
        $policies = $this->container->get('app.password_policies');
        assert($policies instanceof SwitchablePasswordPolicies);
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD);
        foreach ([null, new VaultPasswordPolicy(12, 3), new VaultPasswordPolicy(12, 3, 365, true)] as $policy) {
            $policies->policy = $policy;
            foreach (['short', 'longbutonlylowercase', 'Sh0rt!', 'Long-enough-4-all'] as $password) {
                $codes = [];
                if ($policy?->enforceOnSave === true) {
                    $violations = Validation::createValidator()->validate($password, new VaultPasswordPolicyConstraint($policy));
                    $codes      = match ($password) {
                        'short'                => ['min_length', 'min_classes'],
                        'longbutonlylowercase' => ['min_classes'],
                        'Sh0rt!'               => ['min_length'],
                        default                => [],
                    };
                    self::assertSame($codes === [], count($violations) === 0, 'the item form decides the same');
                }
                foreach ([
                    fn (): mixed => $this->patchFields($item->id, ['password' => $password]),
                    fn (): mixed => $this->clientItems()->create($this->call('alice'), $own, VaultItemType::Login, 'N', ['password' => $password]),
                    fn (): mixed => $this->clientItems()->create($this->call('alice'), 'scope:org-1', VaultItemType::Login, 'N', ['password' => $password]),
                ] as $save) {
                    if ($codes === []) {
                        self::assertInstanceOf(VaultItemView::class, $save());
                    } else {
                        $this->assertRefused(['password' => $codes], $save);
                    }
                }
            }
        }
        self::assertContains($own, $policies->askedFor);
        self::assertContains('scope:org-1', $policies->askedFor);

        // No typed password, or another type: not asked.
        $policies->askedFor = [];
        $this->patchFields($item->id, ['password' => null, 'username' => 'x']);
        $this->clientItems()->create($this->call('alice'), $own, VaultItemType::SecureNote, 'N', ['content' => 'x']);
        self::assertSame([], $policies->askedFor);
    }

    #[Test]
    public function noValueLeavesTheVault(): void
    {
        $this->bootClientVariant('private_id_new_worker');
        $own    = $this->own('alice');
        $marker = 'MARKER';
        $texts  = [];
        $catch  = static function (callable $call) use (&$texts): void {
            try {
                $call();
                self::fail('Not refused.');
            } catch (VaultInvalidFieldsException|VaultItemChangedException|VaultMoveSharesItemException $exception) {
                $texts[] = $exception->getMessage() . serialize($exception instanceof VaultInvalidFieldsException ? $exception->getFields() : []) . ($exception->getPrevious()?->getMessage() ?? '');
            }
        };
        $full = [];
        foreach (VaultItemFormData::payloadFields(VaultItemType::Passport) as $name) {
            $full[$name] = $marker . $name;
        }
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Passport, 'Title', $full + ['attachmentName' => $marker . '.pdf', 'attachmentContent' => base64_encode(str_repeat($marker, 2000))]);
        $view = $this->clientItems()->view($this->call('alice'), $own, $item->id);
        self::assertSame(20_480, $view->attachmentBytesRounded, '12,000 bytes, rounded up');
        $texts[] = serialize($view);

        $patch = VaultItemPatch::none()->withTitle($marker)->withFields(['documentNumber' => $marker . '2'])->withTags([$marker]);
        $catch(fn (): mixed => $this->clientItems()->patch($this->call('alice'), $own, $item->id, 'wrong', $patch));
        $catch(fn (): mixed => $this->patchFields($item->id, ['documentNumber' => $marker . "\xFF", 'fullName' => [$marker]]));
        $catch(fn (): mixed => $this->clientItems()->create($this->call('alice'), $own, VaultItemType::Login, $marker . "\0", []));
        $this->clientItems()->patch($this->call('alice'), $own, $item->id, $item->editToken, $patch);
        foreach ([...$this->eventsNamed(VaultEvents::ITEM_CHANGED), ...$this->eventsNamed(VaultEvents::TAG_CHANGED)] as $event) {
            $texts[] = serialize($event);
        }

        self::assertGreaterThan(6, count($texts));
        foreach ($texts as $text) {
            self::assertStringNotContainsString($marker, $text);
        }
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private function patchFields(string $itemId, array $fields): VaultItemView
    {
        return $this->clientItems()->patch($this->call('alice'), $this->own('alice'), $itemId, $this->token($itemId), VaultItemPatch::none()->withFields($fields));
    }

    /** The edit token of the row as it is now. */
    private function token(string $itemId): string
    {
        $manager = $this->container->get(VaultEntityManager::class);
        assert($manager instanceof VaultEntityManager);
        $manager->clear();

        return (string) $this->query()->findById($itemId)?->editToken;
    }

    /**
     * @param array<string, list<string>> $fields
     * @param callable(): mixed $call
     */
    private function assertRefused(array $fields, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $exception) {
            self::assertInstanceOf(VaultInvalidFieldsException::class, $exception, $exception::class . ' ' . $exception->getMessage());
            self::assertEquals($fields, $exception->getFields());
            self::assertSame('Invalid vault fields.', $exception->getMessage());
            self::assertSame([], array_diff_key($fields, $exception->getFields()));

            return;
        }
        self::fail('Not refused.');
    }
}
