<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\Contract;

use Nowo\VaultBundle\Tests\Support\PageFixtures;
use Twig\Environment;

use function dirname;

/**
 * Twig environment of the UiKit page contract test for the bundle: bundle views and catalogue, strict
 * missing-translation rule.
 *
 * @phpstan-require-extends \Nowo\UiKitBundle\Test\PageContractTestCase
 */
trait VaultContractEnvironment
{
    protected static function templatePaths(): array
    {
        return ['NowoVaultBundle' => dirname(__DIR__, 3) . '/src/Resources/views'];
    }

    /**
     * 2.7 host templates of the scope pages (owner context slot, empty-state note).
     */
    protected static function inlineTemplates(): array
    {
        return [
            PageFixtures::SCOPE_CONTEXT_TEMPLATE => '<nav data-testid="host-scope-context">{{ scope }}</nav>',
            PageFixtures::EMPTY_NOTE_TEMPLATE    => '<p data-testid="host-empty-note">{{ scope }}</p>',
        ];
    }

    /**
     * 2.7: the bundle's `nowo_vault_scope_path()` (scope URLs), on the fixtures' URL generator.
     */
    protected function configureTwig(Environment $twig): void
    {
        $twig->addExtension(PageFixtures::scopeUrlExtension());
    }

    protected static function translationDirs(): array
    {
        return [dirname(__DIR__, 3) . '/src/Resources/translations'];
    }

    protected static function templatesDocument(): string
    {
        return dirname(__DIR__, 3) . '/docs/TEMPLATES.md';
    }

    protected static function strictMissingTranslations(): bool
    {
        return true;
    }
}
