<?php

namespace App\Services\Edge;

/**
 * EDGE 0.9.3 — the users a Branch Server receives may point at a branch or a counter it does not have.
 *
 * A Branch Server holds ONE branch and that branch's counters. The menu copy ships every user whose default branch is this branch
 * OR who is assigned to it through branch_user. Such a user may have a default branch elsewhere, or a default counter that is
 * switched off or belongs to another branch. As-is that is FK 1452 on `users`, and the WHOLE menu copy is refused (first import,
 * every config refresh, and the rebuild after a self-repair).
 *
 * On the Branch Server:
 *  - default branch = THIS branch. It has no branch_user rows, so default_branch_id is how it knows the user may operate here
 *    (EdgeUserAuthz::mayOperateBranch) — exactly the Cloud's truth for every user it was sent.
 *  - default counter = none, unless it is one of the counters this Branch Server has.
 *
 * Used by the Cloud (EdgeBootstrapService users section) and, defensively, by the appliance's first import and config refresh.
 */
final class EdgeUserBranchReferences
{
    /**
     * @param  array<string, mixed>  $row  one users row as shipped / about to be written
     * @param  list<int>  $terminalIds  the counters the Branch Server has
     * @return array<string, mixed>
     */
    public static function normalise(array $row, int $branchId, array $terminalIds): array
    {
        if (array_key_exists('default_branch_id', $row)) {
            $row['default_branch_id'] = $branchId;
        }
        if (array_key_exists('default_terminal_id', $row) && $row['default_terminal_id'] !== null
            && ! in_array((int) $row['default_terminal_id'], array_map('intval', $terminalIds), true)) {
            $row['default_terminal_id'] = null;
        }

        return $row;
    }
}
