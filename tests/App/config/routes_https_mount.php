<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\RouteCollection;

/*
 * 2.12.0 (ZRK-L2): the vault routes, with the project mount's list route constrained to https. Over plain http the router
 * then generates an absolute https:// URL for it (another origin than the request), as a mount behind an untrusted proxy
 * or with a host requirement would.
 *
 * @var PhpFileLoader $loader
 */
$collection = $loader->import('.', 'nowo_vault');
assert($collection instanceof RouteCollection);
$collection->get('project_vault_items')?->setSchemes(['https']);

return $collection;
