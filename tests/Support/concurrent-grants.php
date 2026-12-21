<?php

declare(strict_types=1);

/*
 * Grants through the vault's own code in a second process, on the database the test booted (2.9.0, REQ-RUNTIME-003).
 * Reads {"environment", "actor", "via", "calls": [{"type", "id", "team", "permission", "revoke"}, ...]} on stdin, boots
 * the same variant kernel, prints READY, makes the calls and prints one JSON line for each: {"at": seconds, "result"}.
 * "via": "commands" (the 2.1 port) or "service" (what the share page calls, with no transaction around it).
 */

use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Service\VaultGrantCommandsInterface;
use Nowo\VaultBundle\Service\VaultGrantService;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\ValueObject\VaultUserRef;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$input  = json_decode((string) stream_get_contents(\STDIN), true, 512, \JSON_THROW_ON_ERROR);
$kernel = new VariantKernel($input['environment'], false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$actor     = $container->get('doctrine')->getManager()->find(User::class, $input['actor']);
$ref       = VaultUserRef::ofId((string) $input['actor']);
$service   = $container->get(VaultGrantService::class);
$commands  = $container->get('test.port.' . VaultGrantCommandsInterface::class);
fwrite(\STDOUT, "READY\n");
fflush(\STDOUT);

foreach ($input['calls'] as $call) {
    $type = VaultResourceType::from($call['type']);
    try {
        if ($call['revoke'] ?? false) {
            $result = 'none';
            foreach ($commands->listForResource($ref, $type, $call['id']) as $grant) {
                if ($grant->granteeId === $call['team']) {
                    $result = $commands->revoke($ref, $grant->id) ? 'revoked' : 'gone';
                }
            }
        } elseif ($input['via'] === 'commands') {
            $result = $commands->grant($ref, $type, $call['id'], GranteeType::Team, $call['team'], VaultPermission::from($call['permission']))->result?->value;
        } else {
            $result = $service->grantAs($actor, $type, $call['id'], GranteeType::Team, $call['team'], VaultPermission::from($call['permission']))->value;
        }
    } catch (Throwable $exception) {
        $result = $exception::class . ': ' . $exception->getMessage();
    }
    fwrite(\STDOUT, json_encode(['at' => microtime(true), 'result' => $result], \JSON_THROW_ON_ERROR) . "\n");
}
exit(0);
