<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;
use Polis\Plugin\Voting\Contracts\IncrementableStatistic;
use Polis\Plugin\Voting\Contracts\VotingEngineContract;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * Entity-agnostic voting engine — raw voting data only.
 *
 * The engine persists comparisons + per-owner rankings and advances session
 * state. It knows nothing about the domain of the items it ranks — every item is
 * a polymorphic {@see VotableItem} — nor about which items to compare next:
 * ballot creation is delegated to a bound {@see BallotCreationStrategy}. Its only
 * "type" concept is the {@see VotingMethod} (how a ballot is shown / answered);
 * its only per-session behavioral switches are plain flags: `ephemeral` (don't
 * persist rankings) and `allow_same_list` (read by the strategy).
 *
 * Rankings are scoped by `list_id` — the ledger key. Any interpretation of the
 * raw data (placement, groups, champions, find-the-best, rankings meaning) is a
 * CONSUMER concern and lives in the consumer's own state.
 */
class HeadToHeadVotingService implements VotingEngineContract
{
    public function __construct(
        private readonly BallotCreationStrategy $ballotStrategy = new DefaultBallotCreationStrategy,
    ) {}

    public function startSession(
        string $ownerType,
        int $ownerId,
        VotingMethod $method,
        array $items,
        array $options = []
    ): VotingSession {
        $items = array_values($items);

        $isEphemeral = (bool) ($options['ephemeral'] ?? false);
        $listId = $this->resolveListId($options, $items);

        // Ephemeral sessions start clean: clear any prior ephemeral rankings for
        // this owner + ledger.
        if ($isEphemeral) {
            $this->clearRankings($ownerType, $ownerId, $listId);
        }

        $session = new VotingSession;
        $session->owner_type = $ownerType;
        $session->owner_id = $ownerId;
        $session->list_id = $listId;
        $session->voting_method = $method->value;
        $session->status = VotingSession::STATUS_ACTIVE;
        $session->is_ephemeral = $isEphemeral;
        $session->allow_same_list = (bool) ($options['allow_same_list'] ?? true);
        $session->comparisons_made = 0;
        // Pin the candidate pool so ballot selection is deterministic and
        // independent of the host's data source.
        $session->items = array_map(static fn (VotableItem $i): array => $i->toArray(), $items);
        $session->save();

        // Persistent sessions ensure a ranking row exists for every candidate so
        // tallies have somewhere to land. Seeded in a BULK upsert (not a per-item
        // firstOrCreate) so the query count is invariant w.r.t. the candidate
        // count — a session start over a large library must not be O(N) in queries.
        if (! $isEphemeral) {
            $this->bulkSeedRankings($session, $items);
        }

        return $session;
    }

    public function nextComparison(VotingSession $session): ?array
    {
        // Ballot creation is the consumer's seam: delegate entirely to the bound
        // strategy (candidate pool, eligibility, arity).
        return $this->ballotStrategy->nextBallot($session);
    }

    /**
     * @param  array<string, array{score?: array<int, IncrementableStatistic>, count?: array<int, IncrementableStatistic>}>  $itemStatistics
     *                                                                                                                                        Per ballot-item (keyed by {@see VotableItem::handle()}) the consumer's
     *                                                                                                                                        SCORE list (each gets += the item's ballot score) and COUNT list (each
     *                                                                                                                                        gets += 1). Empty = the engine maintains no statistics (standalone use).
     */
    public function recordVote(
        VotingSession $session,
        VotableItem $winner,
        VotableItem $loser,
        ?VotableItem $firstShown = null,
        array $itemStatistics = []
    ): void {
        // The vote is folded into each votable's score: head-to-head is the
        // 2-item case (winner = 1, loser = 0). Ordered winner-first so position
        // reflects rank.
        $scores = [[$winner, 1.0], [$loser, 0.0]];

        // A re-vote force-replaces the prior ballot over this set; revert that
        // ballot's statistic contributions FIRST (before recordBallot deletes it)
        // so the running tallies net out exactly.
        if ($itemStatistics !== []) {
            $this->revertSupersededStatistics($session, [$winner, $loser], $itemStatistics);
        }

        $this->recordBallot(
            $session,
            scores: $scores,
            firstShown: $firstShown,
        );

        $session->comparisons_made++;
        $session->save();

        // The incremental voting statistics (the consumer's score-sum / ballot-count
        // cells): apply this ballot's contributions. The item_rankings cache below is
        // kept for now; it is the per-item fast cache these statistics generalize.
        if ($itemStatistics !== []) {
            $this->applyBallotStatistics($scores, $itemStatistics, 1.0);
        }

        if ($this->persistsRankings($session)) {
            $this->applyRankingUpdate($session, $winner, won: true);
            $this->applyRankingUpdate($session, $loser, won: false);
            $this->assignRanks($session->owner_type, $session->owner_id, $session->list_id);
        }
    }

