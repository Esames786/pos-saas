<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — the K9 fallback used ONLY when stream S4's EdgeOwnDataRecovery is not installed (this branch before
 * integration). It captures nothing and restores nothing, so it can never PROVE own data is kept: the self-heal then repairs only
 * when its own census shows the old database holds no unsynced event, no PIN and no local customer (or when the old database is
 * readable and empty). Anything else ends in `failed` with the broken data kept in place. Not a stub of S4's behaviour.
 */
final class EdgeOwnDataRecoveryUnavailable implements EdgeOwnDataRecoveryContract
{
    public const REASON = 'K9_UNAVAILABLE: the own-data recovery (journal + capture) is not installed in this build.';

    public function captureFromLiveDb(): array
    {
        return ['ok' => false, 'file' => null, 'counts' => [], 'unreadable_tables' => [], 'error' => self::REASON];
    }

    public function restoreInto(?string $capturedFile): array
    {
        return ['ok' => false, 'source' => null, 'counts' => [], 'missing' => [], 'error' => self::REASON];
    }

    public function unsyncedEventCount(): ?int
    {
        return null;
    }
}
