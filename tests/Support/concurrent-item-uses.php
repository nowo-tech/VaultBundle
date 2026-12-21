<?php

declare(strict_types=1);

/*
 * One client that opens an item: says READY, reads {"url", "user", "item"} to the end of its input, asks the item limit of the
 * client API (20 an hour) on its own connection, and prints `counted` or `limit`.
 */

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\ClientApi\VaultClientItemLimiter;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Tests\Support\ConcurrentWriter;

require __DIR__ . '/../../vendor/autoload.php';

echo "READY\n";
$input = json_decode((string) stream_get_contents(\STDIN), true, 4, \JSON_THROW_ON_ERROR);
assert(is_array($input));

$configuration = ORMSetup::createAttributeMetadataConfiguration([], true);
if (\PHP_VERSION_ID >= 80400) {
    $configuration->enableNativeLazyObjects(true);
}
$limiter = new VaultClientItemLimiter(new EntityManager(ConcurrentWriter::connect((string) $input['url']), $configuration), new VaultClientTables(), ['read' => ['hour' => 20, 'day' => 60]]);

try {
    $limiter->take((string) $input['user'], (string) $input['item']);
    echo 'counted';
} catch (VaultItemLimitReachedException) {
    echo 'limit';
}