    /**
     * Apply each ballot item's statistics: for [votable, score], the item's SCORE
     * list each receives $sign*score and its COUNT list each receives $sign*1. The
     * engine stays agnostic — it only applies the consumer-supplied deltas.
     *
     * @param  array<int, array{0: VotableItem, 1: float}>  $scores
     * @param  array<string, array{score?: array<int, IncrementableStatistic>, count?: array<int, IncrementableStatistic>}>  $itemStatistics
     */
    private function applyBallotStatistics(array $scores, array $itemStatistics, float $sign): void
    {
        foreach ($scores as [$votable, $score]) {
            $stats = $itemStatistics[$votable->handle()] ?? null;
            if ($stats === null) {
                continue;
            }

            foreach ($stats['score'] ?? [] as $scoreStat) {
                $scoreStat->applyDelta($sign * (float) $score);
            }
            foreach ($stats['count'] ?? [] as $countStat) {
                $countStat->applyDelta($sign * 1.0);
            }
        }
    }

    /**
     * Revert the statistic contributions of any prior DECIDED ballot over the same
     * set (the one {@see recordBallot()} is about to force-replace), reading its
     * items' scores and applying the inverse via the consumer's statistics (keyed
     * by the same item handles).
     *
     * @param  array<int, VotableItem>  $votables
     * @param  array<string, array{score?: array<int, IncrementableStatistic>, count?: array<int, IncrementableStatistic>}>  $itemStatistics
     */
    private function revertSupersededStatistics(VotingSession $session, array $votables, array $itemStatistics): void
    {
        $pairKey = $this->pairKey(...$votables);

        /** @var Ballot|null $existing */
        $existing = Ballot::query()
            ->where('voting_session_id', $session->id)
            ->where('pair_key', $pairKey)
            ->where('status', Ballot::STATUS_DECIDED)
            ->first();

        if ($existing === null) {
            return;
        }

        $scored = [];
        $items = BallotItem::query()->where('ballot_id', $existing->id)->get();
        foreach ($items as $item) {
            $scored[] = [new VotableItem((string) $item->votable_type, (int) $item->votable_id), (float) $item->score];
        }

        $this->applyBallotStatistics($scored, $itemStatistics, -1.0);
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
    }

    public function rankings(string $ownerType, int $ownerId, int $listId): array
    {
        /** @var array<int, ItemRanking> $rows */
        $rows = ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            // Read the PERSISTED placement (best-first). Rows whose rank has not
            // been computed yet sort last, falling back to the live ordering key
            // so the response is still sensibly ordered.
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
        $count = count($session->items ?? []);
        $votes = (int) $session->comparisons_made;

        // Generic estimate: fraction of the total possible head-to-head pairs cast.
        $totalPairs = $count > 1 ? ($count * ($count - 1)) / 2 : 0;
        $fraction = $totalPairs > 0 ? min(1.0, $votes / $totalPairs) : 1.0;

        return [
            'votes_cast' => $votes,
            'estimated_completion' => round($fraction, 4),
            'progress_percent' => round($fraction * 100, 2),
            'pool_size' => $count,
            'voting_method' => $session->method->value,
            'list_id' => $session->list_id,
        ];
    }

    // -----------------------------------------------------------------
    // Ranking persistence
    // -----------------------------------------------------------------

