<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;
use Polis\Plugin\Voting\Contracts\VotingEngineContract;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Support\VotableItem;

/**
 * Entity-agnostic head-to-head (pairwise) voting engine.
 *
 * The engine persists comparisons + per-owner rankings and advances session
 * state. It knows nothing about the domain of the items it ranks — every item is
 * a polymorphic {@see VotableItem} — and nothing about which pairs to show:
 * ballot creation is delegated to a bound {@see BallotCreationStrategy} (the
 * consumer's seam). The engine's only two per-session behavioral switches are
 * plain session flags: `ephemeral` (don't persist rankings) and
 * `allow_same_list` (read by the strategy).
 *
 * This is the generalized distillation of HighScoresCenter's voting engine; the
 * consumer composes its own "systems" (single-list placement, cross-list top-N,
 * ephemeral decision helper incl. the "find the best" tournament) out of those
 * flags plus a strategy.
 */
class HeadToHeadVotingService implements VotingEngineContract
{
    public function __construct(
        private readonly GroupProgressCalculator $progress = new GroupProgressCalculator,
        private readonly RankMaintainer $rankMaintainer = new RankMaintainer,
        private readonly BallotCreationStrategy $ballotStrategy = new DefaultBallotCreationStrategy,
    ) {}

    public function startSession(
        string $ownerType,
        int $ownerId,
        string $votingType,
        array $items,
        array $options = []
    ): VotingSession {
        $items = array_values($items);

        $focus = $options['focus'] ?? null;
        $isRevote = (bool) ($options['is_revote'] ?? false);
        $isEphemeral = (bool) ($options['ephemeral'] ?? false);

        // Ephemeral sessions start clean: clear any prior ephemeral rankings for
        // this owner + voting_type.
        if ($isEphemeral) {
            $this->clearEphemeralRankings($ownerType, $ownerId, $votingType);
        }

        $session = new VotingSession;
        $session->owner_type = $ownerType;
        $session->owner_id = $ownerId;
        // `system` is an optional consumer-defined metadata label (e.g. a tab
        // name); the engine never branches on it.
        $session->system = isset($options['system']) ? (string) $options['system'] : null;
        $session->is_ephemeral = $isEphemeral;
        $session->allow_same_list = (bool) ($options['allow_same_list'] ?? true);
        $session->voting_type = $votingType;
        $session->status = VotingSession::STATUS_ACTIVE;
        $session->subset_only = (bool) ($options['subset_only'] ?? false);
        $session->is_comprehensive = (bool) ($options['is_comprehensive'] ?? false);
        $session->is_revote = $isRevote;
        $session->is_find_the_best = (bool) ($options['is_find_the_best'] ?? false);
        $session->list_id = $options['list_id'] ?? null;
        $session->comparisons_made = 0;
        $session->current_group = 1;

        if ($focus instanceof VotableItem) {
            $session->focus_votable_type = $focus->type;
            $session->focus_votable_id = $focus->id;
        }

        // The candidate pool is pinned in session state so next-comparison
        // selection is deterministic and independent of the host's data source.
        $pool = array_map(static fn (VotableItem $i): array => $i->toArray(), $items);
        $placements = ['pool' => $pool];

        if ($session->is_find_the_best) {
            $placements['find_the_best_wins'] = [];
            $session->win_goal = (int) ($options['win_goal'] ?? max(3, (int) ceil(count($items) / 2)));
            if ($items !== []) {
                $champion = $items[0];
                $session->champion_votable_type = $champion->type;
                $session->champion_votable_id = $champion->id;
                $session->champion_wins = 0;
            }
        }

        $session->group_placements = $placements;
        $session->save();

        // Persistent sessions ensure a ranking row exists for every candidate so
        // tallies have somewhere to land.
        if (! $isEphemeral) {
            foreach ($items as $item) {
                $this->ensureRanking($session, $item);
            }
        }

        return $session;
    }

    public function nextComparison(VotingSession $session): ?array
    {
        // Ballot creation is the consumer's seam: delegate entirely to the bound
        // strategy (candidate pool, eligibility, arity, tournament progression).
        return $this->ballotStrategy->nextBallot($session);
    }

    public function recordVote(
        VotingSession $session,
        VotableItem $winner,
        VotableItem $loser,
        ?VotableItem $firstShown = null
    ): void {
        // The vote is folded into each votable's score: head-to-head is the
        // 2-item case (winner = 1, loser = 0). Ordered winner-first so position
        // reflects rank.
        $this->recordBallot(
            $session,
            scores: [[$winner, 1.0], [$loser, 0.0]],
            firstShown: $firstShown,
        );

        $session->comparisons_made++;
        $session->last_winner_type = $winner->type;
        $session->last_winner_id = $winner->id;

        if ($session->is_find_the_best) {
            $this->applyFindTheBest($session, $winner, $loser);
        }

        if ($this->persistsRankings($session)) {
            $this->applyRankingUpdate($session, $winner, won: true);
            $this->applyRankingUpdate($session, $loser, won: false);
        }

        $session->save();
    }

