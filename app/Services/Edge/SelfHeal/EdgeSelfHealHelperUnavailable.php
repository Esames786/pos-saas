<?php

namespace App\Services\Edge\SelfHeal;

use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — the SYSTEM helper (BingooEdgeSelfHealHelper) did not pick a request up, or did not answer in time.
 * The heal never skips the step: it stops with the result `waiting` and resumes on a later run (EdgeSelfHealService).
 */
final class EdgeSelfHealHelperUnavailable extends RuntimeException
{
}
