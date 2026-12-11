<?php

namespace App\Services\Edge\SelfHeal;

use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — a heal step that cannot continue.
 *
 *   retryable  the heal resumes from the same phase later (back-off): no internet and no kept snapshot, MySQL slow to stop, ...
 *   unsafe     the appliance's own data (unsynced events, PINs, local customers) is not provably kept: the heal stops for a
 *              person, keeps the broken data where it is and never deletes it automatically (K5).
 *   waiting    the SYSTEM helper did not answer: nothing is skipped, the heal resumes from the same phase on the next run.
 */
final class EdgeSelfHealFailure extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = true, public readonly bool $unsafe = false, public readonly bool $waiting = false)
    {
        parent::__construct($message);
    }

    public static function waiting(string $message): self
    {
        return new self($message, true, false, true);
    }

    public static function retry(string $message): self
    {
        return new self($message, true, false);
    }

    public static function unsafe(string $message): self
    {
        return new self($message, false, true);
    }

    public static function attended(string $message): self
    {
        return new self($message, false, false);
    }
}
