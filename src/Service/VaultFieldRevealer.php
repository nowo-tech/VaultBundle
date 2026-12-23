<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use Closure;
use DateTimeImmutable;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultFieldRevealCheckEvent;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Event\VaultRevealFailedEvent;
use Nowo\VaultBundle\Event\VaultRevealThrottledEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Internal\HiddenInput;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Security\VaultRevealRateLimiter;
use Nowo\VaultBundle\Security\VaultSecretAccessRateLimiter;
use Nowo\VaultBundle\Support\UserIdResolver;
use Nowo\VaultBundle\Support\VaultRevealedValue;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_diff;
use function array_filter;
use function array_values;
use function base64_decode;
use function implode;
use function in_array;
use function is_array;
use function is_string;

/**
 * Lets one field (or the attachment) of an item leave the vault, after the caller checked View access (1.16.0,
 * contract §6.3): the field must be revealable for the item type, ITEM_FIELD_REVEAL_CHECK may veto it, the per-user
 * limits apply (`security.secret_access_rate_limit`, `reveal.rate_limit`), the payload is decrypted, and the audit event
 * (ITEM_REVEALED, ITEM_COPIED or ITEM_ATTACHMENT_DOWNLOADED) is dispatched **before** the value is returned: a
 * listener that throws refuses the reveal (no audit, no reveal). Nothing it logs, dispatches or throws holds a value.
 *
 * A request that passed the checks and then fails (the value does not decrypt, the audit fails, the client item limit
 * cannot be counted) dispatches REVEAL_FAILED with the channel and the client origin (2.11.0).
 *
 * It refuses users the vault does not accept (1.17.0), but it does **not** check ownership or grants of its own: every
 * caller must first check {@see VaultAccessGuard::canAccessItem()} with {@see VaultAccessAction::View} for that user and
 * item, as the bundle's reveal route, copy and browser extension do (LQ-V-P2-I5).
 */
