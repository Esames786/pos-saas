<?php

namespace App\Support;

/**
 * ITEM-NOTE-1: the cashier's typed instruction for one item ("less spicy, no onion").
 * One rule for every write path (Hold, Pay, Bill Preview): trim it, squeeze the spaces,
 * keep at most 190 characters, and store nothing when it is empty.
 */
final class ItemNote
{
    public const MAX = 190;

    public static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $note = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $note === '' ? null : mb_substr($note, 0, self::MAX);
    }
}
