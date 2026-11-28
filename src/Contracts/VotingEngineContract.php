<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Contracts;

use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Support\VotableItem;

/**
 * The entity-agnostic head-to-head voting engine.
 *
 * ONE pairwise mechanism; it persists comparisons and per-owner rankings but
 * owns no notion of "systems" — ballot creation is delegated to a bound
 * {@see BallotCreationStrategy} and the only per-session switches are plain
 * session flags (`ephemeral`, `allow_same_list`). A consumer app binds its own
 * implementation over this contract (the plugin registers a consumer-override-
 * aware binding), or uses the shipped {@see HeadToHeadVotingService}.
 *
 * `voting_type` is REQUIRED on {@see startSession()}; `system` is an OPTIONAL
 * consumer-defined metadata label passed via `$options` and never branched on.
 */
interface VotingEngineContract
{
    /**
     * Start a voting session over a set of candidate items.
     *
     * @param  string  $ownerType  Polymorphic owner type (e.g. App\Models\User).
     * @param  int  $ownerId  Owner id.
     * @param  string  $votingType  REQUIRED consumer category label.
     * @param  array<int, VotableItem>  $items  The candidate pool to rank.
     * @param  array<string, mixed>  $options  system (string label), ephemeral,
     *                                         allow_same_list, subset_only,
     *                                         is_comprehensive, is_revote,
     *                                         is_find_the_best, win_goal, list_id,
     *                                         focus (VotableItem).
     */
    public function startSession(
        string $ownerType,
        int $ownerId,
        string $votingType,
        array $items,
        array $options = []
    ): VotingSession;

    /**
     * The next pair to present, or null when the session is complete.
     *
     * @return array{0: VotableItem, 1: VotableItem}|null
     */
    public function nextComparison(VotingSession $session): ?array;

    /**
     * Record the outcome of a comparison. The winner/loser must be the two items
     * of a valid pair. Persists the comparison, updates rankings (unless the
     * system is ephemeral), and advances session state.
     */
    public function recordVote(
        VotingSession $session,
        VotableItem $winner,
        VotableItem $loser,
        ?VotableItem $firstShown = null
    ): void;

    /**
     * Record a skipped comparison (no winner).
     */
    public function skip(VotingSession $session, VotableItem $itemA, VotableItem $itemB): void;

    /**
     * Mark a session complete; lock placements for persistent systems.
     */
    public function completeSession(VotingSession $session): void;

    /**
     * The current ranking rows for an owner + voting_type, best first.
     *
     * @return array<int, ItemRanking>
     */
    public function rankings(string $ownerType, int $ownerId, string $votingType): array;

    /**
     * A progress summary for an active session (votes cast, estimated completion).
     *
     * @return array<string, mixed>
     */
    public function sessionProgress(VotingSession $session): array;
}
