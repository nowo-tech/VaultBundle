<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\E2E;

use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemChangeEvent;
use Nowo\VaultBundle\Tests\App\EventSubscriber\VaultEventRecorderSubscriber;
use Nowo\VaultBundle\Tests\App\ScopesKernel;
use Nowo\VaultBundle\Tests\E2E\Support\VaultWebTestTrait;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * 2.9.0: a save on the item's edit page names what it changed, tags and folder included, and has no client origin.
 */
final class VaultChangedFieldsEndToEndTest extends WebTestCase
{
    use VaultWebTestTrait;

    protected static function getKernelClass(): string
    {
        return ScopesKernel::class;
    }

    #[Test]
    public function theEditPageNamesWhatItChanged(): void
    {
        $client = $this->bootClient();
        $alice  = $this->createUser('alice@example.com');
        $folder = $this->createFolder($alice, 'Work');
        $item   = $this->createItem($alice, 'Mail', payload: ['username' => 'u', 'password' => 'REDACTED-TEST', 'websites' => ['https://example.com']]);
        $client->loginUser($alice);

        foreach ([
            [['title' => 'Mail'], [], ['updated']],
            [['title' => 'Mail 2', 'username' => 'v'], ['title', 'username'], ['updated']],
            [['folder' => $folder->getId(), 'tags][0' => 'work'], ['folder', 'tags'], ['updated', 'moved']],
        ] as [$values, $names, $kinds]) {
            $crawler = $client->request('GET', '/tools/vault/items/' . $item->getId() . '/edit');
            $form    = $crawler->filterXPath('//form[.//input[@name="vault_item_form[title]"]]')->form();
            foreach ($values as $name => $value) {
                $form['vault_item_form[' . $name . ']'] = $value;
            }
            VaultEventRecorderSubscriber::$events = [];
            $client->submit($form);
            self::assertResponseRedirects();

            $seen = [];
            foreach (VaultEventRecorderSubscriber::$events as [$event, $change]) {
                self::assertSame(VaultEvents::ITEM_CHANGED, $event);
                self::assertInstanceOf(VaultItemChangeEvent::class, $change);
                self::assertNull($change->getClientOrigin());
                $seen[$change->getKind()] = $change->getChangedFields();
            }
            self::assertSame($kinds, array_keys($seen));
            self::assertSame($names, $seen['updated']);
            self::assertSame(['folder'], $seen['moved'] ?? ['folder']);
        }
    }
}
