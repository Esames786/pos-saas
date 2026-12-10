<?php

namespace App\Services\Edge;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — the ONE recovery-key envelope crypto of the appliance, shared by the encrypted backup
 * (EdgeBackupService), the K6 journal (SelfHeal\EdgeJournal) and the K9 heal capture (SelfHeal\EdgeOwnDataRecovery).
 *
 * Extracted unchanged from EdgeBackupService (no new crypto): a random 32-byte data-encryption key (DEK) encrypts the
 * plaintext with AES-256-GCM (Laravel Encrypter, authenticated), and the DEK is wrapped by the branch RECOVERY key that
 * EdgeBackupKeyProvider resolves by key_id (never APP_KEY). A copy sealed here is therefore readable on a replacement
 * machine that recovered the branch key from the Cloud, and an unknown key_id fails closed (BACKUP_KEY_UNKNOWN).
 *
 * Never logs or returns key material.
 */
class EdgeRecoveryEnvelope
{
    public const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly EdgeBackupKeyProvider $keys)
    {
    }

    /**
     * Encrypt a plaintext under a fresh DEK wrapped by the CURRENT recovery key.
     *
     * @return array{key_id: string, wrapped_dek: string, payload: string}
     */
    public function seal(string $plaintext): array
    {
        $dek = random_bytes(32);
        $payload = (new Encrypter($dek, self::CIPHER))->encryptString($plaintext);

        $keyId = $this->keys->currentKeyId();
        $wrappingKey = $this->keys->wrappingKey($keyId);
        $wrappedDek = (new Encrypter($wrappingKey, self::CIPHER))->encryptString(base64_encode($dek));

        return ['key_id' => $keyId, 'wrapped_dek' => $wrappedDek, 'payload' => $payload];
    }

    /**
     * Decrypt an envelope. The recovery key is resolved FIRST (an unknown/revoked key_id throws the provider's own
     * BACKUP_KEY_UNKNOWN / BACKUP_KEY_INVALID); any failure after that (tampered, truncated, wrong key) throws
     * ENVELOPE_CORRUPT — the caller maps it to its own message.
     */
    public function open(string $keyId, string $wrappedDek, string $payload): string
    {
        $wrappingKey = $this->keys->wrappingKey($keyId);

        try {
            $dek = base64_decode((new Encrypter($wrappingKey, self::CIPHER))->decryptString($wrappedDek), true);
            if ($dek === false || strlen($dek) !== 32) {
                throw new RuntimeException('bad dek');
            }

            return (new Encrypter($dek, self::CIPHER))->decryptString($payload);
        } catch (\Throwable) {
            throw new RuntimeException('ENVELOPE_CORRUPT: the envelope could not be decrypted (tampered, partial, or wrong recovery key).');
        }
    }

    /** True when a recovery key is configured for sealing (never reveals it). */
    public function available(): bool
    {
        try {
            $this->keys->wrappingKey($this->keys->currentKeyId());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function currentKeyId(): string
    {
        return $this->keys->currentKeyId();
    }
}
