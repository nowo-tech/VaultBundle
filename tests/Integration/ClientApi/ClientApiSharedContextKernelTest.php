<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Tests\App\ClientApi\ContextClientApiHost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_unique;
use function array_values;
use function assert;

/**
 * 2.11.0: a context policy that implements `VaultClientSharedContextPolicyInterface` is asked about colleagues with the
 * context of the request, in the list and by id, and the answer without a context is never asked.
 */
#[Group('database')]
final class ClientApiSharedContextKernelTest extends KernelTestCase
{
    use ClientApiSupport;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function mappings(): iterable
    {
        yield 'user relation' => ['private_relation_new_worker_api_apictx'];
        yield 'user id' => ['private_id_new_worker_api_apictx'];
    }

    #[Test]
    #[DataProvider('mappings')]
    public function aShareOpensOnlyInTheContextWhereBothAreMembers(string $variant): void
    {
        $this->bootApi($variant);
        $host = $this->host;
        assert($host instanceof ContextClientApiHost);
        // org-3 has the shared list too, but Bob is no colleague of Alice there.
        $host->contexts['org-3']   = new VaultClientVaults(false, true, [], [VaultClientVaults::FEATURE_REVEAL]);
        $host->colleagues['org-3'] = [$this->id('alice')];
        $bobs                      = $this->login('bob', 'Of Bob', ['password' => 'VALUE-B']);
        $this->shareItem('bob', $bobs, 'alice');

        self::assertSame(['Of Bob'], $this->titles('alice', 'vault=shared'));
        self::json($this->api('alice', 'GET', '/items/' . $bobs));
        self::assertSame('VALUE-B', self::json($this->reveal('alice', $bobs))['value']);

        $org3 = ['X-Org-Id' => 'org-3'];
        self::assertSame([], $this->titles('alice', 'vault=shared', $org3));
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . $bobs, null, $org3));
        self::assertError(404, 'not_found', $this->api('alice', 'POST', '/items/' . $bobs . '/reveal', ['field' => 'password', 'purpose' => 'show'], $org3 + ['X-Vault-Check' => $this->proof('alice')]));
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_REVEALED));

        $asked = [];
        foreach ($host->sharedQuestions as [$owner, $context]) {
            self::assertSame($this->id('bob'), $owner);
            $asked[] = $context;
        }
        self::assertSame(['org-1', 'org-3'], array_values(array_unique($asked)));

        // Bob leaves the organization of the first context: closed at the next request there too.
        $host->colleagues['org-1'] = [$this->id('alice')];
        self::assertSame([], $this->titles('alice', 'vault=shared'));
        self::assertError(404, 'not_found', $this->api('alice', 'GET', '/items/' . $bobs));
    }

    #[Test]
    public function aColleagueIsAskedAboutOncePerRequestWithItsContext(): void
    {
        $this->bootApi('private_id_new_worker_api_apictx');
        $host = $this->host;
        assert($host instanceof ContextClientApiHost);
        for ($i = 0; $i < 3; ++$i) {
            $this->shareItem('bob', $this->login('bob', 'B' . $i), 'alice');
        }
        $host->sharedQuestions = [];
        self::assertCount(3, $this->titles('alice', 'vault=shared'));
        self::assertSame([[$this->id('bob'), 'org-1']], $host->sharedQuestions);
    }
}
