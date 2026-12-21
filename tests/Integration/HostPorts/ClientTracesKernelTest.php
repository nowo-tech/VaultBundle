<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Closure;
use JsonException;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Entity\VaultTag;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Throwable;

use function array_unique;
use function assert;
use function debug_backtrace;
use function ini_set;
use function is_string;
use function print_r;
use function strtoupper;

use const JSON_ERROR_UTF8;

/**
 * 2.9.0: a host listener that throws, or that takes a backtrace, in the middle of a write finds no title, field, tag or
 * name in it, also when PHP keeps the arguments of a trace (`zend.exception_ignore_args=Off`, PHP without a php.ini).
 */
final class ClientTracesKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private static int $marks = 0;

    private string|false $ignoreArgs = false;

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    protected function setUp(): void
    {
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $this->bootClientVariant('private_id_new_worker');
    }

    protected function tearDown(): void
    {
        if (is_string($this->ignoreArgs)) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function writes(): iterable
    {
        foreach (['client create', 'client create in a scope', 'client patch', 'client folder', 'client folder in a scope', 'client folder rename', 'command create', 'command create in a scope', 'command update', 'command retag', 'command folder', 'command folder in a scope', 'command folder rename'] as $write) {
            yield $write => [$write];
        }
    }

    #[Test]
    #[DataProvider('writes')]
    public function noTraceHoldsAValue(string $write): void
    {
        $run    = $this->prepared($write);
        $names  = [];
        $record = [];
        foreach ((new ReflectionClass(VaultEvents::class))->getConstants() as $name) {
            assert(is_string($name));
            $record[$name] = static function () use ($name, &$names): void {
                $names[] = $name;
                self::assertCleanTrace(debug_backtrace(), 'backtrace at ' . $name);
            };
            $this->dispatcher()->addListener($name, $record[$name]);
        }
        $run();
        foreach ($record as $name => $listener) {
            $this->dispatcher()->removeListener($name, $listener);
        }
        self::assertNotSame([], $names);

        foreach (array_unique($names) as $name) {
            $run    = $this->prepared($write);
            $thrown = null;
            $throws = static function () use (&$thrown): never {
                $thrown = new RuntimeException('listener');

                throw $thrown;
            };
            $this->dispatcher()->addListener($name, $throws);
            try {
                $run();
                // A committed change notification: the failure is logged with the exception, and the call goes on.
            } catch (RuntimeException $exception) {
                self::assertSame($thrown, $exception);
            } finally {
                $this->dispatcher()->removeListener($name, $throws);
            }
            self::assertInstanceOf(RuntimeException::class, $thrown, $name);
            self::assertCleanException($thrown, 'thrown at ' . $name);
        }
    }

    #[Test]
    public function aPayloadThatIsNoJsonKeepsItsExceptionButNotItsValue(): void
    {
        try {
            $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', ['username' => self::mark('field'), 'password' => "\xff"]);
            self::fail('The payload cannot be encoded.');
        } catch (JsonException $exception) {
            self::assertSame(JSON_ERROR_UTF8, $exception->getCode());
            self::assertCleanException($exception, 'json');
        }
    }

    /**
     * The write, ready to run once. The values are built at run time and passed at once: neither the source nor a frame
     * of this test holds them.
     */
    private function prepared(string $write): Closure
    {
        $alice  = $this->ref('alice');
        $call   = $this->call('alice');
        $own    = $this->own('alice');
        $item   = $this->items()->create($alice, VaultItemType::Login, 'Old', ['username' => 'old']);
        $folder = $this->folders()->create($alice, 'Old');
        $login  = VaultItemType::Login;

        return match ($write) {
            'client create'             => fn (): mixed => $this->clientItems()->create($call, $own, $login, self::mark('title'), ['password' => self::mark('field')], null, [self::mark('tag')]),
            'client create in a scope'  => fn (): mixed => $this->clientItems()->create($call, 'scope:org-1', $login, self::mark('title'), ['password' => self::mark('field')], null, [self::mark('tag')]),
            'client patch'              => fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $item->editToken, VaultItemPatch::none()->withTitle(self::mark('title'))->withFields(['password' => self::mark('field')])->withTags([self::mark('tag')])),
            'client folder'             => fn (): mixed => $this->clientFolders()->create($call, $own, self::mark('title')),
            'client folder in a scope'  => fn (): mixed => $this->clientFolders()->create($call, 'scope:org-1', self::mark('title')),
            'client folder rename'      => fn (): mixed => $this->clientFolders()->rename($call, $own, $folder->id, self::mark('title')),
            'command create'            => fn (): mixed => $this->items()->create($alice, $login, self::mark('title'), ['password' => self::mark('field')], null, [self::mark('tag')]),
            'command create in a scope' => fn (): mixed => $this->items()->createInScope($alice, 'org-1', $login, self::mark('title'), ['password' => self::mark('field')], null, [self::mark('tag')]),
            'command update'            => fn (): mixed => $this->items()->update($alice, $item->id, self::mark('title'), ['password' => self::mark('field')]),
            'command retag'             => fn (): mixed => $this->items()->retag($alice, $item->id, [self::mark('tag')]),
            'command folder'            => fn (): mixed => $this->folders()->create($alice, self::mark('title')),
            'command folder in a scope' => fn (): mixed => $this->folders()->createInScope($alice, 'org-1', self::mark('title')),
            default                     => fn (): mixed => $this->folders()->rename($alice, $folder->id, self::mark('title')),
        };
    }

    /**
     * A value no source line contains; new at every call, so each run creates its tags again (and fires TAG_CHANGED).
     */
    private static function mark(string $what): string
    {
        return self::prefix($what) . '-' . ++self::$marks;
    }

    private static function prefix(string $what): string
    {
        return strtoupper('trace-' . $what);
    }

    private static function assertCleanException(Throwable $exception, string $where): void
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            self::assertCleanTrace($current->getTrace(), $where . ', dumped');
        }
        self::assertClean(print_r(FlattenException::createFromThrowable($exception)->toArray(), true), $where . ', flattened');
        self::assertClean((string) $exception, $where . ', as text');
    }

    /**
     * The fields never show. A title, a tag or a folder name may show only inside the stored row a listener receives
     * with its event (titles and names are stored as they are; fields only encrypted), never as an argument or a value
     * a closure captured.
     *
     * @param array<mixed> $trace
     */
    private static function assertCleanTrace(array $trace, string $where): void
    {
        self::assertClean(self::dump($trace), $where, ['field']);
        self::assertClean(self::dump($trace, true), $where . ', rows left out', ['title', 'tag']);
    }

    /**
     * @param list<string> $marks
     */
    private static function assertClean(string $text, string $where, array $marks = ['title', 'field', 'tag']): void
    {
        foreach ($marks as $what) {
            self::assertStringNotContainsString(self::prefix($what), $text, $where . ': ' . $what);
        }
    }

    /**
     * What an error page or a log handler would show, with more items than either.
     */
    private static function dump(mixed $value, bool $withoutRows = false): string
    {
        $cloner = new VarCloner();
        $cloner->setMaxItems(20000);
        if ($withoutRows) {
            $cloner->addCasters([
                VaultItem::class   => static fn (): array => [],
                VaultFolder::class => static fn (): array => [],
                VaultTag::class    => static fn (): array => [],
            ]);
        }

        return (string) (new CliDumper())->dump($cloner->cloneVar($value), true);
    }
}
