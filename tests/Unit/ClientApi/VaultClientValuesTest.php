<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\ClientApi;

use InvalidArgumentException;
use LogicException;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\ClientApi\VaultClientCheckSecret;
use Nowo\VaultBundle\ClientApi\VaultClientSession;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function hash;
use function print_r;
use function serialize;
use function var_export;

final class VaultClientValuesTest extends TestCase
{
    #[Test]
    public function aCheckSecretIsMadeHashedAndCompared(): void
    {
        $secret = VaultClientCheckSecret::generate();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $secret->value());
        self::assertNotSame($secret->value(), VaultClientCheckSecret::generate()->value());
        self::assertSame(hash('sha256', $secret->value()), $secret->hash());
        self::assertTrue(VaultClientCheckSecret::matches($secret->hash(), $secret->value()));
        self::assertFalse(VaultClientCheckSecret::matches($secret->hash(), VaultClientCheckSecret::generate()->value()));
        self::assertFalse(VaultClientCheckSecret::matches(VaultClientCheckSecret::hashOf(''), ''));
        self::assertFalse(VaultClientCheckSecret::isWellFormed($secret->value() . "\n"));
    }

    #[Test]
    public function aCheckSecretIsNotPrintedOrSerialized(): void
    {
        $secret = VaultClientCheckSecret::generate();
        self::assertStringNotContainsString($secret->value(), print_r($secret, true) . var_export($secret, true));
        $this->expectException(LogicException::class);
        serialize($secret);
    }

    #[Test]
    public function aScopeCannotHaveTheKeyOfAPersonalVault(): void
    {
        self::assertTrue((new VaultClientVaults(scopes: ['org-1' => 'One']))->hasScope('org-1'));
        foreach (['personal', 'shared', '', 'with space'] as $key) {
            try {
                new VaultClientVaults(scopes: [$key => 'x']);
                self::fail('Accepted: ' . $key);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('scope key', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function aSessionWithoutAContextOpensNothing(): void
    {
        $session = new VaultClientSession(new VaultClientPrincipal('1', 'p', 's', 'desktop', []), 'me', 'request-1');
        self::assertNull($session->origin());
        self::assertFalse($session->vaults()->personal || $session->vaults()->shared);
        foreach ([$session->call(...), $session->user(...)] as $ask) {
            try {
                $ask();
                self::fail('Answered without a context or a person.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('needs a', $exception->getMessage());
            }
        }
    }
}
