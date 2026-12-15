<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\Contract;

use Nowo\UiKitBundle\Test\PageContractTestCase;
use Nowo\UiKitBundle\Test\PageFixture;
use Nowo\VaultBundle\Tests\Support\PageFixtures;
use Nowo\VaultBundle\Ui\VaultPages;

/**
 * REQ-UI-003 page contract of the pages added in 1.16.0 (scope vault list, catalogue, health, export, share page with temporary grants).
 */
final class Vault116PageContractTest extends PageContractTestCase
{
    use VaultContractEnvironment;

    public static function pageFixtures(): iterable
    {
        yield 'scope items' => new PageFixture('@NowoVaultBundle/vault/scope_items.html.twig', PageFixtures::scopeItems());
        yield 'scope items (empty, no create)' => new PageFixture('@NowoVaultBundle/vault/scope_items.html.twig', PageFixtures::scopeItems(true));
        yield 'scope items (header actions in the page-actions menu)' => new PageFixture('@NowoVaultBundle/vault/scope_items.html.twig', PageFixtures::scopeItems(false, PageFixtures::factory(new VaultPages(headerActions: 'page_actions'))));
        // 2.7 (Beacon VA-SCOPE-LAYOUT, CARD-PRIMARY): toolbar, owner context, no kit header, empty-state note.
        yield 'scope items (2.7 scope layout)' => new PageFixture('@NowoVaultBundle/vault/scope_items.html.twig', PageFixtures::scopeItems(false, PageFixtures::factory(PageFixtures::scopeLayoutPages())));
        yield 'scope items (2.7 scope layout, empty)' => new PageFixture('@NowoVaultBundle/vault/scope_items.html.twig', PageFixtures::scopeItems(true, PageFixtures::factory(PageFixtures::scopeLayoutPages())));
        yield 'catalogue (2.7 scope layout)' => new PageFixture('@NowoVaultBundle/vault/catalogue.html.twig', PageFixtures::catalogue(false, PageFixtures::factory(PageFixtures::scopeLayoutPages())));
        yield 'health (2.7 scope layout)' => new PageFixture('@NowoVaultBundle/vault/health.html.twig', PageFixtures::health(false, PageFixtures::factory(PageFixtures::scopeLayoutPages())));
        yield 'catalogue' => new PageFixture('@NowoVaultBundle/vault/catalogue.html.twig', PageFixtures::catalogue());
        yield 'catalogue (empty)' => new PageFixture('@NowoVaultBundle/vault/catalogue.html.twig', PageFixtures::catalogue(true));
        yield 'health' => new PageFixture('@NowoVaultBundle/vault/health.html.twig', PageFixtures::health());
        yield 'health (empty)' => new PageFixture('@NowoVaultBundle/vault/health.html.twig', PageFixtures::health(true));
        yield 'export' => new PageFixture('@NowoVaultBundle/vault/export.html.twig', PageFixtures::export());
        yield 'export (JSON only)' => new PageFixture('@NowoVaultBundle/vault/export.html.twig', PageFixtures::export(true));
        yield 'share (temporary grants)' => new PageFixture('@NowoVaultBundle/vault/share.html.twig', PageFixtures::shareTemporary());
    }
}
