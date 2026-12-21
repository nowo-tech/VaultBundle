<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Security;

use SensitiveParameter;

/**
 * Encrypts and decrypts vault item payloads.
 */
interface VaultPayloadCryptographerInterface
{
    /**
     * Encrypts a payload into an opaque ciphertext string. PHP does not inherit the attribute: repeat it in your own
     * implementation, so that a stack trace does not hold the payload.
     *
     * @param array<string, mixed> $payload
     */
    public function encrypt(#[SensitiveParameter] array $payload): string;

    /**
     * Decrypts a ciphertext back into the payload.
     *
     * @return array<string, mixed>
     */
    public function decrypt(string $ciphertext): array;
}
