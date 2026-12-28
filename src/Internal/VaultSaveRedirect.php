<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Nowo\UiKitBundle\Dialog\RemoteDialogTarget;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2.12.0: the answer after an item save that is already committed, so it never throws.
 *
 * The page gets the pre-2.12 redirect to the generated URL (303 + `Vary`), whatever it is: a mount route with a host or
 * scheme requirement may generate an absolute URL, which a browser follows as before. The item dialog gets UiKit's
 * `204` + redirect header to a same-origin path only: the target when it is one, else the fallback (the vault index),
 * else `/`. A cross-origin URL is never handed to the dialog's script.
 *
 * @internal
 */
final class VaultSaveRedirect
{
    public static function after(RemoteDialogResponder $responder, Request $request, string $url, string $fallback): Response
    {
        if (!$responder->isDialog($request)) {
            return $responder->fragment(new RedirectResponse($url, Response::HTTP_SEE_OTHER));
        }

        $path = RemoteDialogTarget::tryPath($url, $request) ?? RemoteDialogTarget::tryPath($fallback, $request) ?? '/';

        return $responder->redirect($path, Response::HTTP_SEE_OTHER, $request);
    }
}
