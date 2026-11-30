<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Enums;

use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;

/**
 * How a ballot is presented to the voter and how they respond.
 *
 * This is the plugin's single "type" concept. It governs ballot DISPLAY and the
 * shape of a valid response — nothing about which items are on a ballot (that is the
 * consumer's {@see BallotCreationStrategy}), nor how
 * results are interpreted (the consumer's concern). The set is intentionally open:
 * new methods can be added without touching consumers that don't use them.
 *
 *  - HEAD_TO_HEAD:   two votables, the voter picks the better one (scores 1 / 0).
 *  - RANKED_CHOICE:  the voter orders a set of votables (positional scores).
 *  - MULTIPLE_CHOICE: the voter picks one (or more) from a set of options.
 */
enum VotingMethod: string
{
    case HEAD_TO_HEAD = 'head_to_head';
    case RANKED_CHOICE = 'ranked_choice';
    case MULTIPLE_CHOICE = 'multiple_choice';

    /**
     * Ballot size bounds for the method, as [min, max] votables per ballot.
     * `null` max means unbounded (the whole list may appear on one ballot).
     *
     * @return array{0: int, 1: int|null}
     */
    public function ballotSize(): array
    {
        return match ($this) {
            self::HEAD_TO_HEAD => [2, 2],
            self::RANKED_CHOICE => [2, null],
            self::MULTIPLE_CHOICE => [2, null],
        };
    }
}
