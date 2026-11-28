<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Contracts;

use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Services\DefaultBallotCreationStrategy;
use Polis\Plugin\Voting\Support\VotableItem;

/**
 * The seam that decides WHICH votables a session's next ballot presents.
 *
 * Ballot creation — the candidate pool to draw from, which pairs are eligible
 * (same-list rules, focus items, tournament progression, …) and the ballot's
 * arity — is the one piece the engine does NOT own. A consumer app binds its own
 * implementation over this contract (the plugin registers a consumer-override-
 * aware binding, exactly like {@see VotingEngineContract}), or uses the shipped
 * {@see DefaultBallotCreationStrategy}.
 *
 * The engine persists whatever set the strategy returns and selects nothing on
 * its own: the "three systems" (list ranking / cross-list / decision helper)
 * are a consumer abstraction expressed entirely through the strategy plus the
 * session's `ephemeral` / `allow_same_list` flags — never hard-coded here.
 */
interface BallotCreationStrategy
{
    /**
     * The set of votables to present on the session's next ballot, or null when
     * no eligible comparison remains (the session is exhausted).
     *
     * The strategy is handed the live {@see VotingSession}; it draws the pool and
     * all other context (already-compared pairs, per-item scores/counts) from it.
     *
     * @return array<int, VotableItem>|null The votables to show (>= 2), or null.
     */
    public function nextBallot(VotingSession $session): ?array;
}
