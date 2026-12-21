<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use Nowo\VaultBundle\ValueObject\VaultClientOrigin;

use function array_key_last;
use function array_splice;
use function count;

/**
 * The origin of the client call that is running (2.9.0). A stack and not a parameter of every method: the questions to
 * the host application are asked deep inside the access guard. Code that builds an event reads {@see current()} at that
 * moment, never when the event is sent.
 *
 * FrankenPHP worker mode (kernel reset off): {@see run()} always takes its origin off again, also after an exception, so
 * the stack is empty when no call runs. On purpose nothing else empties it, neither a request boundary nor
 * `kernel.reset`: a listener may run a console command or a main request inside a call, and the rest of that call must
 * keep its origin.
 *
 * @internal
 */
final class VaultClientOriginStack
{
    /** @var list<VaultClientOrigin> */
    private array $origins = [];

    /**
     * Runs the operation with this origin; the previous one (or none) is back when it ends, however it ends.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(VaultClientOrigin $origin, callable $operation): mixed
    {
        $depth = count($this->origins);
        // @igor-ignore - Held only while a client call runs; always removed in finally.
        $this->origins[] = $origin;

        try {
            return $operation();
        } finally {
            // @igor-ignore - Held only while a client call runs; always removed in finally.
            array_splice($this->origins, $depth);
        }
    }

    /**
     * The origin of the innermost running client call, or null outside one (web, browser extension, command, host code).
     */
    public function current(): ?VaultClientOrigin
    {
        $last = array_key_last($this->origins);

        return $last === null ? null : $this->origins[$last];
    }
}