    /**
     * Seed a ranking row for every candidate in ONE bulk insert, then renumber the
     * (owner, list_id) scope's dense ordinals in ONE ordered read + ONE update.
     * Total queries are a small fixed constant regardless of the candidate count
     * (a per-item firstOrCreate path would be O(N)).
     *
     * A soft-deleted candidate row is restored (its id is the stable votable
     * identity) rather than re-inserted, so the unique index is never violated.
     *
     * @param  array<int, VotableItem>  $items
     */
    private function bulkSeedRankings(VotingSession $session, array $items): void
    {
        if ($items === []) {
            return;
        }

        $table = VotingTables::itemRankings();
        $ownerType = $session->owner_type;
        $ownerId = $session->owner_id;
        $listId = $session->list_id;

        /** @var array<string, VotableItem> $byHandle */
        $byHandle = [];
        foreach ($items as $item) {
            $byHandle[$item->type.'#'.$item->id] = $item;
        }

        // Existing rows (including trashed) among the candidate set — one query.
        $existing = ItemRanking::withTrashed()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            ->get(['id', 'votable_type', 'votable_id', 'deleted_at']);

        $existingHandles = [];
        $restoreIds = [];
        foreach ($existing as $row) {
            $handle = $row->votable_type.'#'.$row->votable_id;
            if (! isset($byHandle[$handle])) {
                continue;
            }
            $existingHandles[$handle] = true;
            if ($row->deleted_at !== null) {
                $restoreIds[] = $row->id;
            }
        }

        if ($restoreIds !== []) {
            ItemRanking::withTrashed()->whereIn('id', $restoreIds)->update(['deleted_at' => null]);
        }

        $now = Carbon::now();
        $insert = [];
        foreach ($byHandle as $handle => $item) {
            if (isset($existingHandles[$handle])) {
                continue;
            }
            $insert[] = [
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'votable_type' => $item->type,
                'votable_id' => $item->id,
                'list_id' => $listId,
                'wins' => 0,
                'total_comparisons' => 0,
                'aggregate_score' => 0,
                'global_rank' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($insert !== []) {
            // Chunk the seed so a large list (tens of thousands of items) does not
            // exceed the driver's bound-parameter limit (MySQL caps at 65535).
            //
            // insertOrIgnore, not insert: the existing-row filter above is a
            // read-then-write that is NOT atomic, so two sessions starting on the
            // same (owner, list) concurrently can both compute the same insert set
            // and race. The owner+votable+list unique index is the real guard —
            // ignore the duplicate rather than 500. A seed row is a zeroed
            // placeholder, so the loser silently reusing the winner's row is correct.
            foreach (array_chunk($insert, 1000) as $batch) {
                DB::table($table)->insertOrIgnore($batch);
            }
        }

        // Renumber dense global ordinals across the whole scope so the freshly
        // seeded rows get consistent ranks. Deterministic by the strict ordering
        // key, so pre-existing rows keep their ordering.
        if ($insert !== [] || $restoreIds !== []) {
            $this->assignRanks($ownerType, $ownerId, $listId);
        }
    }

    /**
     * Recompute a dense strict 1..N `global_rank` over the (owner, list_id) scope
     * in a single ordered read plus a single CASE update. Ordering key:
     * aggregate_score DESC, total_comparisons DESC, votable_id ASC.
     */
    private function assignRanks(string $ownerType, int $ownerId, ?int $listId): void
    {
        $rows = ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            ->orderByDesc('aggregate_score')
            ->orderByDesc('total_comparisons')
            ->orderBy('votable_id')
            ->get(['id']);

        if ($rows->isEmpty()) {
            return;
        }

        $ranks = RankAssigner::assignSequential($rows);

        // Ranks are computed over the FULL ordered scope above; the write is then
        // chunked so a large list does not build one oversized CASE/IN statement.
        // ids come from the DB (integers) so inlining them in the CASE is safe.
        foreach (array_chunk($ranks, 1000, true) as $chunk) {
            $case = 'CASE id';
            foreach ($chunk as $id => $rank) {
                $case .= " WHEN {$id} THEN {$rank}";
            }
            $case .= ' END';

            DB::table(VotingTables::itemRankings())
                ->whereIn('id', array_keys($chunk))
                ->update(['global_rank' => DB::raw($case)]);
        }
    }

    private function ensureRanking(VotingSession $session, VotableItem $item): ItemRanking
    {
        return ItemRanking::query()->firstOrCreate(
            [
                'owner_type' => $session->owner_type,
                'owner_id' => $session->owner_id,
                'votable_type' => $item->type,
                'votable_id' => $item->id,
                'list_id' => $session->list_id,
            ],
            [
                'wins' => 0,
                'total_comparisons' => 0,
                'aggregate_score' => 0,
            ],
        );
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
    }

    private function clearRankings(string $ownerType, int $ownerId, ?int $listId): void
    {
        ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            ->forceDelete();
    }

    // -----------------------------------------------------------------
    // State helpers
    // -----------------------------------------------------------------

    /**
     * The ledger key for a session: the explicit `list_id` option, else the
     * candidate items' common list, else null (the owner's default ledger).
     *
     * @param  array<string, mixed>  $options
     * @param  array<int, VotableItem>  $items
     */
    private function resolveListId(array $options, array $items): ?int
    {
        if (array_key_exists('list_id', $options) && $options['list_id'] !== null) {
            return (int) $options['list_id'];
        }

        $listIds = array_values(array_unique(array_map(
            static fn (VotableItem $i): ?int => $i->listId,
            $items,
        )));

        return count($listIds) === 1 && $listIds[0] !== null ? $listIds[0] : null;
    }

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
