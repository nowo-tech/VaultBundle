<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Event;

use LogicException;
use Nowo\VaultBundle\BrowserExtension\DefaultVaultBrowserExtensionAuthenticator;
use Nowo\VaultBundle\BrowserExtension\VaultBrowserExtensionAuthenticatorInterface;
use Nowo\VaultBundle\BrowserExtension\VaultBrowserExtensionAuthResult;
use Nowo\VaultBundle\Dto\VaultBrowserExtensionLoginMatch;
use Nowo\VaultBundle\Event\VaultBrowserExtensionAuthEvent;
use Nowo\VaultBundle\Service\VaultBrowserExtensionAuthService;
use Nowo\VaultBundle\Service\VaultPasswordGenerator;
use Nowo\VaultBundle\Support\VaultUserRefs;
use Nowo\VaultBundle\Tests\Stub\TestUser;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

use function bin2hex;
use function print_r;
use function random_bytes;
use function serialize;
use function var_export;

final class VaultBrowserExtensionAuthEventTest extends TestCase
{
    public function testExposesCredentials(): void
    {
        $event = new VaultBrowserExtensionAuthEvent('alice@example.com', 'secret-pass');

        self::assertSame('alice@example.com', $event->getUsername());
        self::assertSame('secret-pass', $event->getPassword());
    }

    public function testListenerCanHandleAuth(): void
    {
        $event = new VaultBrowserExtensionAuthEvent('demo', 'secret');
        self::assertFalse($event->isHandled());

        $event->setResult(VaultBrowserExtensionAuthResult::authenticated(VaultUserRefs::fromUser(new TestUser('1'))));
        self::assertTrue($event->isHandled());
        self::assertTrue($event->getResult()?->isSuccess());
    }

    /**
     * 2.10.0 (audit ZOF-v-I6): no dump, cast, export or trace shows the password.
     */
    public function testThePasswordStaysOutOfDumpsAndTraces(): void
    {
        $mark  = 'pw-' . bin2hex(random_bytes(8));
        $event = new VaultBrowserExtensionAuthEvent('alice@example.com', $mark);
        self::assertSame($mark, $event->getPassword());

        $output = new BufferedOutput();
        (new CliDumper(static function (string $line) use ($output): void {
            $output->writeln($line);
        }))->dump((new VarCloner())->cloneVar($event));
        foreach ([print_r($event, true), var_export($event, true), $output->fetch()] as $dump) {
            self::assertStringContainsString('alice@example.com', $dump);
            self::assertStringNotContainsString($mark, $dump);
        }
        try {
            serialize($event);
            self::fail('The event must not be serialized.');
        } catch (LogicException $exception) {
            self::assertStringNotContainsString($mark, $exception->getMessage());
        }

        foreach ([
            [VaultBrowserExtensionAuthEvent::class, '__construct'], [VaultBrowserExtensionAuthService::class, 'login'],
            [VaultBrowserExtensionAuthenticatorInterface::class, 'authenticate'], [DefaultVaultBrowserExtensionAuthenticator::class, 'authenticate'],
            [VaultBrowserExtensionLoginMatch::class, '__construct'], [VaultPasswordGenerator::class, 'estimateStrength'],
        ] as [$class, $method]) {
            $marked = false;
            foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $marked = $marked || ($parameter->getName() === 'password' && $parameter->getAttributes(SensitiveParameter::class) !== []);
            }
            self::assertTrue($marked, $class . '::' . $method);
        }
    }
}
