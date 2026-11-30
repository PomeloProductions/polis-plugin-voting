<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Contracts;

use Polis\Plugin\Voting\Services\VotingStatisticsRecalculator;
use Polis\Plugin\Voting\Support\VotingStatistics;

/**
 * An entity-agnostic, incrementally-maintainable statistic the voting engine can
 * adjust by a delta when it processes a ballot — the SYNC incremental side of the
 * voting tallies {@see VotingStatistics} declares
 * (`voting.ballots_score` / `voting.ballots_completed`, and the derived
 * `voting.win_rate = score ÷ completed`).
 *
 * The engine knows NOTHING about what a statistic is or where it lives. When a vote
 * is recorded, the CONSUMER passes, per ballot item, two lists of these:
 *   - a SCORE list  — each gets the item's ballot `score` applied (+= score);
 *   - a COUNT list  — each gets +1 (one more completed ballot the item was in).
 * The engine applies those deltas (and the inverse when a prior ballot for the same
 * set is superseded by a re-vote), nothing more. WHICH statistics (and at which
 * dimensional slices) tie to an item is entirely the consumer's decision — the
 * consumer supplies concrete implementations that persist the delta wherever its
 * results live.
 *
 * This mirrors the sync-±1 / async-recompute split the host apps already use for
 * other statistics: this seam is the immediate incremental path, while a full
 * recompute ({@see VotingStatisticsRecalculator})
 * remains the reconcile safety-net over the same tallies — the two converge.
 */
interface IncrementableStatistic
{
    /**
     * Apply a signed delta to this statistic's measure. Called with the item's
     * ballot `score` (score list) or 1.0 (count list) on a decided ballot, and the
     * negatives when a superseded ballot's contribution is reverted.
     */
    public function applyDelta(float $delta): void;
}
