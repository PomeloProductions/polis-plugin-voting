<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Contracts;

use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Support\VotableItem;

/**
 * The entity-agnostic voting engine — raw voting data only.
 *
 * It persists comparisons and per-owner rankings but interprets nothing. Ballot
 * creation is delegated to a bound {@see BallotCreationStrategy}; the engine's
 * only "type" concept is the {@see VotingMethod} (how a ballot is displayed and
 * answered), and the only per-session switches are plain flags (`ephemeral`,
 * `allow_same_list`). A consumer app binds its own implementation over this
 * contract, or uses the shipped {@see HeadToHeadVotingService}.
 *
 * Rankings are scoped by `list_id` — the ledger key. Rankings aggregate per
 * `(owner_type, owner_id, list_id)`; `voting_method` is NOT a scope.
 */
interface VotingEngineContract
{
    /**
     * Start a voting session over a set of candidate items.
     *
     * @param  string  $ownerType  Polymorphic owner type (e.g. App\Models\User).
     * @param  int  $ownerId  Owner id.
     * @param  VotingMethod  $method  How ballots are displayed and answered.
     * @param  array<int, VotableItem>  $items  The candidate pool to rank.
     * @param  array<string, mixed>  $options  ephemeral, allow_same_list, list_id
     *                                         (the ledger key; defaults to the
     *                                         items' common list).
     */
    public function startSession(
        string $ownerType,
        int $ownerId,
        VotingMethod $method,
        array $items,
        array $options = []
    ): VotingSession;

    /**
     * The next set of votables to present, or null when the session is complete.
     *
     * @return array<int, VotableItem>|null
     */
    public function nextComparison(VotingSession $session): ?array;

    /**
     * Record the outcome of a comparison. The winner/loser must be the two items
     * of a valid pair. Persists the comparison, updates rankings (unless the
     * session is ephemeral), and advances session state.
     *
     * @param  array<string, array{score?: array<int, IncrementableStatistic>, count?: array<int, IncrementableStatistic>}>  $itemStatistics
     *                                                                                                                                        Per ballot item (keyed by {@see VotableItem::handle()}), the consumer's
     *                                                                                                                                        SCORE statistics (each receives += the item's ballot score) and COUNT
     *                                                                                                                                        statistics (each receives += 1). The engine applies these deltas (and
     *                                                                                                                                        the inverse when a re-vote supersedes a prior ballot) but owns nothing
     *                                                                                                                                        about them. Empty = maintain no statistics.
     */
    public function recordVote(
        VotingSession $session,
        VotableItem $winner,
        VotableItem $loser,
        ?VotableItem $firstShown = null,
        array $itemStatistics = []
    ): void;

    /**
     * Record a skipped comparison (no winner).
     */
    public function skip(VotingSession $session, VotableItem $itemA, VotableItem $itemB): void;

    /**
     * Mark a session complete.
     */
    public function completeSession(VotingSession $session): void;

    /**
     * The current ranking rows for an owner + ledger (list_id), best first.
     *
     * @return array<int, ItemRanking>
     */
    public function rankings(string $ownerType, int $ownerId, int $listId): array;

    /**
     * A progress summary for an active session (votes cast, estimated completion).
     *
     * @return array<string, mixed>
     */
    public function sessionProgress(VotingSession $session): array;
}
