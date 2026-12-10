<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * EDGE 0.9.1 (contract K2) — a DETACHED branch's Branch Server asserted `edge_state = local_active` on a heartbeat. The
 * Cloud never hands authority to a detached Branch Server: the beat is refused (409 EDGE_DETACHED), nothing is written,
 * and the answer tells the appliance when and why it was detached so a 0.9.1 appliance can show "Online-only (detached)".
 */
class EdgeDetachedException extends RuntimeException
{
    public const CODE = 'EDGE_DETACHED';

    /** @param array{detached:bool, detached_at:?string, detach_reason:?string, seq:int} $facts */
    public function __construct(public readonly array $facts)
    {
        parent::__construct(self::CODE);
    }
}
