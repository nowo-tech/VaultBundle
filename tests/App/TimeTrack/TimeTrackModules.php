<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\TimeTrack;

use Nowo\TimeTrackBundle\Client\ClientCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientContextOption;
use Nowo\TimeTrackBundle\Client\ClientContextPolicyInterface;
use Nowo\TimeTrackBundle\Client\ClientFamilyCredentialMinterInterface;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;

use function array_map;
use function in_array;

/**
 * TimeTrackBundle's side of an application with two organizations: where the vault module is open.
 */
final class TimeTrackModules implements ClientCapabilitiesProviderInterface, ClientContextPolicyInterface, ClientFamilyCredentialMinterInterface
{
    public const ORGANIZATIONS = ['org-a', 'org-b'];

    /** @var list<string> organizations where the vault module is open */
    public array $open = self::ORGANIZATIONS;

    public function canUse(TimeTrackUserRef $user, string $feature, ?string $contextId): bool
    {
        return $feature !== 'vault' || $contextId === null || $contextId === '' || in_array($contextId, $this->open, true);
    }

    public function contextFor(TimeTrackUserRef $user, string $requested, string $feature): ?string
    {
        return in_array($requested, self::ORGANIZATIONS, true) ? $requested : null;
    }

    public function contextsOf(TimeTrackUserRef $user, string $feature): array
    {
        return array_map(static fn (string $key): ClientContextOption => new ClientContextOption($key, $key), self::ORGANIZATIONS);
    }

    public function mintForFamily(DeviceCredentialRequest $request): string
    {
        return 'credential';
    }

    public function mintForDevice(TimeTrackUserRef $user, ClientType $clientType, string $clientName, array $scopes): string
    {
        return 'credential';
    }
}
