<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Polis\Plugin\Voting\Support\VotableItem;

/**
 * Canonical, order-independent dedup key for the SET of votables in a ballot —
 * the `ballots.pair_key`.
 *
 * Generalized from the old pairwise key. `forVotables($a, $b)` and
 * `forVotables($b, $a)` yield the same string, and the same mechanism extends to
 * N votables (ranked-choice), so a ballot's set can be de-duplicated regardless
 * of the order its items were presented in. Entity-agnostic: each votable
 * contributes its polymorphic `type#id` handle.
 *
 * {@see for()} remains for the pure integer-id case (two plain ids).
 */
final class ComparisonPairKey
{
    public static function for(int $a, int $b): string
    {
        return min($a, $b).'_'.max($a, $b);
    }

    /**
     * The normalised pair_key for a set of votables: sorted handles joined with
     * "|" (e.g. "App\\Models\\Candidate#3|App\\Models\\Candidate#7").
     */
    public static function forVotables(VotableItem ...$items): string
    {
        return self::forHandles(...array_map(
            static fn (VotableItem $i): string => $i->handle(),
            $items,
        ));
    }

    /**
     * The normalised pair_key for a set of already-resolved string handles.
     */
    public static function forHandles(string ...$handles): string
    {
        sort($handles);

        return implode('|', $handles);
    }
}
