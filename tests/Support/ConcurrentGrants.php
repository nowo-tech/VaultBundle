<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Support;

use RuntimeException;

use function dirname;
use function fclose;
use function fgets;
use function fwrite;
use function is_resource;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * A second PHP process that boots the same variant kernel and grants through the vault's own code
 * (`concurrent-grants.php`).
 */
final class ConcurrentGrants
{
    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(private $process, private array $pipes)
    {
    }

    /**
     * Returns when the process is booted and about to make its first call.
     *
     * @param list<array{type: string, id: string, team: string, permission?: string, revoke?: bool}> $calls
     */
    public static function start(string $environment, string $actorId, string $via, array $calls): self
    {
        $pipes   = [];
        $process = proc_open([PHP_BINARY, __DIR__ . '/concurrent-grants.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__, 2));
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the second process.');
        }
        fwrite($pipes[0], json_encode(['environment' => $environment, 'actor' => $actorId, 'via' => $via, 'calls' => $calls], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        while (($line = fgets($pipes[1])) !== false) {
            if (trim($line) === 'READY') {
                return new self($process, $pipes);
            }
        }
        proc_close($process);

        throw new RuntimeException('The second process did not get ready.');
    }

    /**
     * Waits for the end of the process.
     *
     * @return list<array{at: float, result: string|null}> one entry for each call
     */
    public function finish(): array
    {
        $results = [];
        foreach (explode("\n", trim((string) stream_get_contents($this->pipes[1]))) as $line) {
            /** @var array{at: float, result: string|null} $result */
            $result    = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            $results[] = $result;
        }
        fclose($this->pipes[1]);
        proc_close($this->process);

        return $results;
    }
}