    public function skip(VotingSession $session, VotableItem $itemA, VotableItem $itemB): void
    {
        // A skipped ballot records the set (so the pair is not offered again) but
        // carries no item scores.
        $this->recordBallot(
            $session,
            votables: [$itemA, $itemB],
            status: Ballot::STATUS_SKIPPED,
        );
    }

    public function completeSession(VotingSession $session): void
    {
        $session->status = VotingSession::STATUS_COMPLETED;
        $session->save();

        // Persistent sessions lock the focus item's placement on completion.
        if ($this->persistsRankings($session) && $session->focus_votable_id !== null) {
            ItemRanking::query()
                ->where('owner_type', $session->owner_type)
                ->where('owner_id', $session->owner_id)
                ->where('voting_type', $session->voting_type)
                ->where('votable_type', $session->focus_votable_type)
                ->where('votable_id', $session->focus_votable_id)
                ->update(['placement_locked_at' => Carbon::now()]);
        }
    }

    public function rankings(string $ownerType, int $ownerId, string $votingType): array
    {
        /** @var array<int, ItemRanking> $rows */
        $rows = ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('voting_type', $votingType)
            // Read the PERSISTED placement (best-first). Rows whose rank has not
            // been computed yet (legacy data pre-backfill) sort last, falling back
            // to the live ordering key so the response is still sensibly ordered.
            ->orderByRaw('global_rank is null')
            ->orderBy('global_rank')
            ->orderByDesc('aggregate_score')
            ->orderByDesc('total_comparisons')
            ->orderBy('votable_id')
            ->get()
            ->all();

        return $rows;
    }

    public function sessionProgress(VotingSession $session): array
    {
        $pool = $this->pool($session);
        $count = count($pool);
        $votes = $session->comparisons_made;

        $percent = $this->progress->calculateProgress(
            votesCast: $votes,
            groupCount: $count,
            placementStreak: $session->stable_votes_count ?? 0,
            candidatesInWindow: $count,
            isPointWindow: false,
        );

        return [
            'votes_cast' => $votes,
            'estimated_completion' => round($percent / 100, 4),
            'progress_percent' => round($percent, 2),
            'pool_size' => $count,
            'system' => $session->system,
            'voting_type' => $session->voting_type,
            'is_find_the_best' => $session->is_find_the_best,
            'champion' => $session->is_find_the_best && $session->champion_votable_id !== null
                ? ['type' => $session->champion_votable_type, 'id' => $session->champion_votable_id, 'wins' => $session->champion_wins]
                : null,
        ];
    }

    // -----------------------------------------------------------------
    // Find-the-best tournament persistence
    // -----------------------------------------------------------------

    private function applyFindTheBest(VotingSession $session, VotableItem $winner, VotableItem $loser): void
    {
        $wins = $session->group_placements['find_the_best_wins'] ?? [];
        $wins[$winner->handle()] = ($wins[$winner->handle()] ?? 0) + 1;

        $placements = $session->group_placements ?? [];
        $placements['find_the_best_wins'] = $wins;
        $session->group_placements = $placements;

        $isChampion = $session->champion_votable_type === $winner->type
            && (int) $session->champion_votable_id === $winner->id;

        if ($isChampion) {
            $session->champion_wins++;
        } else {
            $session->champion_votable_type = $winner->type;
            $session->champion_votable_id = $winner->id;
            $session->champion_wins = $wins[$winner->handle()];
        }

        if ($session->win_goal !== null && $session->champion_wins >= $session->win_goal) {
            $session->status = VotingSession::STATUS_COMPLETED;
        }
    }

    // -----------------------------------------------------------------
    // Ranking persistence
    // -----------------------------------------------------------------

    private function ensureRanking(VotingSession $session, VotableItem $item): ItemRanking
    {
        $ranking = ItemRanking::query()->firstOrCreate(
            [
                'owner_type' => $session->owner_type,
                'owner_id' => $session->owner_id,
                'votable_type' => $item->type,
                'votable_id' => $item->id,
                'voting_type' => $session->voting_type,
            ],
            [
                'list_id' => $item->listId,
                'wins' => 0,
                'total_comparisons' => 0,
                'aggregate_score' => 0,
            ],
        );

        // A brand-new row (score 0) is slotted into its correct ordinal so the
        // scope stays a consistent dense 1..N as candidates are seeded, keeping
        // the per-vote move a pure band shift (never a full re-sort).
        if ($ranking->wasRecentlyCreated) {
            $this->rankMaintainer->insertOnCreate($ranking);
        }

        return $ranking;
    }

