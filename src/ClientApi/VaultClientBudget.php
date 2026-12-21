<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

use function bin2hex;
use function hash;
use function inet_pton;
use function is_array;
use function is_int;
use function max;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * The two request budgets of the client API (2.10.0), one minute each: requests without a valid token per address, and
 * requests per session. A valid token never spends the budget of its address, so one computer cannot block an office.
 *
 * Best effort, like the vault's other cache budgets: concurrent requests can pass a little over it, and the pool has to be
 * shared by all workers. The limit on opened items is exact and lives in the database ({@see VaultClientItemLimiter}).
 * The cache holds hashes only. Stateless.
 *
 * @internal
 */
final readonly class VaultClientBudget
{
    private const WINDOW = 60;

    /** The IPv4-mapped part of the IPv6 space: such an address is that IPv4 address. */
    private const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public function __construct(
        private CacheItemPoolInterface $cache,
        private int $perAddress,
        private int $perToken,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Counts a request without a valid token.
     *
     * @return int|null seconds to wait when the budget of the address is spent, else null
     */
    public function spendAddress(?string $ip): ?int
    {
        return $this->spend('ip|' . self::network((string) $ip), $this->perAddress);
    }

    /**
     * Counts a request of the session.
     *
     * @return int|null seconds to wait when the budget of the session is spent, else null
     */
    public function spendToken(string $tokenId): ?int
    {
        return $this->spend('token|' . $tokenId, $this->perToken);
    }

    private function spend(string $key, int $max): ?int
    {
        $now  = ($this->clock?->now() ?? new DateTimeImmutable())->getTimestamp();
        $item = $this->cache->getItem('nowo_vault_client_' . hash('sha256', $key));
        $data = $item->isHit() ? $item->get() : null;
        if (!is_array($data) || !is_int($data['count'] ?? null) || !is_int($data['reset'] ?? null) || $data['reset'] <= $now) {
            $data = ['count' => 0, 'reset' => $now + self::WINDOW];
        }
        if ($data['count'] >= $max) {
            return max(1, $data['reset'] - $now);
        }

        ++$data['count'];
        $this->cache->save($item->set($data)->expiresAt(new DateTimeImmutable('@' . $data['reset'])));

        return null;
    }

    /**
     * An IPv4 address, or the /64 network of an IPv6 address: one connection has a whole /64.
     */
    private static function network(string $ip): string
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return 'unknown';
        }
        if (strlen($bytes) === 16) {
            $bytes = str_starts_with($bytes, self::MAPPED) ? substr($bytes, 12) : substr($bytes, 0, 8);
        }

        return bin2hex($bytes);
    }
}
