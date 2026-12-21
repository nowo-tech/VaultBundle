<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\BrowserExtension;

use SensitiveParameter;

/**
 * Authenticates browser-extension login requests (username + password).
 *
 * Replace this service or listen to VaultEvents::BROWSER_EXTENSION_AUTH for custom flows.
 */
interface VaultBrowserExtensionAuthenticatorInterface
{
    /**
     * Verifies browser extension login credentials and returns the authentication outcome.
     */
    public function authenticate(string $username, #[SensitiveParameter] string $password): VaultBrowserExtensionAuthResult;
}