    private function applyRankingUpdate(VotingSession $session, VotableItem $item, bool $won): void
    {
        $ranking = $this->ensureRanking($session, $item);

        if ($ranking->first_compared_at === null) {
            $ranking->first_compared_at = Carbon::now();
        }
        $ranking->last_compared_at = Carbon::now();

        if ($won) {
            $ranking->wins++;
        }
        $ranking->total_comparisons++;
        $ranking->aggregate_score = AggregateScoreCalculator::score($ranking->wins, $ranking->total_comparisons);
        $ranking->save();

        // The item's score just changed, so its placement may too: shift it
        // incrementally to its new ordinal (and renumber only the band it crossed)
        // in both the global and per-list scopes.
        $this->rankMaintainer->applyMove($ranking);
    }

    private function clearEphemeralRankings(string $ownerType, int $ownerId, string $votingType): void
    {
        ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('voting_type', $votingType)
            ->forceDelete();
    }

    // -----------------------------------------------------------------
    // State helpers
    // -----------------------------------------------------------------

    /**
     * Whether this session persists rankings beyond the session. Ephemeral
     * sessions (a plain nullable flag, defaulting to persistent) write nothing to
     * `item_rankings`.
     */
    private function persistsRankings(VotingSession $session): bool
    {
        return ! (bool) $session->is_ephemeral;
    }

    /**
     * @return array<int, VotableItem>
     */
    private function pool(VotingSession $session): array
    {
        $pool = $session->group_placements['pool'] ?? [];

        return array_map(static fn (array $i): VotableItem => VotableItem::fromArray($i), $pool);
    }

    /**
     * Persist one ballot over a SET of votables plus a BallotItem per scored
     * entry. The set is de-duplicated by `pair_key`: any prior ballot (live or
     * undone) over the same set in this session is force-replaced so re-voting
     * updates rather than duplicates.
     *
     * Head-to-head is the 2-item case; the same path records an N-item ballot by
     * passing N scored entries. A skipped ballot passes no scores (no items).
     *
     * @param  array<int, VotableItem>  $votables  The full set (for pair_key); derived from $scores when omitted.
     * @param  array<int, array{0: VotableItem, 1: float}>  $scores  Rank-ordered votable + score; empty for a skip.
     */
    private function recordBallot(
        VotingSession $session,
        array $votables = [],
        array $scores = [],
        string $status = Ballot::STATUS_DECIDED,
        ?VotableItem $firstShown = null,
    ): Ballot {
        if ($votables === []) {
            $votables = array_map(static fn (array $s): VotableItem => $s[0], $scores);
        }

        $pairKey = $this->pairKey(...$votables);
        $this->replaceBallotsByPairKey($session, $pairKey);

        $ballot = new Ballot;
        $ballot->voting_session_id = $session->id;
        $ballot->status = $status;
        $ballot->pair_key = $pairKey;
        if ($firstShown !== null) {
            $ballot->first_shown_votable_type = $firstShown->type;
            $ballot->first_shown_votable_id = $firstShown->id;
        }
        $ballot->group = $session->current_group;
        $ballot->save();

        $position = 0;
        foreach ($scores as [$votable, $score]) {
            $item = new BallotItem;
            $item->ballot_id = $ballot->id;
            $item->votable_type = $votable->type;
            $item->votable_id = $votable->id;
            $item->score = $score;
            $item->was_first_shown = $firstShown !== null && $votable->equals($firstShown);
            $item->position = $position++;
            $item->save();
        }

        return $ballot;
    }

    /**
     * Force-remove any prior ballot (live or soft-deleted) over the same set in
     * this session, along with its items.
     */
    private function replaceBallotsByPairKey(VotingSession $session, string $pairKey): void
    {
        $ballots = Ballot::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->where('voting_session_id', $session->id)
            ->where('pair_key', $pairKey)
            ->get();

        if ($ballots->isEmpty()) {
            return;
        }

        BallotItem::query()->whereIn('ballot_id', $ballots->modelKeys())->delete();

        foreach ($ballots as $ballot) {
            $ballot->forceDelete();
        }
    }

    /**
     * Order-independent pair_key across the SET of polymorphic votables (uses the
     * string handle so types never collide; generalizes to N votables).
     */
    private function pairKey(VotableItem ...$items): string
    {
        return ComparisonPairKey::forVotables(...$items);
    }
}