final readonly class VaultFieldRevealer
{
    /**
     * @param array<string, list<string>>|null $revealableFields `reveal.revealable_fields` (item type => payload keys); null = the secret fields of each type
     */
    public function __construct(
        private VaultPayloadCryptographerInterface $cryptographer,
        private EventDispatcherInterface $eventDispatcher,
        private ?VaultRevealRateLimiter $rateLimiter = null,
        private ?VaultSecretAccessRateLimiter $secretAccessRateLimiter = null,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
        private ?array $revealableFields = null,
        private ?VaultUserReferenceResolverInterface $users = null,
        private ?VaultClientOriginStack $origins = null,
    ) {
    }

    /**
     * Payload keys of the item type that the reveal route answers (the type's secret fields unless configured).
     *
     * @return list<string>
     */
    public function revealableFields(VaultItemType $type): array
    {
        return $this->revealableFields[$type->value] ?? VaultItemFormData::secretPayloadFields($type);
    }

    /**
     * One field for a Show (`reveal`) or a Copy (`copy`). A field allowed for the type but empty returns `''`.
     *
     * @param Closure(): void|null $beforeDecrypt runs after the veto and the limits, before anything is decrypted (2.10.0): the item
     *                                            limit of the client API. What it throws refuses the reveal
     * @param bool $ownClientBudget 2.11.0: the caller states that `$beforeDecrypt` counts this client call in a budget of
     *                              its own (`client_api.secret_access_rate_limit`). Only then, and only inside a client
     *                              call with a `$beforeDecrypt`, the web budgets `security.secret_access_rate_limit` and
     *                              `reveal.rate_limit` are not spent
     *
     * @throws VaultRevealRefusedException
     * @throws VaultDecryptionFailedException
     */
    public function reveal(UserInterface $user, VaultItem $item, string $field, string $purpose = VaultItemRevealedEvent::PURPOSE_REVEAL, ?Closure $beforeDecrypt = null, bool $ownClientBudget = false): VaultRevealedValue
    {
        $purpose = $purpose === VaultItemRevealedEvent::PURPOSE_COPY ? VaultItemRevealedEvent::PURPOSE_COPY : VaultItemRevealedEvent::PURPOSE_REVEAL;
        if (!in_array($field, $this->revealableFields($item->getItemType()), true)) {
            throw new VaultRevealRefusedException(VaultRevealRefusedException::NOT_REVEALABLE);
        }

        $this->authorise($user, $item, [$field], $field, $purpose, $ownClientBudget && $beforeDecrypt instanceof Closure);
        $this->beforeDecrypt($user, $item, [$field], $purpose, $beforeDecrypt);
        $value = self::fieldValue($this->decrypt($user, $item, [$field], $purpose), $field);
        $this->audit($user, $item, [$field], $purpose, self::eventOf($purpose));

        return new VaultRevealedValue($value);
    }

    /**
     * Every field that is not secret, together (2.10.0, the client API's `details`). The names come from the fixed list of
     * the item type, never from `reveal.revealable_fields`. The veto is asked for each field and a vetoed one is left out;
     * the limits count one request, and one audit event names the fields that are returned.
     *
     * @param Closure(): void|null $beforeDecrypt see {@see self::reveal()}
     * @param bool $ownClientBudget see {@see self::reveal()}
     *
     * @throws VaultRevealRefusedException also when no field is left
     * @throws VaultDecryptionFailedException
     *
     * @return HiddenInput<non-empty-array<string, list<string>|string>> field name => value
     *
     * @internal
     */
    public function revealDetails(UserInterface $user, VaultItem $item, string $purpose, ?Closure $beforeDecrypt = null, bool $ownClientBudget = false): HiddenInput
    {
        $purpose = $purpose === VaultItemRevealedEvent::PURPOSE_COPY ? VaultItemRevealedEvent::PURPOSE_COPY : VaultItemRevealedEvent::PURPOSE_REVEAL;
        $type    = $item->getItemType();
        $fields  = $this->authorise($user, $item, array_values(array_diff(VaultItemFormData::payloadFields($type), VaultItemFormData::secretPayloadFields($type))), 'details', $purpose, $ownClientBudget && $beforeDecrypt instanceof Closure);
        $this->beforeDecrypt($user, $item, $fields, $purpose, $beforeDecrypt);
        $payload = $this->decrypt($user, $item, $fields, $purpose);
        $values  = [];
        foreach ($fields as $field) {
            $value = self::fieldValue($payload, $field);
            // The websites are a list, also when there are none.
            $values[$field] = $field === 'websites' && $value === '' ? [] : $value;
        }
        $this->audit($user, $item, $fields, $purpose, self::eventOf($purpose));

        return new HiddenInput($values);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>|string
     */
    private static function fieldValue(#[SensitiveParameter] array $payload, string $field): array|string
    {
        $raw = $payload[$field] ?? '';

        return is_array($raw) ? array_values(array_filter($raw, is_string(...))) : (is_string($raw) ? $raw : '');
    }

    private static function eventOf(string $purpose): string
    {
        return $purpose === VaultItemRevealedEvent::PURPOSE_COPY ? VaultEvents::ITEM_COPIED : VaultEvents::ITEM_REVEALED;
    }

    /**
     * The attachment of a document item: its stored file name and its bytes.
     *
     * @throws VaultRevealRefusedException
     * @throws VaultDecryptionFailedException
     *
     * @return array{name: string, content: VaultRevealedValue}
     */
    public function attachment(UserInterface $user, VaultItem $item): array
    {
        if (!in_array($item->getItemType(), VaultItemType::documentTypes(), true)) {
            throw new VaultRevealRefusedException(VaultRevealRefusedException::NOT_REVEALABLE);
        }

        $this->authorise($user, $item, ['attachment'], 'attachment', VaultItemRevealedEvent::PURPOSE_ATTACHMENT, false);
        $payload = $this->decrypt($user, $item, ['attachment'], VaultItemRevealedEvent::PURPOSE_ATTACHMENT);
        $encoded = $payload['attachmentContent'] ?? null;
        $content = is_string($encoded) && $encoded !== '' ? base64_decode($encoded, true) : false;
        if ($content === false || $content === '') {
            throw new VaultRevealRefusedException(VaultRevealRefusedException::NOT_REVEALABLE);
        }

        $this->audit($user, $item, ['attachment'], VaultItemRevealedEvent::PURPOSE_ATTACHMENT, VaultEvents::ITEM_ATTACHMENT_DOWNLOADED);
        $name = $payload['attachmentName'] ?? null;

        return ['name' => is_string($name) ? $name : '', 'content' => new VaultRevealedValue($content)];
    }

    /**
     * Field veto, then the rate limits, once for the request (both refuse with an exception; throttling dispatches
     * REVEAL_THROTTLED).
     *
     * @param list<string> $fields
     * @param string $limited the name the per-field limit counts under
     * @param bool $ownClientBudget whether the caller counts this request in the client budget ({@see self::reveal()})
     *
     * @return non-empty-list<string> the fields without a veto
     */
    private function authorise(UserInterface $user, VaultItem $item, array $fields, string $limited, string $purpose, bool $ownClientBudget): array
    {
        // 1.17.0 (LQ-V-L1): a user the vault does not accept never gets a decrypted value, whoever calls the service.
        if ($this->users instanceof VaultUserReferenceResolverInterface && !$this->users->isAccepted($user)) {
            throw new VaultAccessDeniedException('Not a vault user.');
        }

        $granted = [];
        foreach ($fields as $field) {
            $check = new VaultFieldRevealCheckEvent($user, $item, $field, $purpose, $this->channel(), $this->origins?->current());
            $this->eventDispatcher->dispatch($check, VaultEvents::ITEM_FIELD_REVEAL_CHECK);
            if ($check->isGranted()) {
                $granted[] = $field;
            }
        }
        if ($granted === []) {
            throw new VaultRevealRefusedException(VaultRevealRefusedException::NOT_REVEALABLE);
        }

        // 2.11.0: a client call with a budget of its own spends neither web budget; anything else (web, extension, a client
        // call nobody counts) spends both.
        if ($ownClientBudget && $this->origins?->current() instanceof VaultClientOrigin) {
            return $granted;
        }
        if ($this->secretAccessRateLimiter instanceof VaultSecretAccessRateLimiter && !$this->secretAccessRateLimiter->consume($user)) {
            $this->throttled($user, $item, VaultRevealThrottledEvent::WINDOW_SECRET_ACCESS, $this->secretAccessRateLimiter->getWindowSeconds());
        }

        $limit = $this->rateLimiter?->consume($user, $item->getId(), $limited);
        if ($limit !== null) {
            $this->throttled($user, $item, $limit['window'], $limit['retryAfter']);
        }

        return $granted;
    }

    private function throttled(UserInterface $user, VaultItem $item, string $window, int $retryAfter): never
    {
        $userId = UserIdResolver::getId($user);
        $this->logger()->warning('Vault reveal throttled.', [
            'bundle'  => 'nowo_vault',
            'action'  => 'reveal_throttled',
            'user_id' => $userId,
            'item_id' => $item->getId(),
            'window'  => $window,
        ]);
        $this->eventDispatcher->dispatch(new VaultRevealThrottledEvent($userId, $item->getId(), $window, $this->origins?->current()), VaultEvents::REVEAL_THROTTLED);

        throw new VaultRevealRefusedException(VaultRevealRefusedException::THROTTLED, $window, $retryAfter);
    }

    /**
     * Runs the client item limit (2.10.0); when it cannot count, REVEAL_FAILED says so before the refusal leaves.
     *
     * @param list<string> $fields
     * @param Closure(): void|null $beforeDecrypt
     */
    private function beforeDecrypt(UserInterface $user, VaultItem $item, array $fields, string $purpose, ?Closure $beforeDecrypt): void
    {
        if (!$beforeDecrypt instanceof Closure) {
            return;
        }

        try {
            $beforeDecrypt();
        } catch (VaultItemLimitUnavailableException $exception) {
            $this->failed($user, $item, $fields, $purpose, VaultRevealFailedEvent::REASON_LIMIT_UNAVAILABLE);

            throw $exception;
        }
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    private function decrypt(UserInterface $user, VaultItem $item, array $fields, string $purpose): array
    {
        try {
            return $this->cryptographer->decrypt($item->getCiphertext());
        } catch (Throwable) {
            $this->failed($user, $item, $fields, $purpose, VaultRevealFailedEvent::REASON_DECRYPTION_FAILED);

            // Generic and without the previous exception: nothing about the key or the payload leaves this method.
            throw new VaultDecryptionFailedException();
        }
    }

    /**
     * REVEAL_FAILED (2.11.0): ids, names and the origin of the call. The refusal is decided, so a listener that throws
     * changes nothing.
     *
     * @param list<string> $fields
     */
    private function failed(UserInterface $user, VaultItem $item, array $fields, string $purpose, string $reason): void
    {
        try {
            $this->eventDispatcher->dispatch(new VaultRevealFailedEvent(
                UserIdResolver::getId($user),
                $item->getId(),
                $item->getItemType(),
                $fields,
                $this->channel(),
                $purpose,
                $item->getOwner()->key(),
                $this->clock?->now() ?? new DateTimeImmutable(),
                $reason,
                $this->origins?->current(),
            ), VaultEvents::REVEAL_FAILED);
        } catch (Throwable $exception) {
            $this->logger()->error('A listener of a failed vault reveal failed.', [
                'bundle'    => 'nowo_vault',
                'action'    => 'reveal_failed',
                'reason'    => $reason,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * Dispatches the audit event before the value leaves: a listener that throws (e.g. its audit write failed)
     * refuses the reveal.
     *
     * @param list<string> $fields
     */
    private function audit(UserInterface $user, VaultItem $item, array $fields, string $purpose, string $eventName): void
    {
        $userId = UserIdResolver::getId($user);

        try {
            $this->eventDispatcher->dispatch(new VaultItemRevealedEvent(
                $userId,
                $item->getId(),
                $item->getItemType(),
                $fields,
                $this->channel(),
                $purpose,
                $item->getOwner()->key(),
                $this->clock?->now() ?? new DateTimeImmutable(),
                $this->origins?->current(),
            ), $eventName);
        } catch (Throwable $exception) {
            $this->logger()->error('Vault reveal refused: audit listener failed.', [
                'bundle'    => 'nowo_vault',
                'action'    => 'reveal_audit_failed',
                'user_id'   => $userId,
                'item_id'   => $item->getId(),
                'exception' => $exception::class,
            ]);
            $this->failed($user, $item, $fields, $purpose, VaultRevealFailedEvent::REASON_AUDIT_FAILED);

            throw new VaultRevealRefusedException(VaultRevealRefusedException::AUDIT_FAILED);
        }

        $this->logger()->info('Vault field revealed.', [
            'bundle'  => 'nowo_vault',
            'action'  => 'item_' . $purpose,
            'user_id' => $userId,
            'item_id' => $item->getId(),
            'field'   => implode(',', $fields),
            'purpose' => $purpose,
            'channel' => $this->channel(),
        ]);
    }

    /**
     * The channel of the running API client call (2.9.0), else `web`.
     */
    private function channel(): string
    {
        return $this->origins?->current()->channel ?? VaultItemRevealedEvent::CHANNEL_WEB;
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ?? new NullLogger();
    }
}
