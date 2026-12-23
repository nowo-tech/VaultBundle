<?php

declare(strict_types=1);

/*
 * One client that opens an item: says READY, reads {"url", "user", "item"} to the end of its input, asks the item limit of the
 * client API (20 an hour) on its own connection, and prints `counted` or `limit`. With "pause" (seconds) it says LOCKED and
 * waits when it has the person's lock and has saved nothing yet. With "budget" (2.11.0, requests a minute) the client budget
 * of `client_api.secret_access_rate_limit` counts too, and a refusal there prints `throttled`.
 */

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\ClientApi\VaultClientItemLimiter;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Tests\Support\ConcurrentWriter;
use Psr\Clock\ClockInterface;

require __DIR__ . '/../../vendor/autoload.php';

echo "READY\n";
$input = json_decode((string) stream_get_contents(\STDIN), true, 4, \JSON_THROW_ON_ERROR);
assert(is_array($input));

$configuration = ORMSetup::createAttributeMetadataConfiguration([], true);
if (\PHP_VERSION_ID >= 80400) {
    $configuration->enableNativeLazyObjects(true);
}
// The limiter asks for the time after it took the lock and before it reads or writes a use.
$clock = new class((float) ($input['pause'] ?? 0)) implements ClockInterface {
    public function __construct(private readonly float $pause)
    {
    }

    public function now(): DateTimeImmutable
    {
        if ($this->pause > 0) {
            echo "LOCKED\n";
            usleep((int) ($this->pause * 1_000_000));
        }

        return new DateTimeImmutable();
    }
};
$budget  = isset($input['budget']) ? ['max_requests' => (int) $input['budget'], 'window_seconds' => 60] : null;
$limiter = new VaultClientItemLimiter(new EntityManager(ConcurrentWriter::connect((string) $input['url']), $configuration), new VaultClientTables(), ['read' => ['hour' => 20, 'day' => 60]], clock: $clock, secretAccess: $budget);

try {
    $limiter->take((string) $input['user'], (string) $input['item']);
    echo 'counted';
} catch (VaultItemLimitReachedException) {
    echo 'limit';
} catch (VaultRevealRefusedException) {
    echo 'throttled';
}
