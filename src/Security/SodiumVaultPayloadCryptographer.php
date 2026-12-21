<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Security;

use JsonException;
use RuntimeException;
use SensitiveParameter;

use function base64_decode;
use function base64_encode;
use function json_decode;
use function json_encode;
use function json_last_error;
use function json_last_error_msg;
use function sodium_crypto_secretbox;
use function sodium_crypto_secretbox_keygen;
use function sodium_crypto_secretbox_open;
use function strlen;

use const JSON_ERROR_NONE;
use const SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
use const SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

/**
 * Encrypts vault item payloads with libsodium secretbox (server-side master key).
 */
final readonly class SodiumVaultPayloadCryptographer implements VaultPayloadCryptographerInterface
{
    private string $key;

    /**
     * Creates the cryptographer from a base64-encoded 32-byte libsodium key (throws on an invalid key).
     */
    public function __construct(string $encryptionKeyBase64)
    {
        $decoded = base64_decode($encryptionKeyBase64, true);
        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('nowo_vault.encryption_key must be a base64-encoded 32-byte libsodium key.');
        }

        $this->key = $decoded;
    }

    /**
     * Generates a new random base64-encoded secretbox key.
     */
    public static function generateKeyBase64(): string
    {
        $key = sodium_crypto_secretbox_keygen();

        return base64_encode($key);
    }

    /**
     * Encrypts the JSON-encoded payload with a random nonce (base64 of nonce + ciphertext).
     */
    public function encrypt(#[SensitiveParameter] array $payload): string
    {
        // Not JSON_THROW_ON_ERROR: the stack trace of an exception that json_encode() throws itself holds the payload.
        $json = json_encode($payload);
        if ($json === false) {
            throw new JsonException(json_last_error_msg(), json_last_error());
        }
        $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($json, $nonce, $this->key);

        return base64_encode($nonce . $cipher);
    }

    /**
     * Decrypts and JSON-decodes a payload produced by encrypt() (throws on invalid or tampered input).
     */
    public function decrypt(string $ciphertext): array
    {
        $raw = base64_decode($ciphertext, true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 1) {
            throw new RuntimeException('Invalid vault ciphertext.');
        }

        $nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $json = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);

        if ($json === false) {
            throw new RuntimeException('Vault decryption failed.');
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new JsonException(json_last_error_msg(), json_last_error());
        }

        return $data;
    }
}
